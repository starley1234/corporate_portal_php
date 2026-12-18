import json
import os
import unittest
import tempfile
from pathlib import Path
import psycopg
import pgserver
from email.message import EmailMessage
from unittest.mock import Mock, patch

from exchange import mail
from exchange import __main__ as app


class Exchange(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.server = pgserver.get_server(cls.tmp.name)
        cls.addClassCleanup(cls.tmp.cleanup)
        cls.addClassCleanup(cls.server.cleanup)
        mod = (
            Path(__file__).resolve().parents[2] / "application/modules/prx394_exchange"
        )
        cls.sql = (
            next((mod / "migrations_pg").glob("*.php"))
            .read_text()
            .split("<<<'SQL'\n")[1]
            .split("\nSQL);")[0]
        )
        cls.claim = (
            (mod / "classes/Service/Prx394/Exchange.php")
            .read_text()
            .split("<<<'SQL'\n")[1]
            .split("\nSQL,")[0]
            .replace(":org", "%s")
            .replace(":lease", "%s")
        )

    def setUp(self):
        self.db = psycopg.connect(self.server.get_uri(), autocommit=True)
        self.db.execute("DROP SCHEMA public CASCADE; CREATE SCHEMA public;")
        self.db.execute(self.sql)
        self.addCleanup(self.db.close)
        self.msg = EmailMessage()
        self.msg["Subject"] = "Претензия"
        self.msg["From"] = "Иван <a@example.org>"
        self.msg.set_content("Ответ до пятницы")
        self.target = "https://example.org/hs/prx"
        self.data = {"external_id": "prx-7-4", "organization_id": 7, "attachments": []}

    def pdf(self):
        self.msg.add_attachment(
            b"%PDF-1.5", maintype="application", subtype="pdf", filename="../../акт.pdf"
        )

    def test_attachments(self):
        self.pdf()
        self.pdf()
        meta, files, review = mail.parse(self.msg.as_bytes())
        self.assertEqual(meta["sender"], "Иван")
        self.assertIn("пятницы", meta["context"])
        self.assertEqual([n for n, _ in files], ["акт.pdf"] * 2)
        self.assertFalse(review)

    def test_html(self):
        self.msg.set_content("<script>secret</script><p>Срок</p>", subtype="html")
        raw = self.msg.as_bytes()
        meta, files, review = mail.parse(raw)
        self.assertNotIn("secret", meta["context"])
        self.assertTrue(files[0][1].startswith(b"%PDF-"))
        self.assertEqual(files, mail.parse(raw)[1])

    def test_invalid_pdf(self):
        self.msg.add_attachment(
            b"not pdf", maintype="application", subtype="pdf", filename="fake.pdf"
        )
        self.assertEqual(mail.parse(self.msg.as_bytes())[1:], ([], True))

    @patch.dict(os.environ, {"MAIL_TEST": "example"})
    @patch("exchange.mail.imaplib.IMAP4_SSL")
    def test_checkpoint(self, imap):
        self.pdf()
        raw = self.msg.as_bytes()
        client = imap.return_value.__enter__.return_value
        client.select.return_value = ("OK", [])
        client.response.return_value = ("UIDVALIDITY", [b"2"])
        client.uid.side_effect = [
            ("OK", [b"5"]),
            ("OK", [f"RFC822.SIZE {len(raw)}".encode()]),
            ("OK", [(None, raw)]),
            ("OK", [b"5"]),
        ]
        portal = Mock(return_value={"message": 3})
        for _ in range(2):
            mail.poll(
                self.db,
                dict(
                    host="example.org",
                    org=7,
                    user="x",
                    password_env="MAIL_TEST",
                    since="01-Jan-2026",
                ),
                portal,
            )
        portal.assert_called_once()
        client.select.assert_called_with("INBOX", readonly=True)
        self.assertIn("BODY.PEEK", client.uid.call_args_list[2].args[-1])

    def queue(self):
        digest = app.prepare(self.db, self.target, self.data, None)
        app.prepare(self.db, self.target, self.data, digest)

    def test_changed_snapshot(self):
        digest = app.prepare(self.db, self.target, self.data, None)
        with self.assertRaises(ValueError):
            app.prepare(self.db, self.target, dict(self.data, amount=100), digest)

    @patch("exchange.__main__.http.client.HTTPSConnection")
    def test_delivery(self, https):
        self.queue()
        response = https.return_value.getresponse.return_value
        response.status = 201
        response.read.return_value = json.dumps(
            dict(
                success=True,
                external_id="prx-7-4",
                revision=1,
                guid="9fae8e23-3920-48bd-90b1-5492469672bc",
            )
        ).encode()
        for org in [8, 7, 7]:
            app.deliver(self.db, org, self.target, "test")
        https.assert_called_once()
        self.assertEqual(
            self.db.execute("select state from prx_394_outbox").fetchone()[0],
            "delivered",
        )
        self.assertEqual(
            https.return_value.request.call_args.args[3]["Idempotency-Key"], "prx-7-4:1"
        )

    @patch("exchange.__main__.send", side_effect=TimeoutError)
    def test_retry(self, send):
        self.queue()
        app.deliver(self.db, 7, self.target, "test")
        app.deliver(self.db, 7, self.target, "test")
        send.assert_called_once()
        self.assertEqual(
            self.db.execute("select state from prx_394_outbox").fetchone()[0], "retry"
        )

    def test_claim(self):
        self.target = "pull"
        self.queue()
        self.assertIsNone(self.db.execute(self.claim, (8, "a")).fetchone())
        self.assertEqual(self.db.execute(self.claim, (7, "b")).fetchone()[0], "prx-7-4")
        self.assertIsNone(self.db.execute(self.claim, (7, "c")).fetchone())
        self.db.execute("UPDATE prx_394_outbox SET due=0")
        self.assertEqual(self.db.execute(self.claim, (7, "d")).fetchone()[1], 1)

    @patch.dict(
        os.environ, {"PRX_1C_AUTO_INN": "1234567890", "PRX_1C_AUTO_LIMIT": "500"}
    )
    def test_hybrid(self):
        doc = dict(
            type_code="invoice",
            risk_level="low",
            status="in_work",
            priority="normal",
            sender_inn="1234567890",
            currency="RUB",
            amount="500",
            outbound_no="1",
            outbound_date="2026-01-01",
            sensitivity="internal",
        )
        self.assertTrue(app.eligible(dict(document=doc)))
        for override in [
            dict(type_code="claim"),
            dict(sensitivity="personal"),
            dict(amount="501"),
            dict(amount="NaN"),
            dict(sender_inn="unknown"),
        ]:
            self.assertFalse(app.eligible(dict(document=dict(doc, **override))))

    def test_pilot_import(self):
        import sqlite3
        from exchange.import_pilot import migrate

        old = sqlite3.connect(":memory:")
        self.addCleanup(old.close)
        old.executescript("""CREATE TABLE inbox(box,uid,eml,links,review);
            CREATE TABLE outbox(id,rev,target,payload,state,attempts,due,guid);
            CREATE TABLE attempts(id,rev,ts,result);
            INSERT INTO inbox VALUES('box',12,NULL,'[]',1);
            INSERT INTO attempts VALUES('prx-7-4',1,100,'network');""")
        old.execute(
            "INSERT INTO outbox VALUES('prx-7-4',1,'https://example.org',?,'retry',1,200,NULL)",
            (json.dumps(dict(self.data, revision=1)).encode(),),
        )
        with self.assertRaises(ValueError):
            migrate(old, self.db, 8)
        migrate(old, self.db, 7)
        self.assertEqual(
            self.db.execute("select state,attempts from prx_394_outbox").fetchone(),
            ("retry", 1),
        )
        self.assertEqual(
            self.db.execute("select uid from prx_394_inbox").fetchone(), (12,)
        )
        with self.assertRaises(ValueError):
            migrate(old, self.db, 7)
