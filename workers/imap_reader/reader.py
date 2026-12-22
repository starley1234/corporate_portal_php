"""A deliberately small read-only IMAP ingestion library (Python 3.11+, stdlib only).

The reader does not write to portal tables or decide what a message means. Supply a
handler to ``poll``; it receives a normalized EmailMessage and can persist/route it.
UIDs are checkpointed only after the handler succeeds, so failed messages are retried.
"""
from __future__ import annotations

import email
import imaplib
import logging
import os
import re
import ssl
import sqlite3
from dataclasses import dataclass
from email import policy
from email.message import Message
from email.parser import BytesParser
from email.utils import parseaddr
from hashlib import sha256
from html.parser import HTMLParser
from pathlib import Path
from typing import Callable

log = logging.getLogger("imap_reader")


@dataclass(frozen=True)
class ImapConfig:
    host: str
    username: str
    password_env: str
    folder: str = "INBOX"
    port: int = 993
    timeout: int = 30
    max_message_bytes: int = 20 * 1024 * 1024
    max_attachment_bytes: int = 15 * 1024 * 1024
    max_attachments: int = 30


@dataclass(frozen=True)
class Attachment:
    filename: str
    content_type: str
    size: int
    sha256: str
    content: bytes


@dataclass(frozen=True)
class EmailMessage:
    mailbox: str
    uidvalidity: str
    uid: int
    message_id: str
    date: str
    sender_name: str
    sender_email: str
    to: str
    subject: str
    text: str
    attachments: tuple[Attachment, ...]
    raw: bytes

    @property
    def idempotency_key(self) -> str:
        """Stable until the server resets UIDVALIDITY; suitable for deduplication."""
        return sha256(f"{self.mailbox}\0{self.uidvalidity}\0{self.uid}".encode()).hexdigest()


