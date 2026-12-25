"""Канал `drawing.read`: чертёж (DXF или PDF-лист) → drawing-result.v1 для ИС и LLM.

Протокол (как у prx396, общий docs/SKELETON-ADR.md Д6):
  PHP ставит задачу с полезной нагрузкой {read_id, kind, source, profile?};
  воркер скачивает файл `{base}/{read_id}/file` (токен X-Worker-Token, номер попытки
  X-PRX-Worker-Attempt), считает результат и отправляет `{base}/{read_id}/result`
  с телом {"result": <drawing-result.v1>}.

DXF считается точно и быстро (поток, без LLM). PDF — через VLM по тайлам
(extract_tile), с heartbeat на каждом тайле, чтобы задача не считалась зависшей.
Ошибки разделены: постоянные (файл, профиль, конфигурация) не ретраются; временные
(сеть, LLM, рендер по таймауту) уходят на повтор очередью.
"""

from __future__ import annotations

import asyncio
import logging
import tempfile
from pathlib import Path

import httpx

from ... import job_api, site
from ...base import HandlerContext, PermanentJobError
from ...drawing import profile as profile_mod
from ...drawing.dxf_reader import DrawingError
from ...drawing.pipeline import analyze_dxf
from ...drawing.profile import ProfileError
from ...drawing.raster import analyze_pdf_raster
from ...drawing.vlm import extract_tile, model_override_notes
from ...ocr.errors import DocumentJobError

CHANNEL = "drawing.read"
PREFIX = "PRX410_DRAWING_READER"
DEFAULT_PATH = "/prx410_drawing_reader/worker"
MAX_FILE_BYTES = 150 * 1024 * 1024
SOURCES = ("dxf", "pdf")
KINDS = ("assembly", "electrical")
# Постоянные коды: повтор не поможет, задача завершается с этим кодом.
PERMANENT_CODES = frozenset({
    "invalid_dxf", "kind_invalid", "invalid_pdf", "vision_config", "file_unavailable",
    "profile_invalid", "result_invalid", "pdftoppm_unavailable", "empty_geometry",
})
log = logging.getLogger("prx.drawing_read")


async def _download(client: httpx.AsyncClient, url: str, path: Path) -> None:
    async with client.stream("GET", url) as response:
        job_api.check_status(response)  # стриминговый ответ: тело не читаем, только статус
        size = 0
        with path.open("xb") as fh:
            async for block in response.aiter_bytes(chunk_size=65536):
                size += len(block)
                if size > MAX_FILE_BYTES:
                    raise PermanentJobError("file_unavailable")
                fh.write(block)
        if not size:
            raise PermanentJobError("file_unavailable")


def _check_payload(payload: dict) -> tuple[int, str, str, dict]:
    read_id = payload.get("read_id")
    if not isinstance(read_id, int) or isinstance(read_id, bool) or read_id < 1:
        raise PermanentJobError("worker_config")
    kind = payload.get("kind")
    if kind not in KINDS:
        raise PermanentJobError("kind_invalid")
    source = payload.get("source")
    if source not in SOURCES:
        raise PermanentJobError("source_invalid")
    raw_profile = payload.get("profile") or {}
    if not isinstance(raw_profile, dict):
        raise PermanentJobError("profile_invalid")
    return read_id, kind, source, raw_profile


async def handle(ctx: HandlerContext, payload: dict, *, transport=None) -> dict:
    job = ctx._current_job or {}
    job_id, attempt = int(job.get("id") or 0), int(job.get("attempts") or 0)
    if not job_id or not attempt:
        raise PermanentJobError("worker_config")
    read_id, kind, source, raw_profile = _check_payload(payload)
    try:
        profile = profile_mod.from_dict(raw_profile) if raw_profile else profile_mod.default()
    except ProfileError:
        raise PermanentJobError("profile_invalid") from None

    base, origin = site.module_api_config(PREFIX, DEFAULT_PATH)
    if not site.valid_http_base(base) or not ctx.config.api_token:
        log.error("drawing.read job_id=%s php=%s (%s): проверьте адрес и WORKER_API_TOKEN",
                  job_id, site.safe_origin(base), origin)
        raise PermanentJobError("worker_config")
    headers = {"X-Worker-Token": ctx.config.api_token, "X-PRX-Worker-Attempt": str(attempt),
               "Accept-Encoding": "identity"}
    url = f"{base}/{read_id}"
    phase = "download"
    try:
        async with httpx.AsyncClient(headers=headers, timeout=60, follow_redirects=False,
                                     transport=transport) as client:
            with tempfile.TemporaryDirectory(prefix="prx410_") as tmp:
                path = Path(tmp) / ("drawing.dxf" if source == "dxf" else "sheet.pdf")
                await ctx.progress("download", f"{source}")
                await _download(client, url + "/file", path)

                phase = "analyze"
                await ctx.progress("analyze", f"{kind}/{source}")
                if source == "dxf":
                    doc = await asyncio.to_thread(analyze_dxf, path, kind, profile)
                else:
                    async def extractor(png, k, p):
                        await ctx.heartbeat()
                        return await extract_tile(png, k, p)

                    doc = await analyze_pdf_raster(path, kind, profile, extractor,
                                                   notes=model_override_notes(profile))

                phase = "store"
                await ctx.progress("store", f"entities={len(doc['entities'])}")
                response = await client.post(url + "/result", json={"result": doc})
                job_api.check(response)
                return {"read_id": read_id, "entities": len(doc["entities"]),
                        "warnings": doc["warnings"][:20]}
    except httpx.HTTPError as exc:
        log.warning("drawing.read job_id=%s read_id=%s stage=%s php=%s (%s): %s",
                    job_id, read_id, phase, site.safe_origin(base), origin, site.network_error(exc))
        raise DocumentJobError("worker_endpoint_unavailable") from None
    except OSError:
        raise DocumentJobError("worker_endpoint_unavailable") from None
    except DrawingError as exc:
        code = exc.code.split(":", 1)[0]
        if code in PERMANENT_CODES:
            raise PermanentJobError(code) from None
        raise DocumentJobError(code) from None
