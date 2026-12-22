"""Read-only IMAP. A checkpoint records each UID, never the Seen flag."""

import hashlib
import imaplib
import json
import os
import re
import ssl
import tempfile
import textwrap
from email import policy
from email.parser import BytesParser
from email.utils import parseaddr
from html.parser import HTMLParser
from io import BytesIO
from pathlib import Path

MAX_EMAIL = 20 * 1024**2
MAX_PDF = 10 * 1024**2


class Plain(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []
        self.hidden = False

    def handle_starttag(self, tag, attrs):
        if tag in ("script", "style"):
            self.hidden = True

    def handle_endtag(self, tag):
        if tag in ("script", "style"):
            self.hidden = False

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)


def render(text):
    from reportlab.pdfgen.canvas import Canvas
    from reportlab.pdfbase import pdfmetrics
    from reportlab.pdfbase.ttfonts import TTFont

    pdfmetrics.registerFont(
        TTFont("Mail", "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf")
    )
    buf = BytesIO()
    pdf = Canvas(buf, invariant=1, pagesize=(595, 842))
    lines = textwrap.wrap(" ".join(text.split()), width=55)
    for start in range(0, len(lines), 52):
        pdf.setFont("Mail", 9)
        for i, line in enumerate(lines[start : start + 52]):
            pdf.drawString(35, 805 - i * 15, line)
        pdf.showPage()
    pdf.save()
    return buf.getvalue()


def parse(raw):
    msg = BytesParser(policy=policy.default).parsebytes(raw)

    def header(key, size=255):
        return " ".join(str(msg.get(key, "")).replace("\0", "").split())[:size]

    sender, address = parseaddr(header("From", 512))
    subject = header("Subject", 480) or "Без темы"
    body = msg.get_body(preferencelist=("plain", "html"))
    text = body.get_content().replace("\0", "") if body else ""
    if body and body.get_content_subtype() == "html":
        parser = Plain()
        parser.feed(text)
        text = " ".join(parser.parts)
    context = f'Дата: {header("Date")}\nОт: {address}\nТема: {subject}\n{text.strip()}'
    meta = dict(
        subject=subject,
        sender=sender[:255],
        email=address[:255],
        message_id=header("Message-ID"),
        context=context[:8000],
    )
    files = []
    review = bool(msg.defects)
    for part in msg.walk():
        if part.get_content_maintype() == "message":
            return meta, [], True
        if part.is_multipart() or part is body:
            continue
        name = part.get_filename() or ""
        if part.get_content_type() == "application/pdf" or name.lower().endswith(
            ".pdf"
        ):
            data = part.get_payload(decode=True) or b""
            if (
                part.defects
                or not data.startswith(b"%PDF-")
                or len(data) > MAX_PDF
                or len(files) >= 20
            ):
                review = True
                continue
            stem = re.sub(r"[^\w .-]", "_", Path(name).stem).strip(". ")[:50]
            files.append(((stem or "document") + ".pdf", data))
        elif part.is_attachment() or (
            part.get_content_maintype() != "image"
            and (name or part.get_content_type() not in ("text/plain", "text/html"))
        ):
            review = True
    if not files and not review and text.strip() and len(text) <= 60000:
        files.append(
            ("email.pdf", render(context + "\nMessage-ID: " + header("Message-ID")))
        )
    return meta, files, review or len(files) != 1


def fetch(client, uid):
    status, data = client.uid("fetch", uid, "(RFC822.SIZE)")
    if status != "OK":
        raise RuntimeError("size")
    size = int(re.search(rb"RFC822.SIZE (\d+)", data[0]).group(1))
    if size > MAX_EMAIL:
        return None
    # RFC822.SIZE бывает приблизительным, поэтому с длиной тела его не сравниваем.
    # Лишний байт сверх лимита показывает, что письмо велико и его нельзя обрезать.
    status, data = client.uid("fetch", uid, f"(BODY.PEEK[]<0.{MAX_EMAIL + 1}>)")
    if status != "OK" or not isinstance(data[0], tuple) or not data[0][1]:
        raise RuntimeError("incomplete")
    return data[0][1] if len(data[0][1]) <= MAX_EMAIL else None


def poll(db, box, portal):
    folder = box.get("folder", "INBOX")
    if not re.fullmatch(r"[\w./-]+", folder, re.ASCII):
        raise ValueError("folder")
    org = int(box["org"])
    identity = json.dumps([org, box["host"], box["user"], folder])
    with imaplib.IMAP4_SSL(
        box["host"],
        box.get("port", 993),
        ssl_context=ssl.create_default_context(),
        timeout=30,
    ) as client:
        if box.get("token_env"):
            token = os.environ[box["token_env"]]
            auth = f"user={box['user']}\x01auth=Bearer {token}\x01\x01".encode()
            client.authenticate("XOAUTH2", lambda challenge: b"" if challenge else auth)
        else:
            client.login(box["user"], os.environ[box["password_env"]])
        if client.select(folder, readonly=True)[0] != "OK":
            raise RuntimeError("select")
        validity = int(client.response("UIDVALIDITY")[1][0])
        key = hashlib.sha256(f"{identity}:{validity}".encode()).hexdigest()
        last = (
            db.execute(
                "SELECT max(uid) FROM prx_390_inbox WHERE box=%s", (key,)
            ).fetchone()[0]
            or 0
        )
        since = box["since"]
        if not re.fullmatch(r"\d{1,2}-[A-Za-z]{3}-\d{4}", since):
            raise ValueError("since")
        status, rows = client.uid("search", None, "UID", f"{last+1}:*", "SINCE", since)
        if status != "OK":
            raise RuntimeError("search")
        for uid in sorted(int(x) for x in rows[0].split() if int(x) > last)[:30]:
            raw = fetch(client, str(uid))
            meta, files, review = {}, [], True
            if raw:
                try:
                    meta, files, review = parse(raw)
                except (ValueError, LookupError, RecursionError):
                    pass  # Сохраняем оригинал для ручного разбора.
            with tempfile.TemporaryDirectory() as tmp:
                original = Path(tmp) / "original.eml"
                if raw:
                    original.write_bytes(raw)
                parts = []
                for index, (name, data) in enumerate(files):
                    path = Path(tmp) / f"{index}.pdf"
                    path.write_bytes(data)
                    parts.append(dict(path=str(path), filename=name))
                portal(
                    "prx390:mail",
                    payload=dict(
                        box=key,
                        uid=uid,
                        org=org,
                        review=review,
                        path=str(original) if raw else None,
                        files=parts,
                        meta=meta,
                    ),
                )
            print(key[:10], uid, "review" if review else "ok", len(files))