class _HTMLText(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.parts: list[str] = []
        self.hidden = 0

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag in ("script", "style"):
            self.hidden += 1

    def handle_endtag(self, tag: str) -> None:
        if tag in ("script", "style") and self.hidden:
            self.hidden -= 1

    def handle_data(self, data: str) -> None:
        if not self.hidden:
            self.parts.append(data)


def _clean_header(msg: Message, name: str, limit: int = 2000) -> str:
    # Email package decodes encoded-word headers under the default policy.
    return " ".join(str(msg.get(name, "")).replace("\x00", "").split())[:limit]


def parse_email(raw: bytes, *, mailbox: str = "", uidvalidity: str = "", uid: int = 0,
                max_attachment_bytes: int = 15 * 1024 * 1024,
                max_attachments: int = 30) -> EmailMessage:
    """Parse one RFC822 message. Oversized attachments are skipped, not truncated."""
    msg = BytesParser(policy=policy.default).parsebytes(raw)
    plain: list[str] = []
    html: list[str] = []
    attachments: list[Attachment] = []
    for part in msg.walk():
        if part.is_multipart() or part.get_content_maintype() == "message":
            continue
        filename = part.get_filename()
        disposition = part.get_content_disposition()
        if filename or disposition == "attachment":
            data = part.get_payload(decode=True) or b""
            if len(attachments) < max_attachments and len(data) <= max_attachment_bytes:
                name = Path(filename or "attachment").name.replace("\x00", "")[:255]
                attachments.append(Attachment(name, part.get_content_type(), len(data),
                                              sha256(data).hexdigest(), data))
            continue
        if part.get_content_type() not in ("text/plain", "text/html"):
            continue
        try:
            body = part.get_content()
        except (LookupError, UnicodeError, email.errors.MessageError):
            continue
        if not isinstance(body, str):
            continue
        if part.get_content_type() == "text/plain":
            plain.append(body)
        else:
            parser = _HTMLText()
            parser.feed(body)
            html.append(" ".join(parser.parts))
    text = "\n".join(plain).strip() or "\n".join(html).strip()
    sender_name, sender_email = parseaddr(_clean_header(msg, "From"))
    return EmailMessage(
        mailbox=mailbox, uidvalidity=uidvalidity, uid=uid,
        message_id=_clean_header(msg, "Message-ID", 998), date=_clean_header(msg, "Date", 256),
        sender_name=sender_name[:255], sender_email=sender_email[:320],
        to=_clean_header(msg, "To", 2000), subject=_clean_header(msg, "Subject", 998),
        text=text[:100_000], attachments=tuple(attachments), raw=raw,
    )


class ImapReader:
    """Poll a mailbox over verified TLS, using UID FETCH BODY.PEEK (never marks Seen)."""
    def __init__(self, config: ImapConfig, checkpoint_db: str | Path) -> None:
        if not re.fullmatch(r"[A-Za-z0-9_.@+-]+", config.folder):
            raise ValueError("Folder must be a simple ASCII IMAP folder name")
        self.config = config
        self.checkpoint_db = str(checkpoint_db)
        Path(self.checkpoint_db).parent.mkdir(parents=True, exist_ok=True)
        with sqlite3.connect(self.checkpoint_db) as db:
            db.execute("CREATE TABLE IF NOT EXISTS checkpoints (mailbox TEXT PRIMARY KEY, uidvalidity TEXT NOT NULL, uid INTEGER NOT NULL)")

    @property
    def mailbox_key(self) -> str:
        # Do not put passwords in mailbox identity or logs.
        return f"{self.config.username}@{self.config.host}/{self.config.folder}"

    def poll(self, handler: Callable[[EmailMessage], None], *, limit: int = 50) -> int:
        """Process at most ``limit`` new messages. Handler must persist idempotently.

        Checkpoint advances after each successful handler call. A crash after the
        handler but before checkpoint can deliver a duplicate; use idempotency_key.
        """
        try:
            return self._poll(handler, limit)
        except Exception as exc:
            # Visible failure: log message + traceback, then re-raise to the caller.
            log.error("%s: poll failed: %s", self.mailbox_key, exc, exc_info=True)
            raise

    def _poll(self, handler: Callable[[EmailMessage], None], limit: int) -> int:
        if not 1 <= limit <= 500:
            raise ValueError("limit must be between 1 and 500")
        password = os.environ.get(self.config.password_env)
        if not password:
            raise RuntimeError(f"Missing credential environment variable: {self.config.password_env}")
        log.info("%s: polling (limit=%d)", self.mailbox_key, limit)
        context = ssl.create_default_context()
        done = 0
        with imaplib.IMAP4_SSL(self.config.host, self.config.port, ssl_context=context,
                               timeout=self.config.timeout) as client:
            client.login(self.config.username, password)
            status, _ = client.select(self.config.folder, readonly=True)
            if status != "OK":
                raise RuntimeError("Could not select IMAP folder")
            response = client.response("UIDVALIDITY")
            validity = response[1][0].decode() if response and response[1] and response[1][0] else "0"
            with sqlite3.connect(self.checkpoint_db) as db:
                row = db.execute("SELECT uidvalidity, uid FROM checkpoints WHERE mailbox=?", (self.mailbox_key,)).fetchone()
            last_uid = row[1] if row and row[0] == validity else 0
            status, results = client.uid("search", None, "UID", f"{last_uid + 1}:*")
            if status != "OK":
                raise RuntimeError("IMAP UID search failed")
            uids = sorted(int(value) for value in (results[0] or b"").split() if int(value) > last_uid)[:limit]
            log.info("%s: uidvalidity=%s checkpoint_uid=%d, %d new message(s)",
                     self.mailbox_key, validity, last_uid, len(uids))
            for uid in uids:
                status, rows = client.uid("fetch", str(uid), "(UID RFC822.SIZE)")
                # Non-literal responses arrive as plain bytes; only literal (BODY) fetches yield tuples.
                line = rows[0] if rows else None
                if isinstance(line, tuple):
                    line = line[0]
                if status != "OK" or not isinstance(line, (bytes, bytearray)):
                    raise RuntimeError(f"Could not read size for UID {uid}: {rows!r}")
                size_match = re.search(rb"RFC822\.SIZE\s+(\d+)", line)
                if not size_match:
                    raise RuntimeError(f"Server omitted size for UID {uid}: {line!r}")
                size = int(size_match.group(1))
                max_bytes = self.config.max_message_bytes
                if size > max_bytes:
                    # Do not silently skip: stop so an operator can decide how to handle it.
                    raise ValueError(f"UID {uid} exceeds max_message_bytes ({size})")
                # Some servers report an approximate RFC822.SIZE, so never compare it with the
                # download. Request one byte over the limit: receiving it means the message is
                # too large despite the reported size, and must not be silently truncated.
                status, rows = client.uid("fetch", str(uid), f"(BODY.PEEK[]<0.{max_bytes + 1}>)")
                raw = next((item[1] for item in rows if isinstance(item, tuple)), None) if rows else None
                if status != "OK" or not raw:
                    raise RuntimeError(f"Incomplete message received for UID {uid}")
                if len(raw) > max_bytes:
                    raise ValueError(f"UID {uid} exceeds max_message_bytes (server reported {size})")
                item = parse_email(raw, mailbox=self.mailbox_key, uidvalidity=validity, uid=uid,
                                   max_attachment_bytes=self.config.max_attachment_bytes,
                                   max_attachments=self.config.max_attachments)
                handler(item)
                with sqlite3.connect(self.checkpoint_db) as db:
                    db.execute("INSERT INTO checkpoints(mailbox, uidvalidity, uid) VALUES(?,?,?) "
                               "ON CONFLICT(mailbox) DO UPDATE SET uidvalidity=excluded.uidvalidity, uid=excluded.uid",
                               (self.mailbox_key, validity, uid))
                done += 1
                log.info("%s: processed uid=%d key=%s", self.mailbox_key, uid, item.idempotency_key)
        return done
