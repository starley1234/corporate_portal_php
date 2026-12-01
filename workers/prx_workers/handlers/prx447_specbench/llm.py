"""LLM-этап стенда: три способа дать модели страницу спецификации.

  text   — только текст OCR страницы (любая текстовая модель);
  vision — только картинка страницы (как vision-режим prx400);
  hybrid — картинка + текст OCR той же страницы: символы (обозначения, числа)
           модель берёт из OCR, структуру таблицы — с картинки. Для локальных
           моделей это обычно точнее обоих вариантов по отдельности.

Каждая страница — отдельный запрос. В артефакт уходят промпт, сырой ответ
модели, ошибка разбора, токены и время — чтобы было видно, где именно модель
ошиблась: не увидела строку, склеила две, придумала число или вернула не JSON.
"""
from __future__ import annotations

import base64
import logging
import re
import time
from pathlib import Path

from ...base import PermanentJobError
from ..prx400_specflow import parse
from . import render

log = logging.getLogger("prx.specbench")

MODES = ("text", "vision", "hybrid")
_POS_PATH = re.compile(r"^\d{1,4}(?:\.\d{1,4}){0,7}$")
MAX_PROMPT_EXTRA = 2000
MAX_TEXT_CHARS = 24000
MAX_RAW_CHARS = 60000

SYSTEM = (
    "Ты извлекаешь строки таблицы из спецификаций и ведомостей (ЕСКД, ведомости оборудования, BOM). "
    "Возвращай ТОЛЬКО строки позиций. Шапку таблицы, номера граф, штамп, заголовки разделов "
    "(Документация, Сборочные единицы, Детали, Стандартные изделия, Прочие изделия, Материалы) "
    "и итоговые строки не возвращай; раздел пиши в поле section строк под ним. "
    "Многострочное наименование склеивай в одно raw_name. Числа — без пробелов и единиц. "
    "Ничего не придумывай: если графы нет или она пустая — оставь поле пустым (null). "
    "Если строк нет — верни пустой список."
)

DEFAULT_HINT = "Колонки: Поз.; Обозначение; Наименование; Кол.; Ед. изм.; Цена; Сумма; Примечание."


def columns_hint(tpl: dict | None) -> str:
    """Синонимы колонок шаблона → подсказка модели."""
    columns = ((tpl or {}).get("table_rules") or {}).get("columns") or {}
    if not columns:
        return DEFAULT_HINT
    parts = []
    for key, meta in columns.items():
        syn = ", ".join(str(m) for m in ((meta or {}).get("match") or []) if isinstance(m, str))
        parts.append(f"{key} ← {syn}" if syn else key)
    return "Колонки (поле ← как называется в документе): " + "; ".join(parts) + "."


def user_prompt(mode: str, page: int, pages: int, hint: str, ocr_text: str, extra: str) -> str:
    where = f"Страница {page} из {pages}." if page else "Весь документ."
    task = "Извлеки строки позиций (pos, pos_path, level, section, raw_name, code_doc, qty, unit, unit_price, total_price)."
    if mode == "vision":
        body = f"{where} {hint} {task} Таблица — на изображении."
    elif mode == "hybrid":
        body = (f"{where} {hint} {task} Структуру таблицы (какая строка, какая графа) определяй по изображению, "
                "а символы — обозначения, марки, числа — бери из текста OCR ниже: он точнее передаёт буквы и цифры, "
                "но может перепутать порядок граф и разорвать строки.\n\nТекст OCR страницы:\n<<<\n"
                + ocr_text + "\n>>>")
    else:
        body = (f"{where} {hint} {task} Ниже — текст страницы после OCR; графы таблицы разделены пробелами, "
                "строки могут быть разорваны.\n\n<<<\n" + ocr_text + "\n>>>")
    if extra:
        body += "\n\nДополнительные указания: " + extra
    return body


def normalize_rows(items: list, page: int) -> list[dict]:
    """Строки модели → строки prx400 (те же поля, что у текстового парсера)."""
    rows = []
    for r in items:
        path = (r.pos_path or "").strip().rstrip(".")
        if not _POS_PATH.match(path):
            path = str(r.pos) if isinstance(r.pos, int) and 0 <= r.pos <= 9999 else ""
        row = {
            "pos": int(path.rsplit(".", 1)[-1]) if path else r.pos, "pos_path": path or None, "page": page,
            "section": (r.section or "").strip()[:255], "raw_name": (r.raw_name or "").strip()[:4000],
            "code_doc": (r.code_doc or "").strip()[:255], "qty": r.qty, "unit": (r.unit or "").strip()[:16],
            "unit_price": r.unit_price, "total_price": r.total_price, "flags": [],
        }
        if isinstance(r.level, int) and 0 <= r.level <= 20:
            row["level"] = r.level
        rows.append(row)
    return rows


