"""Выгрузка drawing-result.v1 в XLSX и текст для LLM.

XLSX — производная от JSON, без новой логики. Ячейки со строкой, которая начинается с
`=`, `+`, `-` или `@`, получают апостроф: openpyxl иначе сохранит её как формулу, а текст
с листа чертежа не должен выполняться в Excel (защита от CSV/формульной инъекции).
"""

from __future__ import annotations

import io
import json

HEADERS_ENTITIES = ["id", "тип", "обозначение", "текст", "статус", "уверенность модели",
                    "лист", "x0, мм", "y0, мм", "x1, мм", "y1, мм", "проверки", "источник", "атрибуты"]
HEADERS_RELATIONS = ["из", "в", "вид", "статус", "источник", "цепь", "лист"]
HEADERS_SHEETS = ["лист", "формат", "ширина, мм", "высота, мм", "обозначение", "наименование", "масштаб", "разработчик"]


def safe_cell(value):
    if isinstance(value, str) and value[:1] in ("=", "+", "-", "@"):
        return "'" + value
    if isinstance(value, (list, dict)):
        return safe_cell(json.dumps(value, ensure_ascii=False))
    return value


def _rows(doc: dict) -> dict[str, tuple[list[str], list[list]]]:
    ents = []
    for e in doc.get("entities", []):
        box = e.get("bbox_mm") or [None, None, None, None]
        ents.append([e.get("id"), e.get("type"), e.get("label"), e.get("text"), e.get("status"),
                     e.get("model_confidence"), e.get("sheet_no"), *box,
                     ", ".join(e.get("checks") or []), e.get("source"), e.get("attributes") or {}])
    rels = [[r.get("from"), r.get("to"), r.get("kind"), r.get("status"), r.get("source"),
             r.get("net_id"), r.get("sheet_no")] for r in doc.get("relations", [])]
    sheets = []
    for sh in doc.get("sheets", []):
        tb = sh.get("title_block") or {}
        sheets.append([sh.get("sheet_no"), sh.get("format_name"), sh.get("width_mm"), sh.get("height_mm"),
                       tb.get("designation"), tb.get("name"), tb.get("scale"), tb.get("developer")])
    stats = doc.get("stats", {})
    return {
        "Листы": (HEADERS_SHEETS, sheets),
        "Сущности": (HEADERS_ENTITIES, ents),
        "Связи": (HEADERS_RELATIONS, rels),
        "Предупреждения": (["код"], [[w] for w in doc.get("warnings", [])]),
        "Статистика": (["показатель", "значение"], [[k, v] for k, v in stats.items()]),
    }


def to_xlsx(doc: dict) -> bytes:
    from openpyxl import Workbook
    from openpyxl.styles import Font

    wb = Workbook()
    wb.remove(wb.active)
    for title, (headers, rows) in _rows(doc).items():
        ws = wb.create_sheet(title)
        ws.append(headers)
        for cell in ws[1]:
            cell.font = Font(bold=True)
        for row in rows:
            ws.append([safe_cell(v) for v in row])
        ws.freeze_panes = "A2"
        ws.auto_filter.ref = ws.dimensions
        for col in ws.columns:
            width = max((len(str(c.value)) for c in col[:200] if c.value is not None), default=8)
            ws.column_dimensions[col[0].column_letter].width = min(max(width + 2, 10), 60)
    buf = io.BytesIO()
    wb.save(buf)
    return buf.getvalue()
