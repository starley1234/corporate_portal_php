"""Сборка и проверка `drawing-result.v1` — универсального результата для ИС и LLM.

Контракт описан JSON Schema (`schema/drawing-result.v1.schema.json`). Любой
результат, который уходит наружу, проходит `validate()`. Сборщик сам считает
`stats` и убирает повторяющиеся предупреждения.
"""

from __future__ import annotations

import json
from functools import lru_cache
from importlib import resources

from .dxf_reader import DrawingError
from .model import BBox

SCHEMA_ID = "drawing-result.v1"
MAX_WARNINGS = 100

# Стандартные форматы ГОСТ 2.301, мм (ширина, высота) в книжной ориентации.
A_FORMATS = {"A0": (841, 1189), "A1": (594, 841), "A2": (420, 594), "A3": (297, 420), "A4": (210, 297)}


def sheet_format(width: float, height: float, tolerance: float = 0.03) -> str:
    """Формат листа по габариту; при нестандартных размерах — unknown."""
    long_side, short_side = max(width, height), min(width, height)
    for name, (w, h) in A_FORMATS.items():
        if abs(long_side - h) <= h * tolerance and abs(short_side - w) <= w * tolerance:
            return name
    return "unknown"


def sheet(sheet_no: int, width: float, height: float, title_block: dict | None = None) -> dict:
    return {
        "sheet_no": sheet_no,
        "format_name": sheet_format(width, height),
        "width_mm": round(max(width, 1e-3), 3),
        "height_mm": round(max(height, 1e-3), 3),
        "title_block": title_block,
    }


def make_entity(eid: str, type_: str, label: str | None, text: str | None, attributes: dict,
                bbox: list[float] | BBox, *, source: str, confidence: float,
                checks: list[str], status: str, sheet_no: int = 1) -> dict:
    return {
        "id": eid,
        "type": type_,
        "label": _cut(label, 255),
        "text": _cut(text, 4000),
        "attributes": {str(k)[:64]: _attr(v) for k, v in list(attributes.items())[:32]},
        "sheet_no": sheet_no,
        "bbox_mm": [round(float(v), 3) for v in bbox],
        "source": source,
        "model_confidence": round(float(confidence), 4),
        "checks": sorted(set(checks)),
        "status": status,
    }


def make_relation(frm: str, to: str, kind: str, sheet_no: int, source: str, status: str,
                  net_id: str | None = None) -> dict:
    rel = {"from": frm, "to": to, "kind": kind, "sheet_no": sheet_no, "source": source, "status": status}
    if net_id is not None:
        rel["net_id"] = _cut(net_id, 64)
    return rel


def build(kind: str, source: dict, sheets: list[dict], entities: list[dict], relations: list[dict],
          warnings: list[str], *, tiles_processed: int = 0, dropped: int = 0) -> dict:
    auto = sum(1 for e in entities if e["status"] == "auto")
    review = len(entities) - auto
    seen: list[str] = []
    for w in warnings:
        code = _cut(w, 96)
        if code and code not in seen:
            seen.append(code)
    doc = {
        "schema": SCHEMA_ID,
        "kind": kind,
        "source": source,
        "sheets": sheets,
        "entities": entities,
        "relations": relations,
        "warnings": seen[:MAX_WARNINGS],
        "stats": {
            "sheets_processed": len(sheets),
            "tiles_processed": tiles_processed,
            "entities_auto": auto,
            "entities_review": review,
            "dropped": dropped,
        },
    }
    validate(doc)
    return doc


@lru_cache(maxsize=1)
def load_schema() -> dict:
    raw = resources.files("prx_workers.drawing.schema").joinpath("drawing-result.v1.schema.json")
    return json.loads(raw.read_text(encoding="utf-8"))


def validate(doc: dict) -> None:
    """Проверка по JSON Schema. Нарушение — DrawingError('result_invalid')."""
    from jsonschema import Draft202012Validator

    validator = Draft202012Validator(load_schema())
    errors = sorted(validator.iter_errors(doc), key=lambda e: list(e.path))
    if errors:
        first = errors[0]
        path = "/".join(str(p) for p in first.path) or "<root>"
        raise DrawingError(f"result_invalid: {path}: {first.message[:160]}")


def _cut(value, limit: int):
    if value is None:
        return None
    text = str(value)
    return text[:limit] if text else None


def _attr(value):
    if value is None or isinstance(value, (int, float)) and not isinstance(value, bool):
        return value
    return str(value)[:255]
