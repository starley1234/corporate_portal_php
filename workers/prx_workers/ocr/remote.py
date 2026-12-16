"""Вызов внешнего OCR /parse для PDF."""

from __future__ import annotations

import logging
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

import httpx

from ..base import PermanentJobError
from ..ocr_client import OcrSettings
from .errors import DocumentJobError
from .probe import slice_pdf
from .text import bounded

MIB = 1024 ** 2

log = logging.getLogger("prx.ocr.remote")


async def extract_remote(path: Path, pages: int, *, max_text_bytes: int, transport=None, module: str | None = None) -> dict:
    try:
        settings = OcrSettings.from_env(module)
        url = urlsplit(settings.url)
        if (url.scheme not in ("http", "https") or not url.hostname or url.username is not None
                or url.fragment or not url.path.rstrip("/").endswith("/parse")):
            raise ValueError
        # URL может содержать свои query-параметры; обязательные параметры
        # профиля переопределяются здесь, а не отправляются в multipart data.
        target = httpx.URL(settings.url).copy_merge_params({
            **settings.extra_params, "engine": "auto", "output_format": "md", "ocr": "true",
        })
        headers = settings.headers()
        headers.setdefault("Accept-Encoding", "identity")
    except (RuntimeError, TypeError, ValueError, httpx.InvalidURL):
        raise PermanentJobError("ocr_config") from None

    # Keep the existing envelope at defaults; allow room for JSON escaping and metadata
    # when the configured text limit grows. bounded still validates the decoded text.
    max_response = max(8 * MIB, 8 * max_text_bytes)
    try:
        async with httpx.AsyncClient(timeout=settings.timeout, follow_redirects=False, transport=transport) as client:
            with path.open("rb") as pdf:
                async with client.stream("POST", target, headers=headers,
                                         files={"file": ("document.pdf", pdf, "application/pdf")}) as response:
                    status = response.status_code
                    if status in (408, 504):
                        raise DocumentJobError("ocr_timeout")
                    if status == 429 or status >= 500:
                        raise DocumentJobError("ocr_unavailable")
                    if status in (401, 403):
                        raise PermanentJobError("ocr_auth")
                    if status == 404 or 300 <= status < 400:
                        raise PermanentJobError("ocr_config")
                    if not response.is_success:
                        raise PermanentJobError("ocr_rejected")
                    raw = bytearray()
                    async for chunk in response.aiter_bytes(chunk_size=65536):
                        raw.extend(chunk)
                        if len(raw) > max_response:
                            raise PermanentJobError("result_too_large")
        data = __import__("json").loads(raw)
    except httpx.TimeoutException:
        raise DocumentJobError("ocr_timeout") from None
    except httpx.InvalidURL:
        raise PermanentJobError("ocr_config") from None
    except httpx.HTTPError:
        raise DocumentJobError("ocr_unavailable") from None
    except (ValueError, RecursionError):
        raise PermanentJobError("ocr_invalid_response") from None

    if not isinstance(data, dict):
        log.error("remote /parse вернул не объект: status=%s type=%s", status, type(data).__name__)
        raise PermanentJobError("ocr_invalid_response")
    # Канонично поле `content` (контракт /parse). `text` — старое поле
    # (OcrSettings/RemoteOcrProvider); принимаем как фолбэк, чтобы смена шлюза
    # не ломала документные пайплайны. Значения не логируем — это текст документа.
    text = data.get("content")
    if not isinstance(text, str):
        text = data.get("text")
    if not isinstance(text, str):
        log.error("remote /parse вернул не по контракту: status=%s keys=%s", status, sorted(data.keys()))
        raise PermanentJobError("ocr_invalid_response")
    # По контракту прототипа гарантировано только content. Не придумываем
    # число обработанных страниц, когда шлюз его явно не указал числом.
    processed = data.get("pages")
    processed = processed if type(processed) is int else None
    if processed is not None and processed != pages:
        log.error("remote /parse: pages=%s, а в PDF %s", processed, pages)
        raise PermanentJobError("ocr_incomplete")
    return {"text": bounded(text, max_text_bytes), "format": "markdown", "provider": "remote",
            "pages_total": pages, "pages_processed": processed, "warnings": []}


async def extract_remote_resilient(
    path: Path,
    pages: int,
    *,
    max_text_bytes: int,
    limits: dict,
    progress=None,
    transport=None,
    module: str | None = None,
    page_offset: int = 0,
) -> dict:
    """Извлечь документ целиком, при OCR timeout деля его пополам до страниц.

    Сетевые/конфигурационные и ошибки контракта не маскируются дроблением.
    Таймаут одного запроса обычно вызван слишком большим пакетом для OCR-шлюза;
    повторная обработка меньших PDF сохраняет порядок страниц и ограничение
    общего размера текста. Если не проходит даже одна страница — исходная
    ошибка таймаута уходит в очередь для обычного retry.
    """
    try:
        return await extract_remote(path, pages, max_text_bytes=max_text_bytes,
                                    transport=transport, module=module)
    except DocumentJobError as exc:
        if str(exc) != "ocr_timeout" or pages <= 1:
            raise

    async def report(phase: str, note: str) -> None:
        if progress is not None:
            await progress(phase, note)

    await report("ocr_remote_split", f"страницы {page_offset + 1}-{page_offset + pages} · деление после таймаута")

    async def extract_range(
        source: Path,
        first: int,
        last: int,
        source_offset: int,
        already_timed_out: bool = False,
    ) -> dict:
        expected = last - first + 1
        with tempfile.TemporaryDirectory(prefix="prx_ocr_part_") as tmp:
            part_path = Path(tmp) / "part.pdf"
            count = await slice_pdf(source, part_path, first, last, limits=limits)
            if count != expected:
                raise PermanentJobError("ocr_incomplete")
            absolute_first = source_offset + first
            absolute_last = source_offset + last
            await report("ocr_remote_part", f"страницы {absolute_first}-{absolute_last}")
            try:
                if already_timed_out:
                    raise DocumentJobError("ocr_timeout")
                result = await extract_remote(part_path, count, max_text_bytes=max_text_bytes,
                                              transport=transport, module=module)
            except DocumentJobError as exc:
                if str(exc) != "ocr_timeout" or expected <= 1:
                    raise
                middle = first + expected // 2 - 1
                await report("ocr_remote_split", f"страницы {absolute_first}-{absolute_last} · уменьшаю часть")
                left_pages = middle - first + 1
                child_offset = source_offset + first - 1
                left = await extract_range(part_path, 1, left_pages, child_offset)
                right = await extract_range(part_path, left_pages + 1, expected, child_offset)
                text = bounded(left["text"] + "\n\n" + right["text"], max_text_bytes)
                warnings = list(dict.fromkeys([*(left.get("warnings") or []), *(right.get("warnings") or [])]))
                return {
                    "text": text,
                    "format": "markdown",
                    "provider": "remote",
                    "pages_total": expected,
                    "pages_processed": int(left["pages_processed"]) + int(right["pages_processed"]),
                    "warnings": warnings,
                }

            result["pages_processed"] = result.get("pages_processed") if type(result.get("pages_processed")) is int else count
            result["pages_total"] = count
            return result

    return await extract_range(path, 1, pages, page_offset, already_timed_out=True)
