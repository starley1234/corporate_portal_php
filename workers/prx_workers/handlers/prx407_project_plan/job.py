"""Общее для каналов project-plan.*: вход и результат — через PHP, в очереди данных нет.

Воркер только читает документ и спрашивает модель. Цитаты, единицы, суммы и
применимость проверяет PHP. Текст документов, промпты и ответы в журнал не пишутся.
"""
from __future__ import annotations

import logging
from typing import Awaitable, Callable

import httpx

from ... import job_api, site
from ...base import HandlerContext, PermanentJobError
from ...ocr.errors import DocumentJobError

PERMANENT_CODES = {
    "invalid_result", "result_too_large", "input_too_large", "llm_config", "file_unavailable", "worker_auth", "worker_config", "invalid_document",
    "encrypted_document", "no_text", "too_many_pages", "text_too_large", "ocr_unavailable", "ocr_failed",
}
# Коды общего OCR-слоя → коды модуля.
DOCUMENT_CODES = {"invalid_pdf": "invalid_document", "encrypted_pdf": "encrypted_document", "page_limit": "too_many_pages",
                  "ocr_config": "ocr_unavailable", "ocr_auth": "ocr_unavailable",
                  "ocr_incomplete": "ocr_failed", "ocr_invalid_response": "ocr_failed", "ocr_page_failed": "ocr_failed", "ocr_rejected": "ocr_failed"}
Work = Callable[[httpx.AsyncClient, str, dict, HandlerContext], Awaitable[dict]]
log = logging.getLogger("prx.project_plan")


async def run(ctx: HandlerContext, kind: str, work: Work, transport: httpx.AsyncBaseTransport | None = None) -> dict:
    """Взять вход по lease, выполнить work, отдать результат. Постоянную ошибку сообщить PHP сразу."""
    job = ctx._current_job or {}
    job_id, attempt = int(job.get("id") or 0), int(job.get("attempts") or 0)
    base, source = site.module_api_config("PRX407_PROJECT_PLAN", "/prx407_project_plan/worker")
    if job_id < 1 or attempt < 1 or not site.valid_http_base(base) or not ctx.config.api_token:
        log.error("project-plan job_id=%s php=%s (%s): check APP_URL and WORKER_API_TOKEN", job_id, site.safe_origin(base), source)
        raise PermanentJobError("worker_config")

    headers = {"X-Worker-Token": ctx.config.api_token, "X-PRX-Worker-Attempt": str(attempt), "Accept-Encoding": "identity"}
    url = f"{base}/{job_id}"
    try:
        async with httpx.AsyncClient(headers=headers, timeout=120, follow_redirects=False, transport=transport) as client:
            await ctx.progress("input")
            data = job_api.check(await client.get(url + "/input"))
            if not isinstance(data, dict) or data.get("kind") != kind:
                raise PermanentJobError("file_unavailable")
            result = await work(client, url, data, ctx)
            await ctx.progress("store")
            reply = await job_api.post_result(client, url + "/result", result)
            log.info("project-plan.%s job_id=%s status=%s", kind, job_id, reply.get("status", "unknown"))
            return {"job_id": job_id, "status": reply.get("status", "succeeded")}
    except PermanentJobError as exc:
        code = DOCUMENT_CODES.get(str(exc), str(exc))
        if code in PERMANENT_CODES:
            await job_api.report_failure(headers, url, code)
            raise PermanentJobError(code) from None
        raise
    except DocumentJobError as exc:
        # Временный отказ: повторит очередь, а код останется из списка модуля.
        if str(exc) == "ocr_timeout":
            raise DocumentJobError("ocr_failed") from None
        raise
