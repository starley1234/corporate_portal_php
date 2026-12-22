import imaplib
import json
import os
import re
import socket
import tempfile
import threading
import unittest
from email.message import EmailMessage as Builder
from pathlib import Path
from unittest.mock import patch

from imap_reader.archive import archive
from imap_reader.reader import ImapConfig, ImapReader, parse_email


class ParseEmailTest(unittest.TestCase):
    def test_headers_body_and_attachment(self):
        mail = Builder()
        mail["From"] = "Иван <ivan@example.org>"
        mail["To"] = "team@example.org"
        mail["Subject"] = "Привет"
        mail["Message-ID"] = "<id@example.org>"
        mail.set_content("Текст письма")
        mail.add_attachment(b"%PDF-test", maintype="application", subtype="pdf", filename="акт.pdf")
        result = parse_email(mail.as_bytes(), mailbox="box", uidvalidity="42", uid=9)
        self.assertEqual(result.sender_email, "ivan@example.org")
        self.assertEqual(result.subject, "Привет")
        self.assertIn("Текст письма", result.text)
        self.assertEqual(result.attachments[0].filename, "акт.pdf")
        self.assertEqual(result.attachments[0].size, 9)
        self.assertEqual(result.uid, 9)
        self.assertEqual(len(result.idempotency_key), 64)

    def test_html_fallback(self):
        raw = (b"From: a@example.org\nContent-Type: text/html; charset=utf-8\n\n"
               b"<p>Visible</p><script>secret()</script>")
        result = parse_email(raw)
        self.assertIn("Visible", result.text)
        self.assertNotIn("secret", result.text)


class ArchiveTest(unittest.TestCase):
    def test_archive_is_atomic_and_reloadable(self):
        mail = Builder()
        mail["From"] = "Иван <ivan@example.org>"
        mail["Subject"] = "Отчёт"
        mail.set_content("Данные")
        mail.add_attachment(b"%PDF-test", maintype="application", subtype="pdf", filename="акт.pdf")
        message = parse_email(mail.as_bytes(), mailbox="box", uidvalidity="42", uid=9)
        with tempfile.TemporaryDirectory() as tmp:
            archive(Path(tmp), message)
            target = Path(tmp) / message.idempotency_key
            record = json.loads((target / "message.json").read_text(encoding="utf-8"))
            self.assertEqual(record["subject"], "Отчёт")
            self.assertEqual(record["attachments"][0]["stored_as"], "attachment-00")
            self.assertEqual((target / "attachment-00").read_bytes(), b"%PDF-test")
            self.assertIn("raw_eml_base64", record)
            self.assertNotIn("raw", record)
            self.assertFalse(list(target.glob("*.tmp")))
            # Second run overwrites in place: no duplicate files, same record.
            archive(Path(tmp), message)
            self.assertEqual(len(list(target.iterdir())), 2)


def _mock_imap_server(messages, size_delta=0):
    """In-process mock IMAP (plain, no TLS) serving fixed messages.

    Regression harness: exercises ImapReader.poll against a real IMAP4
    dialog, including the UID FETCH SIZE response shape that broke in
    production (plain bytes rows, not (header, literal) tuples).
    ``size_delta`` makes RFC822.SIZE inexact, as some real servers do.
    """
    listener = socket.socket()
    listener.bind(("127.0.0.1", 0))
    listener.listen(5)
    port = listener.getsockname()[1]

    def handle(conn):
        def send(data):
            if isinstance(data, str):
                data = data.encode("ascii")
            conn.sendall(data)

        send("* OK [CAPABILITY IMAP4rev1] mock ready\r\n")
        f = conn.makefile("rb")
        while True:
            raw = f.readline()
            if not raw:
                return
            raw = raw.rstrip(b"\r\n")
            if not raw:
                continue
            parts = raw.split(b" ", 2)
            tag = parts[0]
            rest = b" ".join(parts[1:]).upper()
            if rest.startswith(b"CAPABILITY"):
                send(b"* CAPABILITY IMAP4rev1\r\n" + tag + b" OK done\r\n")
            elif rest.startswith(b"LOGIN"):
                send(tag + b" OK logged in\r\n")
            elif rest.startswith((b"EXAMINE", b"SELECT")):
                send(b"* %d EXISTS\r\n" % len(messages))
                send(b"* OK [UIDVALIDITY 42] UIDVALIDITY\r\n")
                send(b"* FLAGS (\\Seen)\r\n")
                send(tag + b" OK [READ-ONLY] done\r\n")
            elif rest.startswith(b"UID SEARCH"):
                send(b"* SEARCH " + b" ".join(str(i + 1).encode() for i in range(len(messages))) + b"\r\n")
                send(tag + b" OK done\r\n")
            elif rest.startswith(b"UID FETCH") and b"RFC822.SIZE" in rest:
                uid = int(rest.split(b" ")[2])
                send(b"* %d FETCH (UID %d RFC822.SIZE %d)\r\n" % (uid, uid, len(messages[uid - 1]) + size_delta))
                send(tag + b" OK done\r\n")
            elif rest.startswith(b"UID FETCH") and b"BODY.PEEK" in rest:
                uid = int(rest.split(b" ")[2])
                # Honour the <0.N> partial range like a real server does.
                cap = int(re.search(rb"<0\.(\d+)>", rest).group(1))
                raw_msg = messages[uid - 1][:cap]
                send(b"* %d FETCH (BODY[]<0> {%d}\r\n" % (uid, len(raw_msg)))
                send(raw_msg)
                send(b")\r\n")
                send(tag + b" OK done\r\n")
            elif rest.startswith(b"LOGOUT"):
                send(b"* BYE\r\n" + tag + b" OK done\r\n")
                return
            else:
                send(tag + b" BAD unknown command\r\n")

    def serve():
        while True:
            try:
                conn, _ = listener.accept()
            except OSError:
                return
            try:
                handle(conn)
            except OSError:
                pass
            finally:
                conn.close()

    threading.Thread(target=serve, daemon=True).start()
    return listener, port