def _schema():
    """Pydantic-схема ответа (импорт лениво: OCR/шаблон не требуют LLM-зависимостей)."""
    from pydantic import BaseModel, Field  # noqa: PLC0415

    class Row(BaseModel):
        pos: int | None = Field(default=None, description="Позиция (графа «Поз.»), последнее число номера")
        pos_path: str | None = Field(default=None, description="Номер позиции целиком: 3 или 1.2.3")
        level: int | None = Field(default=None, description="Уровень BOM, если есть графа «Уровень»")
        section: str = Field(default="", description="Раздел, под которым стоит строка")
        raw_name: str = Field(default="", description="Наименование полностью")
        code_doc: str = Field(default="", description="Обозначение / тип, марка / ГОСТ")
        qty: float | None = Field(default=None, description="Количество")
        unit: str = Field(default="", description="Единица измерения")
        unit_price: float | None = Field(default=None, description="Цена за единицу")
        total_price: float | None = Field(default=None, description="Сумма")

    class Page(BaseModel):
        rows: list[Row] = Field(default_factory=list)

    return Page


async def extract(mode: str, path: Path, pages: int, ocr_pages: list[dict] | None, tpl: dict | None,
                  extra: str, lim: dict, progress) -> dict:
    """Строки по страницам + всё, что нужно для разбора полётов."""
    from langchain_core.messages import HumanMessage, SystemMessage  # noqa: PLC0415

    from ...langchain_llm import arun_structured_messages_raw, model_name  # noqa: PLC0415

    if mode not in MODES:
        raise PermanentJobError("bad_payload")
    extra = (extra or "").strip()[:MAX_PROMPT_EXTRA]
    hint = columns_hint(tpl)
    schema = _schema()
    if mode == "vision":
        targets = [{"page": p, "text": ""} for p in range(1, pages + 1)]
    else:
        if not ocr_pages:
            raise PermanentJobError("source_missing")
        targets = sorted(ocr_pages, key=lambda p: int(p.get("page") or 0))
    warnings = []
    if len(targets) > lim["max_llm_pages"]:
        warnings.append("llm_pages_truncated")
        targets = targets[: lim["max_llm_pages"]]

    out_pages, rows, failed = [], [], 0
    for target in targets:
        page = int(target.get("page") or 0)
        text = str(target.get("text") or "")
        if len(text) > MAX_TEXT_CHARS:
            text = text[:MAX_TEXT_CHARS]
            warnings.append(f"page_{page}_text_truncated")
        prompt = user_prompt(mode, page, pages, hint, text, extra)
        content: list | str = prompt
        image_note = None
        if mode in ("vision", "hybrid"):
            if page < 1:
                raise PermanentJobError("source_missing")  # «весь документ» без страниц картинке не сопоставить
            png = await render.render_png(path, page, lim["render_width"])
            w, h = render.png_size(png)
            image_note = f"PNG {w}×{h}"
            content = [{"type": "text", "text": prompt},
                       {"type": "image_url", "image_url": {"url": "data:image/png;base64," + base64.b64encode(png).decode("ascii")}}]
        await progress("llm_page", f"{page or 'весь'}/{pages} {mode}")
        started = time.monotonic()
        entry = {"page": page, "prompt": {"system": SYSTEM, "user": prompt, "image": image_note}}
        try:
            answer = await arun_structured_messages_raw(
                schema, [SystemMessage(content=SYSTEM), HumanMessage(content=content)], timeout=lim["llm_timeout_sec"])
        except RuntimeError as e:  # LOCAL_API_URL / DEFAULT_LLM_MODEL не заданы
            log.error("specbench llm: config=%s", e)
            raise PermanentJobError("llm_config") from None
        except Exception as e:  # noqa: BLE001 — сеть, модель без vision, таймаут: видно в артефакте
            entry.update({"error": type(e).__name__, "raw": "", "rows": [], "usage": {}})
            failed += 1
        else:
            got = normalize_rows(answer["parsed"].rows if answer["parsed"] is not None else [], page)
            entry.update({"error": answer["error"], "raw": answer["raw"][:MAX_RAW_CHARS], "rows": got,
                          "usage": answer["usage"]})
            rows += got
            if answer["parsed"] is None:
                failed += 1
        entry["duration_ms"] = int((time.monotonic() - started) * 1000)
        out_pages.append(entry)
        log.info("specbench llm: page=%s mode=%s rows=%d error=%s", page, mode, len(entry["rows"]), entry["error"] or "-")

    rules = (tpl or {}).get("table_rules") or {"math_checks": [
        {"rule": "qty * unit_price == total_price"}, {"rule": "is_continuous_sequence(pos)"}]}
    for r in rows:
        r.setdefault("flags", [])
    parse.normalize_levels(rows)
    math = parse.run_math_checks(rows, {}, rules) if rows else None
    return {"mode": mode, "model": model_name(), "template_id": (tpl or {}).get("template_id", ""),
            "pages": out_pages, "rows": rows[: lim["max_rows"]], "math": math, "warnings": warnings,
            "failed_pages": failed, "prompt_extra": extra}
