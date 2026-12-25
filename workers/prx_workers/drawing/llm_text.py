"""Текстовое представление результата для LLM: короткое, детерминированное, без потерь фактов.

JSON остаётся источником истины; этот текст нужен, чтобы языковая модель могла
ответить по листу (цепи, состав, спорные места), не разбирая весь JSON.
"""

from __future__ import annotations

from collections import defaultdict


def to_llm_text(doc: dict, max_chars: int = 12000) -> str:
    ents = {e["id"]: e for e in doc["entities"]}
    lines: list[str] = []
    src = doc["source"]
    sheet = doc["sheets"][0] if doc["sheets"] else None
    kind_ru = "электрическая схема" if doc["kind"] == "electrical" else "сборочный чертёж"
    head = f"Документ: {kind_ru}. Источник: {src['format']}"
    if src.get("dxf_version"):
        head += f" (DXF {src['dxf_version']})"
    if src.get("dpi"):
        head += f", {src['dpi']} DPI"
    lines.append(head + ".")
    if sheet:
        lines.append(f"Лист {sheet['sheet_no']}: формат {sheet['format_name']}, "
                     f"{sheet['width_mm']}×{sheet['height_mm']} мм.")
    st = doc["stats"]
    lines.append(f"Сущностей: {st['entities_auto'] + st['entities_review']} "
                 f"(подтверждены кодом: {st['entities_auto']}, требуют проверки: {st['entities_review']}, "
                 f"отброшено: {st['dropped']}).")

    if doc["kind"] == "electrical":
        _electrical(doc, ents, lines)
    else:
        _assembly(doc, ents, lines)

    review = [e for e in doc["entities"] if e["status"] == "review"]
    if review:
        lines.append("")
        lines.append("Требуют проверки оператора:")
        for e in review[:50]:
            name = e.get("label") or e.get("text") or e["type"]
            lines.append(f"- {e['id']} {e['type']} «{name}» (уверенность {e['model_confidence']})")
    if doc["warnings"]:
        lines.append("")
        lines.append("Предупреждения: " + ", ".join(doc["warnings"]) + ".")

    text = "\n".join(lines).rstrip() + "\n"
    if len(text) > max_chars:
        text = text[: max_chars - 40].rstrip() + "\n… (текст обрезан, полные данные в JSON)\n"
    return text


def _electrical(doc: dict, ents: dict, lines: list[str]) -> None:
    comp_of_pin: dict[str, str] = {}
    for r in doc["relations"]:
        if r["kind"] == "contains" and ents.get(r["from"], {}).get("type") == "component":
            comp_of_pin[r["to"]] = _comp_name(ents[r["from"]])

    comps = [e for e in doc["entities"] if e["type"] == "component"]
    lines.append("")
    lines.append(f"Компоненты ({len(comps)}):")
    for e in comps:
        attrs = {k: v for k, v in e["attributes"].items() if k != "symbol"}
        extra = ", ".join(f"{k}={v}" for k, v in list(attrs.items())[:6])
        lines.append(f"- {_comp_name(e)}" + (f" [{extra}]" if extra else ""))

    nets: dict[str, list[str]] = defaultdict(list)
    for r in doc["relations"]:
        if r["kind"] == "net" and r.get("net_id"):
            for pid in (r["from"], r["to"]):
                ref = comp_of_pin.get(pid, "?") + "." + str(ents.get(pid, {}).get("label", "?"))
                if ref not in nets[r["net_id"]]:
                    nets[r["net_id"]].append(ref)
    lines.append("")
    lines.append(f"Цепи ({len(nets)}):")
    for name, pins in sorted(nets.items()):
        lines.append(f"- {name}: " + ", ".join(pins))
    if not nets:
        lines.append("- не построены (нет электрической связности в результате)")


def _assembly(doc: dict, ents: dict, lines: list[str]) -> None:
    rows = {e["label"]: e for e in doc["entities"] if e["type"] == "spec_row" and e.get("label")}
    callouts = [e for e in doc["entities"] if e["type"] == "callout"]
    leader_of = {r["from"]: r["to"] for r in doc["relations"] if r["kind"] == "leader"}
    lines.append("")
    lines.append(f"Позиции ({len(callouts)}):")
    for c in callouts:
        target = ents.get(leader_of.get(c["id"], ""), {})
        where = target.get("text") or target.get("label") or "деталь не идентифицирована"
        row = rows.get(c["label"])
        spec = f"; спецификация: {row['text']}" if row and row.get("text") else ""
        lines.append(f"- поз. {c['label']} → {where}{spec}")
    orphan = [label for label in rows if label not in {c["label"] for c in callouts}]
    if orphan:
        lines.append("")
        lines.append("Строки спецификации без выноски на чертеже: " + ", ".join(sorted(orphan)) + ".")


def _comp_name(e: dict) -> str:
    return e.get("label") or e.get("text") or e.get("attributes", {}).get("symbol", "компонент")
