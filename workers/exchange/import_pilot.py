"""One-shot migration of a stopped, single-organization pilot. Never opens SQLite for writing."""

import json
import os
import sqlite3
import sys
from pathlib import Path

import psycopg


def migrate(old, db, org):
    if org <= 0:
        raise ValueError("organization required")
    with db.transaction():
        db.execute(
            "LOCK TABLE prx_390_inbox,prx_394_outbox,prx_394_attempts IN EXCLUSIVE MODE"
        )
        if db.execute(
            "SELECT 1 FROM prx_390_inbox UNION ALL SELECT 1 FROM prx_394_outbox LIMIT 1"
        ).fetchone():
            raise ValueError("Destination must be empty")
        for box, uid, raw, links, review in old.execute(
            "SELECT box,uid,eml,links,review FROM inbox ORDER BY rowid"
        ):
            db.execute(
                "INSERT INTO prx_390_inbox(box,uid,organization_id,eml,links,review) VALUES(%s,%s,%s,%s,%s,%s)",
                (
                    box,
                    uid,
                    org,
                    raw,
                    links,
                    bool(review) or len(json.loads(links)) != 1,
                ),
            )
        for key, rev, target, payload, state, count, due, guid in old.execute(
            "SELECT id,rev,target,payload,state,attempts,due,guid FROM outbox"
        ):
            data = json.loads(payload)
            if (data["organization_id"], data["external_id"], data["revision"]) != (
                org,
                key,
                rev,
            ):
                raise ValueError("Check organization and revisions")
            db.execute(
                """INSERT INTO prx_394_outbox(id,rev,organization_id,target,payload,approval,state,attempts,due,guid)
                VALUES(%s,%s,%s,%s,%s,'pilot',%s,%s,%s,%s)""",
                (key, rev, org, target, payload.decode(), state, count, due, guid),
            )
        for attempt in old.execute("SELECT id,rev,ts,result FROM attempts"):
            db.execute("INSERT INTO prx_394_attempts VALUES(%s,%s,%s,%s)", attempt)


if __name__ == "__main__":
    with sqlite3.connect(
        Path(sys.argv[1]).resolve().as_uri() + "?mode=ro", uri=True
    ) as old, psycopg.connect(os.environ["PRX_EXCHANGE_DSN"]) as db:
        migrate(old, db, int(os.environ["PRX_1C_ORG"]))
