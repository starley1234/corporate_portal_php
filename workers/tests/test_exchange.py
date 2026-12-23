import json
import re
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

        def migration(module, name):
            path = next((module / "migrations_pg").glob(f"*{name}.php"))
            return path.read_text().split("<<<'SQL'\n")[1].split("\nSQL);")[0]

        cls.legacy = migration(mod, "001_Exchange")
        cls.upgrade = (
            migration(mod.parent / "prx390_intake", "004_Inbox")
            + "\n"
            + migration(mod, "002_TransferInbox")
        )
        cls.sql = cls.legacy + "\n" + cls.upgrade
        source = (mod / "classes/Service/Prx394/Exchange.php").read_text()
        cls.claim, cls.ack = [
            re.sub(r"(?<!:):(\w+)", r"%(\1)s", query)
            for query in re.findall(r"<<<'SQL'\n(.*?)\nSQL,", source, re.S)
        ]

    def reserve(self, org, lease):
        return self.db.execute(self.claim, dict(org=org, lease=lease)).fetchone()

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
        self.assertTrue(review)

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
            ("OK", [(None, raw)]),
            ("OK", [b"5"]),
        ]

        def store(task, payload):
            self.assertEqual(task, "prx390:mail")
            self.assertEqual(Path(payload["path"]).read_bytes(), raw)
            self.assertEqual(len(payload["files"]), 1)
            self.db.execute(
                "INSERT INTO prx_390_inbox(box,uid,organization_id,links,review) VALUES (%s,%s,7,'[]',false)",
                (payload["box"], payload["uid"]),
            )

        portal = Mock(side_effect=store)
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
        self.assertIn("BODY.PEEK", client.uid.call_args_list[1].args[-1])

    def test_fetch_ignores_reported_size(self):
        raw = self.msg.as_bytes()
        client = Mock()
        # Exchange сообщает размер, который не совпадает с телом письма.
        client.uid.return_value = ("OK", [(b"1 (UID 5 RFC822.SIZE 999999999", raw), b")"])
        self.assertEqual(mail.fetch(client, "5"), raw)
        client.uid.assert_called_once()
        self.assertNotIn("SIZE", client.uid.call_args.args[-1])
        with patch.object(mail, "MAX_EMAIL", len(raw)):
            self.assertEqual(mail.fetch(client, "5"), raw)
        with patch.object(mail, "MAX_EMAIL", len(raw) - 1):
            self.assertIsNone(mail.fetch(client, "5"))
        for answer in [("NO", [None]), ("OK", [None]), ("OK", [])]:
            client.uid.return_value = answer
            with self.assertRaises(RuntimeError):
                mail.fetch(client, "5")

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
        self.assertIsNone(self.reserve(8, "a"))
        self.assertEqual(self.reserve(7, "b")[0], "prx-7-4")
        self.assertIsNone(self.reserve(7, "c"))
        self.db.execute("UPDATE prx_394_outbox SET due=0")
        self.assertEqual(self.reserve(7, "d")[1], 1)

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
            self.db.execute("select uid from prx_390_inbox").fetchone(), (12,)
        )
        with self.assertRaises(ValueError):
            migrate(old, self.db, 7)

    def test_expired_ack_and_retry_limit(self):
        self.target = "pull"
        self.queue()
        for i in range(6):
            self.assertIsNotNone(self.reserve(7, str(i)))
            params = dict(org=7, lease=str(i), id="prx-7-4", rev=1)
            self.assertIsNotNone(self.db.execute(self.ack, params).fetchone())
            self.db.execute("UPDATE prx_394_outbox SET due=0")
            self.assertIsNone(self.db.execute(self.ack, params).fetchone())
        self.assertIsNone(self.reserve(7, "next"))
        self.assertEqual(
            self.db.execute("SELECT state,lease FROM prx_394_outbox").fetchone(),
            ("failed", None),
        )
        self.assertEqual(
            self.db.execute("SELECT result FROM prx_394_attempts").fetchall(),
            [("lease_exhausted",)],
        )

    def test_claim_skips_locked_row(self):
        self.target = "pull"
        self.queue()
        with psycopg.connect(self.server.get_uri()) as other:
            other.execute("SELECT id FROM prx_394_outbox FOR UPDATE")
            self.db.execute("SET statement_timeout='1s'")
            self.assertIsNone(self.reserve(7, "busy"))
        self.assertIsNotNone(self.reserve(7, "free"))

    def test_unnamed_binary_requires_review(self):
        self.pdf()
        self.msg.add_attachment(
            b"abc", maintype="application", subtype="octet-stream", disposition="inline"
        )
        self.assertTrue(mail.parse(self.msg.as_bytes())[2])

    def test_single_pdf(self):
        self.pdf()
        self.assertFalse(mail.parse(self.msg.as_bytes())[2])

    @patch("sys.argv", ["exchange", "retry", "--id", "4"])
    def test_manual_retry(self):
        self.target = "pull"
        self.queue()
        self.db.execute("UPDATE prx_394_outbox SET state='failed', attempts=6")
        with patch.dict(
            os.environ,
            {
                "PRX_EXCHANGE_DSN": self.server.get_uri(),
                "PRX_1C_ORG": "7",
                "PRX_1C_URL": "",
            },
        ):
            app.main()
            with self.assertRaises(SystemExit):
                app.main()
        self.assertEqual(
            self.db.execute("SELECT result FROM prx_394_attempts").fetchall(),
            [("manual_retry",)],
        )
        self.assertEqual(self.reserve(7, "new")[1], 1)

    def test_upgrade_existing_mail_and_queue(self):
        self.db.execute("DROP SCHEMA public CASCADE; CREATE SCHEMA public;")
        self.db.execute(self.legacy)
        self.db.execute(
            "INSERT INTO prx_394_inbox(box,uid,organization_id,eml,links,review) VALUES('box',5,7,'original','[{},{}]',false)"
        )
        self.target = "pull"
        self.queue()
        self.db.execute(self.upgrade)
        self.assertEqual(
            self.db.execute("SELECT eml,review FROM prx_390_inbox").fetchone(),
            (b"original", True),
        )
        self.assertEqual(self.reserve(7, "key")[0], "prx-7-4")

    def test_monitor_retry_scoped_to_org_and_revision(self):
        source = (
            Path(__file__).resolve().parents[2]
            / "application/modules/prx394_exchange/classes/Model/Prx394/Monitor.php"
        ).read_text()
        sql = re.sub(
            r"(?<!:):(\w+)", r"%(\1)s", source.split("<<<'SQL'\n")[1].split("\nSQL,")[0]
        )
        self.queue()
        self.db.execute("UPDATE prx_394_outbox SET state='failed',attempts=6")
        args = dict(id="prx-7-4", rev=1, org=7, event="retry:10")
        for overrides in [dict(org=8), dict(rev=2)]:
            self.assertIsNone(self.db.execute(sql, dict(args, **overrides)).fetchone())
        self.assertEqual(self.db.execute(sql, args).fetchone(), ("prx-7-4",))
        self.assertIsNone(self.db.execute(sql, args).fetchone())
        self.assertEqual(
            self.db.execute("SELECT result FROM prx_394_attempts").fetchall(),
            [("retry:10",)],
        )

    def test_legacy_inline_pdf_does_not_trigger_new_revision(self):
        self.target = "pull"
        self.data["attachments"] = [
            dict(filename="test.pdf", sha256="abc", content_base64="YWJj")
        ]
        self.queue()
        self.db.execute("UPDATE prx_394_outbox SET state='delivered'")
        del self.data["attachments"][0]["content_base64"]
        with self.assertRaisesRegex(ValueError, "Already delivered"):
            app.prepare(self.db, self.target, self.data)

    def test_envelope_and_pdf_atomic_insert(self):
        root = Path(__file__).resolve().parents[2]
        src = (
            root / "application/modules/prx390_intake/classes/Service/Prx390/Intake.php"
        ).read_text()
        sql = (
            "WITH envelope AS "
            + src.split("WITH envelope AS ")[1].split('\n        ", [')[0]
        )
        sql = re.sub(r'"\.self::_int_or_null.*?\."', "NULL", sql)
        sql = re.sub(r"(?<!:):(\w+)", r"%(\1)s", sql)
        self.db.execute(
            """CREATE TABLE prx_390_channels(id int,code text);
            INSERT INTO prx_390_channels VALUES(1,'imap');
            CREATE TABLE prx_390_messages(id serial, channel_id int,organization_id int,source text,source_ref text,
                sha256 text,subject text,message_id text,sender_name text,sender_email text,mail_context text,status text,
                created_by int, UNIQUE(organization_id,sha256));
            CREATE TABLE prx_390_files(message_id int,file_id bigint,filename text,mime text,size_bytes bigint CHECK(size_bytes>0),sha256 text);"""
        )
        params = dict(
            org=7,
            channel="imap",
            name="test.pdf",
            sha="abcd",
            source="imap",
            subject="test",
            mid="id",
            sender="",
            email="",
            context="text",
            status="received",
        )

        def files(*sizes):
            return json.dumps(
                [
                    dict(
                        position=i,
                        file_id=8 + i,
                        filename=f"{i}.pdf",
                        mime="application/pdf",
                        size_bytes=size,
                        sha256=str(i),
                    )
                    for i, size in enumerate(sizes)
                ]
            )

        # Второй файл не записался — нет ни конверта, ни первого файла.
        params["files"] = files(50, 0)
        with self.assertRaises(psycopg.errors.CheckViolation):
            self.db.execute(sql, params)
        self.assertEqual(
            self.db.execute("SELECT count(*) FROM prx_390_messages").fetchone()[0], 0
        )
        params["files"] = files(50, 60)
        self.assertIsNotNone(self.db.execute(sql, params).fetchone())
        self.assertIsNone(self.db.execute(sql, params).fetchone())
        self.assertEqual(
            self.db.execute(
                "SELECT message_id,file_id FROM prx_390_files ORDER BY file_id"
            ).fetchall(),
            [(2, 8), (2, 9)],
        )
