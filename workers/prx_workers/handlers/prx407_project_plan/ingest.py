"""Файл → абзацы с якорями. Скан читает общий OCR-слой."""
from __future__ import annotations

import hashlib
import os
import tempfile
from pathlib import Path

import httpx

from ... import job_api
from ...base import HandlerContext, PermanentJobError
from ...ocr.errors import DocumentJobError
from . import documents, job

CHANNEL = "project-plan.ingest"


def _env_int(name: str, default: int, minimum: int, maximum: int) -> int:
    raw = os.getenv(name, "").strip()
    return int(raw) if raw.isdecimal() and minimum <= int(raw) <= maximum else default


async def work(client: httpx.AsyncClient, url: str, data: dict, ctx: HandlerContext) -> dict:
    limits = {**data["limits"], "pdf_memory_mb": _env_int("PRX407_PDF_MEMORY_MB", 512, 64, 4096), "max_pdf_bytes": data["limits"]["max_file_bytes"]}
    with tempfile.TemporaryDirectory(prefix="prx407-") as folder:
        path = Path(folder) / f"document.{data['format']}"
        digest, size = hashlib.sha256(), 0
        async with client.stream("GET", url + "/file") as response:
            job_api.check_status(response)
            with path.open("xb") as target:
                async for block in response.aiter_bytes(65536):
                    size += len(block)
                    if size > limits["max_file_bytes"]:
                        raise PermanentJobError("file_unavailable")
                    digest.update(block)
                    target.write(block)
        if digest.hexdigest() != data["sha256"]:
            raise DocumentJobError("worker_endpoint_unavailable")
        await ctx.progress("text")
        rows, pages = await documents.extract(path, data["format"], limits, ctx.progress)
    return {"paragraphs": rows, "pages": pages}


async def handle(ctx: HandlerContext, payload: dict, *, transport: httpx.AsyncBaseTransport | None = None) -> dict:
    return await job.run(ctx, "ingest", work, transport)
