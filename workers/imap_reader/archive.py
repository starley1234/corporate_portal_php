"""Shared JSON + files archive adapter used by the CLI and the web UI."""
from __future__ import annotations

import base64
import json
from dataclasses import asdict
from pathlib import Path

from .reader import EmailMessage


def archive(output: Path, message: EmailMessage) -> None:
    """Persist one message as an atomic directory: attachments first, then message.json."""
    target = output / message.idempotency_key
    target.mkdir(exist_ok=True)
    attachments = []
    for index, attachment in enumerate(message.attachments):
        filename = f"attachment-{index:02d}"
        temp = target / f"{filename}.tmp"
        temp.write_bytes(attachment.content)
        temp.replace(target / filename)
        attachments.append({"filename": attachment.filename, "content_type": attachment.content_type,
                            "size": attachment.size, "sha256": attachment.sha256, "stored_as": filename})
    record = {key: value for key, value in asdict(message).items() if key not in ("raw", "attachments")}
    record["attachments"] = attachments
    record["raw_eml_base64"] = base64.b64encode(message.raw).decode("ascii")
    temp = target / "message.json.tmp"
    temp.write_text(json.dumps(record, ensure_ascii=False, indent=2), encoding="utf-8")
    temp.replace(target / "message.json")
