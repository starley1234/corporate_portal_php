"""PostgreSQL: durable, operator-approved snapshots and IMAP journal."""

import argparse
import psycopg
import hashlib
import http.client
import json
import os
from decimal import Decimal, InvalidOperation
import subprocess
import time
import uuid
from pathlib import Path
from urllib.parse import urlsplit

from .mail import poll


def portal(task, *args, payload=None):
    cmd = [str(Path(__file__).resolve().parents[2] / "bin/console"), task, *args]
    result = subprocess.run(
        cmd,
        input=json.dumps(payload).encode(),
        capture_output=True,
        timeout=90,
        check=True,
    )
    return json.loads(
        next(
            line[4:] for line in result.stdout.splitlines() if line.startswith(b"PRX:")
        )
    )


def eligible(data):
    doc = data["document"]
    allowed = os.getenv("PRX_1C_AUTO_INN", "").split(",")
    try:
        amount = Decimal(str(doc.get("amount")))
        limit = Decimal(os.getenv("PRX_1C_AUTO_LIMIT", "0"))
        if not (amount.is_finite() and limit.is_finite() and 0 < amount <= limit):
            return False
    except InvalidOperation:
        return False
    return (
        not data.get("source", {}).get("review")
        and doc.get("type_code") in ("invoice", "act", "upd")
        and doc.get("status") == "in_work"
        and doc.get("sensitivity") in ("public", "internal")
        and doc.get("priority") == "normal"
        and doc.get("currency") == "RUB"
        and doc.get("sender_inn")
        and doc["sender_inn"] in allowed
        and doc.get("risk_level") == "low"
        and bool(doc.get("outbound_no") and doc.get("outbound_date"))
    )


def prepare(db, target, data, approval=None, automatic=False):
    key = data["external_id"]
    prev = db.execute(
        "SELECT rev,state,payload,target FROM prx_394_outbox WHERE id=%s ORDER BY rev DESC LIMIT 1",
        (key,),
    ).fetchone()
    if automatic and (prev or not eligible(data)):
        return
    if prev and (prev[1] != "delivered" or target != prev[3]):
        raise ValueError("Previous revision pending or target changed")
    old = json.loads(prev[2]) if prev else None
    if old and target == "pull":
        # Older snapshots included the PDF. Compare immutable hashes, not transport encoding.
        for attachment in old["attachments"]:
            attachment.pop("content_base64", None)
    if old and dict(old, revision=None) == dict(data, revision=None):
        raise ValueError("Already delivered")
    rev = prev[0] + 1 if prev else 1
    data = dict(data, revision=rev)
    payload = json.dumps(data, sort_keys=True, ensure_ascii=False).encode()
    digest = hashlib.sha256(target.encode() + b"\0" + payload).hexdigest()
    if not automatic and not approval:
        preview = dict(
            data,
            attachments=[
                {k: v for k, v in f.items() if k != "content_base64"}
                for f in data["attachments"]
            ],
        )
        print(json.dumps(preview, ensure_ascii=False, indent=2), digest, sep="\n")
        return digest
    if not automatic and digest != approval:
        raise ValueError("Snapshot changed")
    with db.transaction():
        db.execute(
            "INSERT INTO prx_394_outbox(id,rev,target,payload,organization_id,approval) VALUES(%s,%s,%s,%s,%s,%s)",
            (
                key,
                rev,
                target,
                payload.decode(),
                data["organization_id"],
                "auto" if automatic else "manual",
            ),
        )


def send(target, token, key, rev, payload):
    url = urlsplit(target)
    if (
        url.scheme != "https"
        or url.username
        or not url.hostname
        or url.query
        or url.fragment
        or not token
    ):
        raise ValueError("HTTPS endpoint and bearer token required")
    conn = http.client.HTTPSConnection(url.hostname, url.port, timeout=30)
    try:
        conn.request(
            "POST",
            url.path or "/",
            payload,
            {
                "Content-Type": "application/json",
                "Authorization": "Bearer " + token,
                "Idempotency-Key": f"{key}:{rev}",
            },
        )
        response = conn.getresponse()
        if response.status not in (200, 201):
            return str(response.status), None
        ack = json.loads(response.read(65536))
        if (
            isinstance(ack, dict)
            and ack.get("success") is True
            and ack.get("external_id") == key
            and type(ack.get("revision")) is int
            and ack["revision"] == rev
        ):
            guid = uuid.UUID(str(ack.get("guid")))
            if guid.int:
                return "ok", str(guid)
        return "bad_ack", None
    finally:
        conn.close()


