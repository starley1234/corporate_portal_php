"""Стенд разбора спецификаций (prx447): один этап на задачу.

PHP ставит задачу канала specbench.run с payload
    {run_id, stage_id, kind: pages|ocr|template|llm, params, template?, templates?}
и отдаёт по job_id (X-Worker-Token + X-PRX-Worker-Attempt):
    GET  /prx447_specbench/worker/<job>/file        исходный PDF
    GET  /prx447_specbench/worker/<job>/source      артефакт этапа-источника (OCR) для template/llm
    POST /prx447_specbench/worker/<job>/page/<n>    PNG страницы (этап pages)
    POST /prx447_specbench/worker/<job>/result      артефакт этапа или {error_code}

Содержательный «плохой» результат (шапка не найдена, модель вернула мусор) —
не сбой: это и есть то, что стенд должен показать. Терминальные коды
(настройка, битый PDF) сообщаются PHP один раз, как в prx400.
"""
from __future__ import annotations

import json
import logging
import tempfile
import time
from pathlib import Path

import httpx

from ... import job_api, site
from ...base import HandlerContext, PermanentJobError
from ...ocr.probe import probe_pdf
from . import engines, llm, render, template
from .limits import limits

CHANNEL = "specbench.run"
KINDS = ("pages", "ocr", "template", "llm")
log = logging.getLogger("prx.specbench")

# Зеркало Service_Prx447_Bench::FAILED_CODES (PHP принимает только их).
REPORTED_CODES = {
    "invalid_pdf", "encrypted_pdf", "page_limit", "result_too_large", "no_text",
    "ocr_config", "ocr_unavailable", "ocr_auth", "ocr_rejected", "ocr_invalid_response",
    "ocr_incomplete", "ocr_page_failed", "file_unavailable", "render_unavailable",
    "source_missing", "template_missing", "llm_config", "bad_payload",
}


def bench_limits(lim: dict) -> dict:
    return {k: lim[k] for k in ("max_pages", "max_text_bytes", "pdf_memory_mb")}


async def handle(ctx: HandlerContext, payload: dict) -> dict:
    job = ctx._current_job or {}
    job_id, attempt = int(job.get("id") or 0), int(job.get("attempts") or 0)
    if not job_id or not attempt:
        raise PermanentJobError("worker_config")
    base, source = site.module_api_config("PRX447_SPECBENCH", "/prx447_specbench/worker")
    if not site.valid_http_base(base) or not ctx.config.api_token:
        log.error("specbench.run job_id=%s php=%s (%s): проверьте адрес и WORKER_API_TOKEN",
                  job_id, site.safe_origin(base), source)
        raise PermanentJobError("worker_config")
    headers = {"X-Worker-Token": ctx.config.api_token, "X-PRX-Worker-Attempt": str(attempt),
               "Accept-Encoding": "identity"}
    url = f"{base}/{job_id}"
    try:
        return await _run(ctx, payload, headers, url, job_id)
    except PermanentJobError as e:
        if str(e) in REPORTED_CODES:
            await job_api.report_failure(headers, url, str(e))
        raise


async def _run(ctx: HandlerContext, payload: dict, headers: dict, url: str, job_id: int) -> dict:
    kind = payload.get("kind")
    params = payload.get("params") if isinstance(payload.get("params"), dict) else {}
    if kind not in KINDS:
        raise PermanentJobError("bad_payload")
    lim = limits()
    log.info("specbench.run job_id=%s stage=%s kind=%s", job_id, payload.get("stage_id"), kind)
    started = time.monotonic()
    async with httpx.AsyncClient(headers=headers, timeout=120, follow_redirects=False) as client:
        with tempfile.TemporaryDirectory(prefix="prx447_") as tmp:
            path = Path(tmp) / "document.pdf"
            await ctx.progress("download_pdf")
            await job_api.download_pdf(client, url + "/file", path, lim["max_pdf_bytes"])
            probe = await probe_pdf(path, local=True, limits=bench_limits(lim), text=(kind == "pages"))
            pages = int(probe["pages"])

            if kind == "pages":
                result = await _pages(ctx, client, url, path, pages, probe, lim)
            elif kind == "ocr":
                engine = params.get("engine")
                opts = engines.options(engine, params)
                result = {"engine": engine, "options": opts,
                          **await engines.recognize(engine, opts, path, pages, lim, ctx.progress)}
            elif kind == "template":
                src = await _source(client, url)
                forced = payload.get("template") if isinstance(payload.get("template"), dict) else None
                library = [t for t in (payload.get("templates") or []) if isinstance(t, dict)]
                if forced is None and not library:
                    raise PermanentJobError("template_missing")
                await ctx.progress("template")
                if src.get("kind") == "llm":
                    result = template.apply_rows(src, library, forced, lim["max_rows"])
                    result["source_engine"] = "llm · " + str(src.get("mode", ""))
                else:
                    result = template.apply(src.get("pages") or [], library, forced, lim["max_rows"])
                    result["source_engine"] = src.get("engine", "")
            else:
                mode = params.get("mode")
                src = await _source(client, url) if mode in ("text", "hybrid") else None
                tpl = payload.get("template") if isinstance(payload.get("template"), dict) else None
                extra = params.get("prompt_extra") if isinstance(params.get("prompt_extra"), str) else ""
                result = await llm.extract(mode, path, pages, (src or {}).get("pages"), tpl, extra, lim, ctx.progress)

            result.update({"kind": kind, "pages_total": pages,
                           "duration_ms": result.get("duration_ms") or int((time.monotonic() - started) * 1000)})
            body = json.dumps(result, ensure_ascii=False)
            if len(body.encode("utf-8")) > lim["max_result_bytes"]:
                raise PermanentJobError("result_too_large")
            await ctx.progress("store")
            await job_api.post_result(client, url + "/result", result)
    return {"status": "done", "job_id": job_id, "kind": kind}


async def _pages(ctx: HandlerContext, client: httpx.AsyncClient, url: str, path: Path, pages: int,
                 probe: dict, lim: dict) -> dict:
    layers = probe.get("text_layers") or []
    out = []
    for page in range(1, pages + 1):
        await ctx.progress("render", f"{page}/{pages}")
        png = await render.render_png(path, page, lim["render_width"])
        width, height = render.png_size(png)
        job_api.check(await client.post(f"{url}/page/{page}", content=png, headers={"Content-Type": "image/png"}))
        out.append({"page": page, "width": width, "height": height,
                    "has_text_layer": bool(layers[page - 1]) if page - 1 < len(layers) else None,
                    "text_layer_chars": len(layers[page - 1]) if page - 1 < len(layers) else None})
    return {"pages": out}


async def _source(client: httpx.AsyncClient, url: str) -> dict:
    data = job_api.check(await client.get(url + "/source"))
    if not isinstance(data, dict) or not isinstance(data.get("pages"), list):
        raise PermanentJobError("source_missing")
    return data
