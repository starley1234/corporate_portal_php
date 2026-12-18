"""Single-host pilot: durable, operator-approved snapshots and IMAP journal."""

import argparse
import fcntl
import hashlib
import http.client
import json
import os
import sqlite3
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


def database(path):
    db = sqlite3.connect(path)
    db.executescript("""
        CREATE TABLE IF NOT EXISTS inbox(box TEXT, uid INTEGER, eml BLOB, links TEXT, review INTEGER,
            PRIMARY KEY(box,uid));
        CREATE TABLE IF NOT EXISTS outbox(id TEXT, rev INTEGER, target TEXT, payload BLOB,
            state TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, due INTEGER DEFAULT 0,
            guid TEXT, PRIMARY KEY(id,rev));
        CREATE TABLE IF NOT EXISTS attempts(id TEXT, rev INTEGER, ts INTEGER, result TEXT);
    """)
    return db


def prepare(db, target, data, approval):
    key = data["external_id"]
    prev = db.execute(
        "SELECT rev,state,payload,target FROM outbox WHERE id=? ORDER BY rev DESC LIMIT 1",
        (key,),
    ).fetchone()
    if prev and (prev[1] != "delivered" or target != prev[3]):
        raise ValueError("Previous revision pending or target changed")
    if prev and dict(json.loads(prev[2]), revision=None) == dict(data, revision=None):
        raise ValueError("Already delivered")
    rev = prev[0] + 1 if prev else 1
    data = dict(data, revision=rev)
    payload = json.dumps(data, sort_keys=True, ensure_ascii=False).encode()
    digest = hashlib.sha256(target.encode() + b"\0" + payload).hexdigest()
    if not approval:
        preview = dict(
            data,
            attachments=[
                {k: v for k, v in f.items() if k != "content_base64"}
                for f in data["attachments"]
            ],
        )
        print(json.dumps(preview, ensure_ascii=False, indent=2), digest, sep="\n")
        return digest
    if digest != approval:
        raise ValueError("Snapshot changed")
    with db:
        db.execute(
            "INSERT INTO outbox(id,rev,target,payload) VALUES(?,?,?,?)",
            (key, rev, target, payload),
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
        """SELECT id,rev,attempts FROM outbox WHERE state IN ('pending','retry')
        AND due<=? AND target=? AND id LIKE ? ORDER BY due LIMIT 20""",
        (time.time(), target, f"prx-{int(org)}-%"),
    ).fetchall()
    for key, rev, count in rows:
        payload = db.execute(
            "SELECT payload FROM outbox WHERE id=? AND rev=?", (key, rev)
        ).fetchone()[0]
        try:
            code, guid = send(target, token, key, rev, payload)
        except (OSError, http.client.HTTPException):
            code, guid = "network", None
        except (ValueError, RecursionError):
            code, guid = "bad_ack", None
        transient = code in ("network", "408", "429") or code.startswith("5")
        retry = transient and count < len(delays)
        state = "delivered" if guid else "retry" if retry else "failed"
        now = int(time.time())
        with db:
            db.execute("INSERT INTO attempts VALUES(?,?,?,?)", (key, rev, now, code))
            db.execute(
                "UPDATE outbox SET state=?,attempts=attempts+1,due=?,guid=? WHERE id=? AND rev=?",
                (state, now + delays[count] if retry else 0, guid, key, rev),
            )
        print(key, rev, state, code)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "action", choices=["poll", "prepare", "push", "status", "retry"]
    )
    parser.add_argument("--id", type=int)
    parser.add_argument("--approve")
    args = parser.parse_args()
    os.umask(0o077)
    root = Path(os.environ["PRX_EXCHANGE_DIR"]).resolve()
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    if root.stat().st_mode & 0o077:
        raise PermissionError("Use a private directory (0700)")
    with (root / "exchange.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        db = database(root / "exchange.sqlite")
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
                "SELECT box,uid,links FROM inbox WHERE review=1 ORDER BY rowid DESC LIMIT 100",
                "SELECT id,rev,state,attempts,due,guid FROM outbox ORDER BY rowid DESC LIMIT 100",
            ]:
                for row in db.execute(sql):
                    print(*row)
            return 0
        org = int(os.environ["PRX_1C_ORG"])
        target = os.environ["PRX_1C_URL"]
        if args.action == "push":
            deliver(db, org, target, os.environ["PRX_1C_TOKEN"])
        elif not args.id or args.id < 1:
            parser.error("--id required")
        elif args.action == "retry":
            with db:
                db.execute(
                    "UPDATE outbox SET attempts=0,due=0,state='pending' WHERE id=? AND target=? AND state='failed'",
                    (f"prx-{org}-{args.id}", target),
                )
        else:
            prepare(
                db,
                target,
                portal("prx394:snapshot", f"--id={args.id}", f"--org={org}"),
                args.approve,
            )


if __name__ == "__main__":
    raise SystemExit(main())