def deliver(db, org, target, token):
    delays = [60, 300, 900, 3600, 10800]
    rows = db.execute(
        """SELECT id,rev,attempts FROM prx_394_outbox WHERE state IN ('pending','retry')
        AND due<=%s AND target=%s AND organization_id=%s ORDER BY due LIMIT 20""",
        (time.time(), target, int(org)),
    ).fetchall()
    for key, rev, count in rows:
        payload = db.execute(
            "SELECT payload FROM prx_394_outbox WHERE id=%s AND rev=%s", (key, rev)
        ).fetchone()[0]
        try:
            code, guid = send(target, token, key, rev, payload.encode())
        except (OSError, http.client.HTTPException):
            code, guid = "network", None
        except (ValueError, RecursionError):
            code, guid = "bad_ack", None
        transient = code in ("network", "408", "429") or code.startswith("5")
        retry = transient and count < len(delays)
        state = "delivered" if guid else "retry" if retry else "failed"
        now = int(time.time())
        with db.transaction():
            db.execute(
                "INSERT INTO prx_394_attempts VALUES(%s,%s,%s,%s)",
                (key, rev, now, code),
            )
            db.execute(
                "UPDATE prx_394_outbox SET state=%s,attempts=attempts+1,due=%s,guid=%s WHERE id=%s AND rev=%s",
                (state, now + delays[count] if retry else 0, guid, key, rev),
            )
        print(key, rev, state, code)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "action", choices=["poll", "prepare", "push", "auto", "status", "retry"]
    )
    parser.add_argument("--id", type=int)
    parser.add_argument("--approve")
    args = parser.parse_args()
    os.umask(0o077)
    with psycopg.connect(os.environ["PRX_EXCHANGE_DSN"], autocommit=True) as db:
        if not db.execute("SELECT pg_try_advisory_lock(394,1)").fetchone()[0]:
            raise SystemExit("Exchange worker busy")
        if args.action == "poll":
            failed = False
            for i, box in enumerate(json.loads(os.environ["PRX_MAILBOXES"])):
                try:
                    poll(db, box, portal)
                except Exception as error:
                    print("mailbox", i, type(error).__name__)
                    failed = True
            return int(failed)
        if args.action == "status":
            for sql in [
                "SELECT box,uid,links FROM prx_390_inbox WHERE review ORDER BY created_at DESC LIMIT 100",
                "SELECT id,rev,state,attempts,due,guid,registration,approval FROM prx_394_outbox ORDER BY created_at DESC LIMIT 100",
            ]:
                for row in db.execute(sql):
                    print(*row)
            return 0
        org = int(os.environ["PRX_1C_ORG"])
        target = os.environ.get("PRX_1C_URL") or "pull"
        if args.action == "auto":
            if not os.getenv("PRX_1C_AUTO_INN") or not os.getenv("PRX_1C_AUTO_LIMIT"):
                raise SystemExit("Configure auto policy first")
            after = failures = 0
            while rows := portal(
                "prx394:candidates", f"--org={org}", f"--after={after}"
            ):
                for row in rows:
                    after = int(row["id"])
                    if db.execute(
                        "SELECT 1 FROM prx_394_outbox WHERE id=%s",
                        (f"prx-{org}-{after}",),
                    ).fetchone():
                        continue
                    try:
                        data = portal(
                            "prx394:snapshot",
                            f"--inline={int(target != 'pull')}",
                            f"--id={after}",
                            f"--org={org}",
                        )
                    except (subprocess.SubprocessError, StopIteration):
                        print("review", after)
                        failures += 1
                        continue
                    prepare(db, target, data, automatic=True)
            return int(bool(failures))
        if args.action == "push":
            if target == "pull":
                raise SystemExit("PULL mode")
            deliver(db, org, target, os.environ["PRX_1C_TOKEN"])
        elif not args.id or args.id < 1:
            parser.error("--id required")
        elif args.action == "retry":
            retried = db.execute(
                """WITH reset AS (
                    UPDATE prx_394_outbox SET attempts=0, due=0, state='pending', lease=NULL, updated_at=now()
                    WHERE organization_id=%s AND id=%s AND target=%s AND state='failed'
                    RETURNING id,rev
                )
                INSERT INTO prx_394_attempts(id,rev,ts,result)
                SELECT id,rev,extract(epoch FROM now()),'manual_retry' FROM reset""",
                (org, f"prx-{org}-{args.id}", target),
            )
            if not retried.rowcount:
                raise SystemExit("No failed delivery for this document and target")
        else:
            prepare(
                db,
                target,
                portal(
                    "prx394:snapshot",
                    f"--inline={int(target != 'pull')}",
                    f"--id={args.id}",
                    f"--org={org}",
                ),
                args.approve,
            )


if __name__ == "__main__":
    raise SystemExit(main())