class PollRegressionTest(unittest.TestCase):
    """poll() must read a message whose SIZE fetch returns plain bytes rows."""

    def setUp(self):
        mail = Builder()
        mail["From"] = "robot@example.org"
        mail["Subject"] = "Regression"
        mail.set_content("Body")
        self.messages = [mail.as_bytes()]
        self.listener, self.port = _mock_imap_server(self.messages)
        self.addCleanup(self.listener.close)

    def _reader(self, tmp):
        config = ImapConfig(host="127.0.0.1", username="robot@example.org",
                            password_env="IMAP_TEST_PASSWORD", port=self.port, timeout=10)
        return ImapReader(config, Path(tmp) / "checkpoint.sqlite3")

    def test_poll_reads_new_message_once(self):
        with tempfile.TemporaryDirectory() as tmp, \
                patch.dict(os.environ, {"IMAP_TEST_PASSWORD": "secret"}), \
                patch.object(imaplib, "IMAP4_SSL",
                             lambda host, port, ssl_context=None, timeout=None:
                             imaplib.IMAP4(host, port, timeout=timeout)):
            reader = self._reader(tmp)
            got = []
            self.assertEqual(reader.poll(got.append, limit=10), 1)
            self.assertEqual(got[0].subject, "Regression")
            self.assertEqual(got[0].mailbox, "robot@example.org@127.0.0.1/INBOX")
            # Checkpoint: second poll must see nothing new.
            self.assertEqual(reader.poll(lambda m: self.fail("must not refetch"), limit=10), 0)

    def test_failed_handler_does_not_advance_checkpoint(self):
        with tempfile.TemporaryDirectory() as tmp, \
                patch.dict(os.environ, {"IMAP_TEST_PASSWORD": "secret"}), \
                patch.object(imaplib, "IMAP4_SSL",
                             lambda host, port, ssl_context=None, timeout=None:
                             imaplib.IMAP4(host, port, timeout=timeout)):
            reader = self._reader(tmp)

            def boom(message):
                raise ValueError("handler failed")

            # Failure was visible: logged with message + traceback.
            with self.assertLogs("imap_reader", level="ERROR") as logged:
                with self.assertRaises(ValueError):
                    reader.poll(boom, limit=10)
            self.assertTrue(any("poll failed" in line for line in logged.output))
            # Checkpoint did not advance: the message is delivered again.
            got = []
            self.assertEqual(reader.poll(got.append, limit=10), 1)
            self.assertEqual(got[0].subject, "Regression")

class MessageSizeTest(unittest.TestCase):
    """RFC822.SIZE may be inexact: accept it, but never truncate a message."""

    def setUp(self):
        mail = Builder()
        mail["Subject"] = "Size"
        mail.set_content("line one\nline two\nline three\n")
        self.raw = mail.as_bytes()
        for patcher in (
                patch.dict(os.environ, {"IMAP_TEST_PASSWORD": "secret"}),
                patch.object(imaplib, "IMAP4_SSL",
                             lambda host, port, ssl_context=None, timeout=None:
                             imaplib.IMAP4(host, port, timeout=timeout))):
            patcher.start()
            self.addCleanup(patcher.stop)

    def _reader(self, raw, size_delta=0, **limits):
        listener, port = _mock_imap_server([raw], size_delta)
        self.addCleanup(listener.close)
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        config = ImapConfig(host="127.0.0.1", username="robot@example.org",
                            password_env="IMAP_TEST_PASSWORD", port=port, timeout=10, **limits)
        return ImapReader(config, Path(tmp.name) / "checkpoint.sqlite3")

    def test_inexact_reported_size_is_accepted(self):
        for delta in (3, -3):
            with self.subTest(delta=delta):
                got = []
                self.assertEqual(self._reader(self.raw, delta).poll(got.append), 1)
                self.assertEqual(got[0].raw, self.raw)

    def test_message_exactly_at_limit_is_accepted(self):
        got = []
        reader = self._reader(self.raw, max_message_bytes=len(self.raw))
        self.assertEqual(reader.poll(got.append), 1)
        self.assertEqual(got[0].raw, self.raw)

    def test_underreported_oversized_message_is_not_truncated(self):
        reader = self._reader(self.raw, -5, max_message_bytes=len(self.raw) - 1)
        with self.assertLogs("imap_reader", level="ERROR"), \
                self.assertRaisesRegex(ValueError, "exceeds max_message_bytes"):
            reader.poll(lambda m: self.fail("must not deliver a truncated message"))

    def test_empty_body_is_rejected(self):
        with self.assertLogs("imap_reader", level="ERROR"), \
                self.assertRaisesRegex(RuntimeError, "Incomplete message"):
            self._reader(b"").poll(lambda m: self.fail("must not deliver an empty message"))


if __name__ == "__main__":
    unittest.main()
