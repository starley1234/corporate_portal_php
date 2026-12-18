"""Example adapter: save normalized messages as JSON + files, without portal coupling."""
import argparse
import base64
import json
import os
from dataclasses import asdict
from pathlib import Path

from .reader import ImapConfig, ImapReader


def main() -> None:
    parser = argparse.ArgumentParser(description="Read new IMAP mail into a local JSONL archive")
    parser.add_argument("--limit", type=int, default=20)
    parser.add_argument("--output", default="imap-output")
    args = parser.parse_args()
    config = ImapConfig(host=os.environ["IMAP_HOST"], username=os.environ["IMAP_USER"],
                        password_env=os.environ.get("IMAP_PASSWORD_ENV", "IMAP_PASSWORD"),
                        folder=os.environ.get("IMAP_FOLDER", "INBOX"),
                        port=int(os.environ.get("IMAP_PORT", "993")))
    output = Path(args.output).resolve()
    output.mkdir(parents=True, exist_ok=True)
    def save(message):
        # Each message is one atomic directory; JSON excludes raw bytes and stores attachments separately.
        target = output / message.idempotency_key
        target.mkdir(exist_ok=True)
        for index, attachment in enumerate(message.attachments):
            (target / f"attachment-{index:02d}").write_bytes(attachment.content)
        record = {key: value for key, value in asdict(message).items() if key not in ("raw", "attachments")}
        record["attachments"] = [{"filename": a.filename, "content_type": a.content_type,
                                  "size": a.size, "sha256": a.sha256,
                                  "stored_as": f"attachment-{i:02d}"}
                                 for i, a in enumerate(message.attachments)]
        record["raw_eml_base64"] = base64.b64encode(message.raw).decode("ascii")
        temp = target / "message.json.tmp"
        temp.write_text(json.dumps(record, ensure_ascii=False, indent=2), encoding="utf-8")
        temp.replace(target / "message.json")
        print(f"saved uid={message.uid} key={message.idempotency_key}")
    reader = ImapReader(config, output / "checkpoint.sqlite3")
    print(f"Processed: {reader.poll(save, limit=args.limit)}")


if __name__ == "__main__":
    main()
