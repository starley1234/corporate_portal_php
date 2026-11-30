"""Движки распознавания стенда: каждый отдаёт страницы {page, text, lines[bbox]}.

  prx400     — ровно то, что сейчас делает prx400 (общий extract_pdf: текстовый
               слой страницы, иначе tesseract --psm 3; или шлюз при
               OCR_PROVIDER=remote). Эталон «как есть», без координат.
  pdf_layout — текстовый слой PDF со словами и координатами (pdftotext -bbox):
               строки по геометрии, колонки сохранены пробелами.
  tesseract  — tesseract TSV с выбранным --psm: слова с координатами и
               уверенностью; текст в порядке чтения OCR (plain) или по
               геометрии с колонками (layout).
  remote     — внешний шлюз /parse (Markdown), без координат и обычно без
               разбивки на страницы (тогда page = 0 — «весь документ»).
"""
from __future__ import annotations

import os
import time
from pathlib import Path

from ...base import PermanentJobError
from ...ocr import extract_pdf
from ...ocr.errors import DocumentJobError
from ...ocr.proc import run
from ...ocr.remote import extract_remote
from ...ocr_client import TESSERACT_LANGS
from . import layout, render

ENGINES = ("prx400", "pdf_layout", "tesseract", "remote")
PSM = (3, 4, 6, 11, 12)
TEXT_MODES = ("layout", "plain")


def ocr_limits(lim: dict) -> dict:
    return {k: lim[k] for k in ("max_pdf_bytes", "max_pages", "max_text_bytes", "pdf_memory_mb")}


def options(engine: str, raw: dict) -> dict:
    """Проверенные параметры движка (из payload; неизвестное — bad_payload, без тихих дефолтов)."""
    if engine not in ENGINES:
        raise PermanentJobError("bad_payload")
    if engine != "tesseract":
        return {}
    psm = raw.get("psm", 6)
    mode = raw.get("text_mode", "layout")
    if psm not in PSM or mode not in TEXT_MODES:
        raise PermanentJobError("bad_payload")
    return {"psm": psm, "text_mode": mode}


async def recognize(engine: str, opts: dict, path: Path, pages: int, lim: dict, progress) -> dict:
    """Распознать PDF движком → {pages: [...], warnings, provider}."""
    started = time.monotonic()
    if engine == "prx400":
        out = await _prx400(path, lim, progress)
    elif engine == "pdf_layout":
        out = await _pdf_layout(path, pages, progress)
    elif engine == "tesseract":
        out = await _tesseract(path, pages, opts, lim, progress)
    else:
        out = await _remote(path, pages, lim, progress)
    total = sum(len(p["text"].encode("utf-8")) for p in out["pages"])
    if total > lim["max_text_bytes"]:
        raise PermanentJobError("result_too_large")
    out["chars"] = sum(len(p["text"]) for p in out["pages"])
    out["duration_ms"] = int((time.monotonic() - started) * 1000)
    return out


async def _prx400(path: Path, lim: dict, progress) -> dict:
    try:
        ocr = await extract_pdf(path, limits=ocr_limits(lim), module="PRX447",
                                progress=lambda stage, detail="": progress(stage, detail))
    except PermanentJobError as e:
        if str(e) != "no_text":
            raise
        return {"pages": [], "warnings": ["no_text"], "provider": "prx400"}
    texts = ocr.get("page_texts")
    if isinstance(texts, list) and texts:
        pages = [{"page": i, "text": t, "lines": [{"text": ln} for ln in t.splitlines()]}
                 for i, t in enumerate(texts, 1)]
    else:
        pages = _split_pages(ocr.get("text", ""))
    # «tesseract» у prx400 значит локальный путь: текстовый слой страницы, tesseract — только где слоя нет.
    name = str(ocr.get("provider", ""))
    code = {"tesseract": "prx400.local", "remote": "prx400.remote"}.get(name, "prx400")
    return {"pages": pages, "warnings": list(ocr.get("warnings") or []), "provider": code}


async def _pdf_layout(path: Path, pages: int, progress) -> dict:
    out, warnings = [], []
    for page in range(1, pages + 1):
        await progress("pdf_words", f"{page}/{pages}")
        words, width, height = await render.pdf_words(path, page)
        text, lines = layout.lines_from_words(words, width, height, "layout")
        if not text.strip():
            warnings.append(f"page_{page}_no_text_layer")
        out.append({"page": page, "text": text, "lines": lines, "words": len(words)})
    return {"pages": out, "warnings": warnings, "provider": "pdftotext"}


async def _tesseract(path: Path, pages: int, opts: dict, lim: dict, progress) -> dict:
    out, warnings = [], []
    for page in range(1, pages + 1):
        await progress("tesseract", f"{page}/{pages} psm={opts['psm']}")
        png = await render.render_png(path, page, lim["ocr_width"])
        width, height = render.png_size(png)
        image = path.parent / f"ocr_{page}.png"
        image.write_bytes(png)
        try:
            rc, tsv = await run("tesseract", str(image), "stdout", "-l", TESSERACT_LANGS, "--psm", str(opts["psm"]),
                                "-c", "preserve_interword_spaces=1", "tsv",
                                timeout=90, env={**os.environ, "OMP_THREAD_LIMIT": "1"})
        except FileNotFoundError:
            raise PermanentJobError("ocr_unavailable") from None
        except TimeoutError:
            raise DocumentJobError("ocr_timeout") from None
        finally:
            image.unlink(missing_ok=True)
        if rc:
            raise PermanentJobError("ocr_page_failed")
        words = layout.parse_tesseract_tsv(tsv.decode("utf-8", errors="replace"))
        text, lines = layout.lines_from_words(words, width, height, opts["text_mode"])
        if not text.strip():
            warnings.append(f"page_{page}_empty")
        out.append({"page": page, "text": text, "lines": lines, "words": len(words),
                    "mean_conf": layout.mean_conf(words)})
    return {"pages": out, "warnings": warnings, "provider": "tesseract"}


async def _remote(path: Path, pages: int, lim: dict, progress) -> dict:
    await progress("ocr_remote")
    ocr = await extract_remote(path, pages, max_text_bytes=lim["max_text_bytes"], module="PRX447")
    return {"pages": _split_pages(ocr.get("text", "")), "warnings": list(ocr.get("warnings") or []),
            "provider": "remote", "format": ocr.get("format", "")}


def _split_pages(text: str) -> list[dict]:
    """Текст без постраничной разбивки: по \\f, если есть; иначе один блок page=0."""
    parts = text.split("\f") if "\f" in text else [text]
    numbered = len(parts) > 1
    return [{"page": i if numbered else 0, "text": t, "lines": [{"text": ln} for ln in t.splitlines()]}
            for i, t in enumerate(parts, 1)]
