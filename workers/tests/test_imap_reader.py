import json
import tempfile
import unittest
from email.message import EmailMessage as Builder
from pathlib import Path

from imap_reader.archive import archive
from imap_reader.reader import parse_email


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


if __name__ == "__main__":
    unittest.main()
