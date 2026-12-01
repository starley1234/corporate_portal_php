"""Применение шаблона к распознанному тексту — тот же парсер prx400 + объяснение.

Стенд не держит своего парсера: он вызывает parse.parse из prx400 с trace и
показывает, что парсер сделал с каждой строкой (до шапки, шапка, позиция,
продолжение наименования, раздел, итог, пропуск…), какие строки были
кандидатами в шапку и почему шаблон выбран (якоря).
"""
from __future__ import annotations

import re

from ..prx400_specflow import parse


def detection(text: str, templates: list[dict]) -> list[dict]:
    """Якоря каждого шаблона: сколько совпало, нужно ли для выбора, доля."""
    body = parse._norm(text[:8000])  # noqa: SLF001 — тот же нормализатор, что у детекции prx400
    out = []
    for tpl in templates:
        policy = tpl.get("detection_policy") or {}
        anchors = [kw for kw in (policy.get("anchor_keywords") or []) if parse._norm(kw)]  # noqa: SLF001
        hits = [kw for kw in anchors if parse._norm(kw) in body]  # noqa: SLF001
        out.append({
            "template_id": tpl.get("template_id", ""), "name": tpl.get("template_name", ""),
            "hits": hits, "anchors": len(anchors), "need": int(policy.get("min_anchors_required") or 2),
            "score": round(len(hits) / len(anchors), 3) if anchors else 0.0,
        })
    return out


def apply(pages: list[dict], templates: list[dict], forced: dict | None, max_rows: int) -> dict:
    """Страницы OCR → результат шаблона с трассировкой.

    Ошибка разбора (шапка не найдена, шаблон не определён) — не сбой задачи, а
    результат стенда: error + всё, что успели объяснить.
    """
    ordered = sorted(pages, key=lambda p: int(p.get("page") or 0))
    page_of = [int(p.get("page") or 0) for p in ordered]
    text = "\f".join(str(p.get("text") or "") for p in ordered)
    det = detection(text, templates)
    if forced is not None:
        tpl, how = forced, "forced"
    else:
        tpl, _ = parse.detect_template(text, templates)
        how = "auto"
    for d in det:
        d["chosen"] = tpl is not None and d["template_id"] == tpl.get("template_id")

    lines: list[tuple[int, str]] = []
    for chunk_no, chunk in enumerate(text.split("\f")):
        lines += [(page_of[chunk_no] if chunk_no < len(page_of) else 0, ln) for ln in chunk.splitlines()]
    result: dict = {
        "template": {"id": (tpl or {}).get("template_id", ""), "name": (tpl or {}).get("template_name", ""), "how": how},
        "detection": det, "rows": [], "math": None, "error": None,
        "header": None, "candidates": [], "trace": [], "lines_total": len(lines),
    }
    if tpl is None:
        result["error"] = "template_not_detected"
        result["trace"] = [{"i": i, "page": pg, "kind": "unparsed", "text": ln} for i, (pg, ln) in enumerate(lines)]
        return result

    trace: dict = {}
    tpl = {**tpl, "_max_rows": max_rows}
    try:
        parsed = parse.parse(text, tpl, trace)
    except ValueError as e:
        parsed = None
        result["error"] = str(e) or "header_not_found"
    result["candidates"] = [{**c, "page": lines[c["line"]][0] if c["line"] < len(lines) else 0}
                            for c in trace.get("candidates") or []]
    result["search_depth"] = trace.get("search_depth")
    result["header"] = trace.get("header")
    if result["header"]:
        result["header"]["page"] = lines[result["header"]["line"]][0]

    marks = {m["i"]: m for m in trace.get("lines") or []}
    row_lines: dict[int, list[int]] = {}
    out_trace = []
    for i, (pg, ln) in enumerate(lines):
        m = marks.get(i)
        item = {"i": i, "page": pg, "kind": m["kind"] if m else ("unparsed" if parsed is None else "empty"), "text": ln}
        if m and "row" in m:
            item["row"] = m["row"]
            row_lines.setdefault(m["row"], []).append(i)
        if m and "cells" in m:
            item["cells"] = [str(c) for c in m["cells"]]
        out_trace.append(item)
    result["trace"] = out_trace
    if parsed is not None:
        rows = []
        for n, row in enumerate(parsed["rows"]):
            refs = row_lines.get(n, [])
            row = {**row, "lines": refs}
            row["page"] = lines[refs[0]][0] if refs else row.get("page")
            rows.append(row)
        result["rows"] = rows
        result["math"] = parsed["math"]
        result["totals"] = {k: v for k, v in parsed["totals"].items() if k in ("total_price", "labels")}
        result["stats"] = parsed["stats"]
    return result


