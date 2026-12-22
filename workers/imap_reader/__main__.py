"""Example adapter: save normalized messages as JSON + files, without portal coupling."""
import argparse
import logging
import os
from pathlib import Path

from .archive import archive
from .reader import ImapConfig, ImapReader


def main() -> None:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    parser = argparse.ArgumentParser(description="Read new IMAP mail into a local JSON archive")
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
        archive(output, message)
        print(f"saved uid={message.uid} key={message.idempotency_key}")

    reader = ImapReader(config, output / "checkpoint.sqlite3")
    print(f"Processed: {reader.poll(save, limit=args.limit)}")


if __name__ == "__main__":
    main()