ROW_FIELDS = ("pos_path", "code_doc", "raw_name", "qty", "unit", "unit_price", "total_price")


def _row_text(row: dict) -> str:
    cells = ["" if row.get(k) is None else str(row.get(k)) for k in ROW_FIELDS]
    return " | ".join(c for c in cells if c)


def apply_rows(llm_result: dict, templates: list[dict], forced: dict | None, max_rows: int) -> dict:
    """Строки LLM → правила шаблона (пропуски, разделы, итоги, уровни, математика).

    Шапку и графы LLM уже «нашла» сама, поэтому от шаблона остаются его правила:
    стенд показывает, что они делают с ответом модели (что выкинуто как штамп,
    что признано разделом/итогом, сходится ли математика). Трассировка — одна
    строка на строку ответа, в том же формате, что для OCR.
    """
    src_rows = [r for r in (llm_result.get("rows") or []) if isinstance(r, dict)]
    text = "\n".join([str(r.get("section") or "") for r in src_rows] + [_row_text(r) for r in src_rows])
    det = detection(text, templates)
    how = "forced"
    tpl = forced
    if tpl is None:
        tpl, _ = parse.detect_template(text, templates)
        how = "auto"
        if tpl is None:
            # Ответ модели — без шапки, якорям не за что зацепиться: берём универсальный шаблон.
            tpl = next((t for t in templates if "generic" in str(t.get("template_id", ""))), None)
            how = "fallback"
    for d in det:
        d["chosen"] = tpl is not None and d["template_id"] == tpl.get("template_id")
    result: dict = {
        "template": {"id": (tpl or {}).get("template_id", ""), "name": (tpl or {}).get("template_name", ""), "how": how},
        "detection": det, "rows": [], "math": None, "error": None, "header": None, "candidates": [],
        "trace": [], "lines_total": len(src_rows), "source_kind": "llm",
    }
    if tpl is None:
        result["error"] = "template_not_detected"
        result["trace"] = [{"i": i, "page": int(r.get("page") or 0), "kind": "unparsed", "text": _row_text(r)}
                           for i, r in enumerate(src_rows)]
        return result

    rules = tpl.get("table_rules") or {}
    unit_default = str(((rules.get("columns") or {}).get("unit") or {}).get("default") or "")
    pats = {k: [re.compile(p, re.I) for p in (rules.get(k) or [])]
            for k in ("skip_line_patterns", "section_patterns", "totals_patterns")}

    def hit(key: str, *values: str) -> bool:
        return any(p.search(parse._norm(v)) for p in pats[key] for v in values if v)  # noqa: SLF001

    rows: list[dict] = []
    totals: dict = {}
    section = None
    trace = []
    for i, src in enumerate(src_rows):
        line = _row_text(src)
        name = str(src.get("raw_name") or "")
        item = {"i": i, "page": int(src.get("page") or 0), "text": line,
                "cells": ["" if src.get(k) is None else str(src.get(k)) for k in ROW_FIELDS]}
        if hit("skip_line_patterns", name, line):
            item["kind"] = "skip"
        elif not src.get("pos_path") and hit("section_patterns", name):
            section = name[:255]
            item["kind"] = "section"
        elif not src.get("pos_path") and hit("totals_patterns", name, line):
            totals.setdefault("labels", []).append(line[:120])
            totals["total_price"] = src.get("total_price")
            item["kind"] = "totals"
        elif not src.get("pos_path") and not src.get("pos"):
            item["kind"] = "orphan"  # модель вернула строку без позиции — шаблон её бы не принял
        else:
            row = {"pos": None, "pos_path": None, "section": "", "raw_name": "", "code_doc": "", "qty": None,
                   "unit": "", "unit_price": None, "total_price": None,
                   **src, "lines": [i], "flags": list(src.get("flags") or [])}
            if not row.get("section") and section:
                row["section"] = section
            if not row.get("unit") and unit_default:
                row["unit"] = unit_default
            rows.append(row)
            item["kind"] = "row"
            item["row"] = len(rows) - 1
        trace.append(item)
    rows = rows[: max(1, max_rows)]
    parse.normalize_levels(rows)
    result["rows"] = rows
    result["trace"] = trace
    result["math"] = parse.run_math_checks(rows, totals, rules)
    result["totals"] = totals
    result["stats"] = {"rows": len(rows), "sections": len({r.get("section") for r in rows if r.get("section")})}
    return result
