"""Парсер таблицы спецификации (prx400).

Детерминированный, без LLM: строки текста → заголовок по синонимам колонок
шаблона → позиции (многострочные наименования, «Раздел N» → категория,
«Итого» → контрольная сумма) → математический аудит.

Иерархия BOM: номер позиции «1.2.3» (pos_path; уровень = число точек) или
колонка «Уровень» шаблона (level: «2», «..2», «.2» — SAP-стиль; минимальный
уровень документа = корень). Страница строки — по разделителю \f в тексте
(OCR отдаёт страницы через \f, см. handler.paged_text).

Текст приходит из общего OCR-слоя (текстовый слой PDF или шлюз). Колонки
текстового слоя разделяются пробелом-пропуском (2+), вертикальной чертой
или табуляцией — типовые выходы pdftotext/-layout и OCR-таблиц.
"""
from __future__ import annotations

import hashlib
import re
from decimal import Decimal, InvalidOperation

_WS_SPLIT = re.compile(r"\s{2,}|\t+")
_NUM_RE = re.compile(r"-?\d[\d\s.,]*")
_FLOAT_RE = re.compile(r"-?\d+(?:[.,]\d+)?")
# Номер позиции: «12», «№12», «12.», «1.2.3» (до 8 уровней) — иерархия BOM.
_INT_RE = re.compile(r"^\s*№?\s*(\d{1,4}(?:\.\d{1,4}){0,7})\s*[.)]?\s*$")
_LEVEL_RE = re.compile(r"^\s*(\.*)\s*(\d{1,2})?\s*$")
_NUM_HEADER_RE = re.compile(r"^\s*\d{1,2}(?:\s+\d{1,2})+\s*$")

# Единицы: дробное количество для штучных — предупреждение
COUNT_UNITS = {"шт", "компл", "комплект", "пар"}

# Разделы спецификации по ГОСТ 2.106 (порядок важен: первое совпадение).
# Заголовок раздела в документе бывает и «Раздел 3. Детали», и просто «Детали»;
# каноническое имя нужно, чтобы раздел, начатый на предыдущем листе, узнавался
# по заголовку на новом (эхо-заголовок) и чтобы XML-выгрузка группировала
# позиции стабильно.
SECTION_CANON = (
    ("документац", "Документация"),
    ("комплекс", "Комплексы"),
    ("сборочн", "Сборочные единицы"),
    ("детал", "Детали"),
    ("стандартн", "Стандартные изделия"),
    ("прочие", "Прочие изделия"),
    ("материал", "Материалы"),
    ("комплект", "Комплекты"),
)


def section_canon(name) -> str | None:
    """«Раздел 3. Детали (сборочные)» → «Детали»; неизвестный раздел — как есть."""
    norm = _norm(str(name or ""))
    if not norm:
        return None
    for needle, canon in SECTION_CANON:
        if needle in norm:
            return canon
    return re.sub(r"\s+", " ", str(name)).strip()[:255] or None


def _norm(s: str) -> str:
    """Нормализация для сравнения с синонимами: нижний регистр, ё→е, пунктуация → пробел.

    № — легитимный символ заголовков («№ п/п»), оставляем.
    """
    s = (s or "").lower().replace("ё", "е")
    s = re.sub(r"[^\w\s/№]", " ", s)
    return re.sub(r"\s+", " ", s).strip()


def to_number(raw: str):
    """RU-число: «1 234,56» → 1234.56; мусор → None."""
    if raw is None:
        return None
    s = str(raw).replace("\xa0", "").replace(" ", "").strip()
    if not s:
        return None
    # обе точки-разделители: последняя — десятичная
    if "," in s and "." in s:
        sep = "." if s.rfind(".") > s.rfind(",") else ","
        s = s.replace(",", "").replace(".", "") if False else s.replace(
            "." if sep == "," else ",", "").replace(sep, ".")
    elif "," in s:
        s = s.replace(",", ".")
    try:
        value = Decimal(s)
    except (InvalidOperation, ValueError):
        return None
    return float(value)


def _cells(line: str) -> list[str]:
    """Строка → ячейки: «|»-таблица OCR, иначе разрыв 2+ пробела / таб."""
    if line.count("|") >= 2:
        parts = [c.strip() for c in line.strip().strip("|").split("|")]
        return [c for c in parts if c != ""]
    parts = [c.strip() for c in _WS_SPLIT.split(line.strip())]
    return [c for c in parts if c != ""]


def _spans(line: str) -> list[tuple[int, int]]:
    """Границы ячеек (как у _cells) в колонках строки; пусто — у «|»-таблиц и строк с табами."""
    if "\t" in line or line.count("|") >= 2:
        return []
    return [(m.start(), m.end()) for m in re.finditer(r"\S+(?: \S+)*", line)]


def align_cells(line: str, header_spans: list[tuple[int, int]]) -> list[str]:
    """Ячейки строки данных по колонкам шапки, когда части ячеек нет.

    «3   Насос К 80-50-200            1   шт.» под шапкой с колонкой
    «Обозначение» — без выравнивания «1» попало бы в обозначение, а
    количество пропало. Ячейка относится к колонке, в чью полосу (до середины
    промежутка к соседней колонке) попадает её центр; если порядок колонок
    при этом ломается — раскладка неоднозначна, остаются ячейки по порядку.
    """
    cells = _cells(line)
    spans = _spans(line)
    if not header_spans or len(spans) != len(cells) or len(cells) >= len(header_spans):
        return cells
    bounds = [(header_spans[j][1] + header_spans[j + 1][0]) / 2 for j in range(len(header_spans) - 1)]
    out = [""] * len(header_spans)
    last = -1
    for (start, end), cell in zip(spans, cells):
        center = (start + end) / 2
        col = next((j for j, b in enumerate(bounds) if center < b), len(header_spans) - 1)
        if col <= last:
            return cells
        out[col] = cell
        last = col
    return out


def _matches(cell: str, synonyms: list[str]) -> bool:
    cell_norm = _norm(cell)
    if not cell_norm:
        return False
    for syn in synonyms:
        syn_norm = _norm(syn)
        if not syn_norm:
            continue
        # короткие метки («№») — только точное совпадение, остальные — подстрока
        if cell_norm == syn_norm or (len(syn_norm) >= 2 and syn_norm in cell_norm):
            return True
    return False


def detect_template(text: str, templates: list[dict]) -> tuple[dict | None, list[str]]:
    """Шаблон по семантическим якорям anchor_keywords.

    Побеждает наибольшая доля совпавших якорей шаблона, при равенстве — их
    число: узкий шаблон («форма 7-ПТО», 5 из 5) обходит универсальный с
    широкими якорями («наименование», «кол-во»… 6 из 9), хотя совпадений у
    универсального больше.
    """
    body = _norm(text[:8000])
    best, best_hits, best_score = None, [], (0.0, 0)
    for tpl in templates or []:
        policy = (tpl.get("detection_policy") or {})
        need = int(policy.get("min_anchors_required") or 2)
        anchors = [kw for kw in (policy.get("anchor_keywords") or []) if _norm(kw)]
        hits = [kw for kw in anchors if _norm(kw) in body]
        score = (len(hits) / len(anchors), len(hits)) if anchors else (0.0, 0)
        if len(hits) >= need and score > best_score:
            best, best_hits, best_score = tpl, hits, score
    return best, best_hits


def _find_header(lines: list[str], tpl: dict, candidates: list | None = None) -> tuple[int, dict]:
    """Строка заголовка + отображение {колонка: индекс ячейки}.

    candidates (стенд prx447): сюда пишутся все строки глубины поиска, где
    совпала хотя бы одна колонка, — видно, почему шапка не нашлась.
    """
    rules = tpl.get("table_rules") or {}
    depth = max(1, int(rules.get("header_search_depth_lines") or 15))
    columns = rules.get("columns") or {}
    best_i, best_map, best_hits = -1, {}, 0

    for i in range(min(depth, len(lines))):
        cells = _cells(lines[i])
        if len(cells) < 2:
            continue
        mapping, hits = {}, 0
        for key, meta in columns.items():
            for idx, cell in enumerate(cells):
                if _matches(cell, meta.get("match") or []):
                    mapping[key] = idx
                    hits += 1
                    break
        if candidates is not None and hits:
            candidates.append({"line": i, "hits": hits, "mapping": dict(mapping), "cells": cells[:24]})
        # требуем минимум pos+qty или 3 любые колонки — «шапка», не строка данных
        if hits > best_hits and len(mapping) >= 2:
            best_i, best_map, best_hits = i, mapping, hits

    return best_i, best_map


def _level(cell: str):
    """Колонка уровня BOM: «2» → 2, «..2» → 2, «..» → 2; иначе None."""
    m = _LEVEL_RE.match(cell or "")
    if not m or not (m.group(1) or m.group(2)):
        return None
    return int(m.group(2)) if m.group(2) else len(m.group(1))


def _row_from_cells(cells: list[str], mapping: dict) -> dict:
    row = {}
    for key, idx in mapping.items():
        row[key] = cells[idx] if idx < len(cells) else ""
    return row


def parse(text: str, tpl: dict, trace: dict | None = None) -> dict:
    """Текст документа → {rows, totals, math, stats}. Чистая функция — тестируется напрямую.

    trace (стенд prx447): словарь заполняется объяснением разбора —
    candidates (строки-кандидаты в шапку), header {line, mapping, cells},
    lines [{i, page, kind, row?, cells?}] — что парсер сделал с каждой строкой.
    Результат разбора от trace не зависит.
    """
    if re.search(r"<table\b", text, re.I):
        from .html_table import parse_html
        return parse_html(text, tpl)

    rules = tpl.get("table_rules") or {}
    columns = rules.get("columns") or {}
    skip_pats = [re.compile(p, re.I) for p in (rules.get("skip_line_patterns") or [])]
    totals_pats = [re.compile(p, re.I) for p in (rules.get("totals_patterns") or [])]
    section_pats = [re.compile(p, re.I) for p in (rules.get("section_patterns") or [])]
    # Заголовки разделов ГОСТ 2.106 без «Раздел N» — отдельной строкой документа.
    section_titles = bool(rules.get("section_titles"))
    tolerance = 0.01

    # (страница, строка): \f — граница страницы; splitlines сам режет и по \f.
    paged: list[tuple[int, str]] = []
    for page_no, page_text in enumerate(text.split("\f"), 1):
        paged += [(page_no, line) for line in page_text.splitlines()]
    lines = [line for _, line in paged]
    candidates: list | None = [] if trace is not None else None
    header_i, mapping = _find_header(lines, tpl, candidates)
    marks: list | None = None
    if trace is not None:
        trace["candidates"] = candidates
        trace["search_depth"] = max(1, int(rules.get("header_search_depth_lines") or 15))
        trace["lines_total"] = len(lines)
        if header_i >= 0:
            trace["header"] = {"line": header_i, "page": paged[header_i][0], "mapping": dict(mapping),
                               "cells": _cells(lines[header_i])[:24]}
        marks = trace["lines"] = []

    def mark(i: int, kind: str, **extra) -> None:
        if marks is not None:
            marks.append({"i": i, "page": paged[i][0], "kind": kind, **extra})

    if header_i < 0 or "pos" not in mapping:
        raise ValueError("header_not_found")
    for i in range(header_i):
        mark(i, "before_header")
    mark(header_i, "header")
    multi_page = "\f" in text
    header_spans = _spans(lines[header_i])

    rows: list[dict] = []
    totals: dict = {}
    section: str | None = None
    sections_seen = 0  # сколько заголовков разделов напечатано в документе
    page_of_row = None  # лист последней строки-position
    at_page_start = False  # после шапки/эхо-шапки нового листа ещё нет строк

    for line_i, (page_no, line) in enumerate(paged[header_i + 1:], header_i + 1):
        stripped = line.strip()
        if page_of_row is not None and page_no != page_of_row:
            at_page_start = True
        if not stripped:
            mark(line_i, "empty")
            continue
        if any(p.search(_norm(stripped)) for p in skip_pats):
            mark(line_i, "skip")
            continue
        if any(p.search(_norm(stripped)) for p in section_pats):
            found = re.sub(r"\s+", " ", stripped)[:255]
            # Раздел начался на прошлом листе — продолжение не меняет раздел.
            if continued_section(section, found, at_page_start):
                mark(line_i, "section_inherited")
            else:
                section = found
                sections_seen += 1
                mark(line_i, "section")
            continue
        if any(p.search(_norm(stripped)) for p in totals_pats):
            values = [to_number(m.group(0)) for m in _NUM_RE.finditer(stripped)]
            totals.setdefault("labels", []).append(stripped[:120])
            totals["total_price"] = next((v for v in reversed(values) if v is not None), None)
            mark(line_i, "totals")
            continue
        # эхо-шапка на следующем листе
        hcells = _cells(stripped)
        hits = sum(1 for key, meta in columns.items()
                   if any(_matches(c, meta.get("match") or []) for c in hcells))
        if hits >= len(mapping) - 1 and hits >= 2 and all(
                not _INT_RE.match(c) for c in hcells):
            remap_i, remap = _find_header([stripped], tpl)
            if remap:
                mapping = remap
                header_spans = _spans(line)
            at_page_start = True
            mark(line_i, "echo_header")
            continue
        # шапка «1 2 3» (номера колонок вместо названий)
        if _NUM_HEADER_RE.match(stripped) and len(_cells(stripped)) >= len(mapping) - 1:
            at_page_start = True
            mark(line_i, "num_header")
            continue

        first = align_cells(line, header_spans)
        pos_idx = mapping.get("pos", -1)
        first_cell = str(first[pos_idx]) if 0 <= pos_idx < len(first) else stripped
        pos_match = _INT_RE.match(first_cell)
        starts_row = bool(pos_match) and pos_idx >= 0
        if starts_row and first:
            row_cells = _row_from_cells(first, mapping)
            path = pos_match.group(1)
            row = {
                "pos": int(path.rsplit(".", 1)[-1]),
                "pos_path": path,
                "section": section,
                "raw_name": str(row_cells.get("item_name") or ""),
                "code_doc": str(row_cells.get("code_doc") or ""),
                "qty": to_number(row_cells.get("qty")),
                "unit": str(row_cells.get("unit") or columns.get("unit", {}).get("default", "")),
                "unit_price": to_number(row_cells.get("unit_price")),
                "total_price": to_number(row_cells.get("total_price")),
                "flags": [],
            }
            if "level" in mapping:
                level = _level(str(row_cells.get("level") or ""))
                if level is not None:
                    row["level"] = level
            if multi_page:
                row["page"] = page_no
            page_of_row = page_no
            at_page_start = False
            rows.append(row)
            mark(line_i, "row", row=len(rows) - 1, cells=first[:24])
            continue

        # имя раздела без «Раздел N» («Детали», «Стандартные изделия») —
        # отдельная строка документа, а не продолжение наименования. Включается
        # шаблоном (table_rules.section_titles = true), иначе любая короткая
        # строка-продолжение («- высоковольтный выключатель») стала бы разделом.
        if section_titles and _section_title(stripped):
            if continued_section(section, stripped, at_page_start):
                mark(line_i, "section_inherited")
            else:
                section = section_canon(stripped)
                sections_seen += 1
                mark(line_i, "section")
            continue

        # многострочное наименование: строка без номера — продолжение предыдущей
        if rows:
            rows[-1]["raw_name"] = (rows[-1]["raw_name"] + " " + stripped).strip()[:4000]
            mark(line_i, "continuation", row=len(rows) - 1)
        else:
            mark(line_i, "orphan")

    rows = rows[: max(1, int(tpl.get("_max_rows") or 2000))]
    normalize_levels(rows)
    mark_section_source(rows)
    math = run_math_checks(rows, totals, rules)
    stats = {
        "rows": len(rows),
        "sections": len({r["section"] for r in rows if r["section"]}),
        "header_line": header_i + 1,
    }
    # Header — то, что напечатано до таблицы: номер, наименование изделия,
    # обозначение из основной надписи и подписанты. Подписи по тексту OCR не
    # подтверждаются (signed всегда None), значения — кандидаты на сверку.
    before = "\n".join(lines[:header_i]) if header_i > 0 else ""
    return {"rows": rows, "totals": totals, "math": math, "stats": stats,
            "header": parse_header(before), "metadata": metadata_of(before)}


def _squash(text: str) -> str:
    return re.sub(r"\s+", " ", text or "").strip()


# Обозначение изделия: «АБВГ.301412.001», «КБ20.01.00.00», «41-ПЗ».
_DESIGNATION_RE = re.compile(r"[A-Za-zА-Яа-яЁё]{2,8}(?:[.\-][A-Za-zА-Яа-яЁё0-9]{1,8}){2,}")
_SPEC_NO_RE = re.compile(
    r"(?:спецификац\w*|ведомост\w*)\s*(?:№|N|номер)?\s*[:.]?\s*"
    r"([A-Za-zА-Яа-яЁё0-9][A-Za-zА-Яа-яЁё0-9._\-/]{1,63})", re.I)
_DOC_TYPE_RE = re.compile(
    r"^\s*(спецификац\w*|ведомост\w*\s+документов|ведомост\w*|перечень|сборочный\s+черт\w*)\b", re.I)
_MASS_RE = re.compile(r"(?:масса|massa|mass|вес)\b[^\d\n]{0,24}?(\d+(?:[.,]\d+)?)\s*(кг|kg|г|g|т|t)\b", re.I)
_STATUS_RE = re.compile(
    r"^\s*(утвержд\w*|согласован\w*|разработан\w*|проект|аннулирован\w*|недействителен)\b", re.I)
# Подписанты основной надписи: роль + фамилия с инициалами (или наоборот).
_PERSON_ROLE = re.compile(
    r"(разраб\w*|провер\w*|пров\.?|утв\w*|согласова\w*|н\.?\s*контр\w*|нач\s*отд\w*|"
    r"главн\w*\s+(?:инженер|конструктор)\w*|нормоконтрол\w*|составил\w*|исполнител\w*)", re.I)
# Роль — только отдельным «словом» строки («Пров.», «Разраб.»), не внутри
# «Утверждено» или «Проверка»: иначе статус документа становился подписантом.
_ROLE_TOKEN = re.compile(
    r"^(?:разраб\.?|разработал|пров\.?|проверил|утв\.?|утвердил|"
    r"согласовал|н\.?контр\.?|нормоконтрол\w*|нач\.?отд\w*|"
    r"гл\.?инженер|составил|исполнитель)$", re.I)
# Фамилия: «Иванов И.И.», «Иванов Иван Иванович», «И.И. Иванов».
_NAME_RE = re.compile(
    r"(?:[А-ЯЁ][а-яё]{2,}(?:\s+[А-ЯЁ]\.(?:\s?[А-ЯЁ]\.)?)?|[А-ЯЁ]\.\s?[А-ЯЁ]?\.?\s?[А-ЯЁ][а-яё]{2,})")


def _header_people(text: str) -> list[dict]:
    """Подписанты основной надписи: «роль — фамилия» в одной строке или в соседних.

    Роль — отдельное слово («Разраб.», «Пров.», «Утв.»), не «Утверждено»:
    статус документа не является подписантом. signed всегда None: текстовый
    слой не доказывает ни наличие, ни отсутствие подписи (как в HTML-OCR).
    """
    lines = [_squash(ln) for ln in (text or "").splitlines() if _squash(ln)]
    people: list[dict] = []
    for i, line in enumerate(lines):
        words = line.split()
        for idx, word in enumerate(words):
            role = word.strip(" .,:;")
            if not role or not _ROLE_TOKEN.match(role):
                continue
            name = _NAME_RE.search(" ".join(words[idx + 1:]))
            if not name and i + 1 < len(lines):
                name = _NAME_RE.search(lines[i + 1])
            if not name or _ROLE_TOKEN.match(name.group(0)):
                continue
            person = {"role": role[:80], "name": name.group(0).strip()[:160], "signed": None}
            if person not in people:
                people.append(person)
    return people[:30]


def metadata_of(text: str) -> list[dict]:
    """Основная надпись → те же элементы, что HTML-OCR отдаёт в metadata."""
    header = parse_header(text)
    title = header["name"] or header["designation"]
    if not (title or header["people"]):
        return []

    return [{"file_no": None, "page": None, "title": title[:255], "designation": header["designation"][:64],
             "people": header["people"]}]


def split_cells(line: str) -> list[str]:
    """Ячейки OCR-строки: несколько пробелов или «|» разделяют ячейки таблицы."""
    return [c.strip(" .,:;-") for c in re.split(r"\s{2,}|\s*\|\s*|\t+", line) if c.strip(" .,:;-")]


def _looks_like_name(line: str) -> bool:
    """Строка — наименование изделия, а не служебная (тип документа, статус, масса, штамп)."""
    if not (3 <= len(line) <= 255) or not re.search(r"[А-Яа-яЁё]{3}", line):
        return False
    if _DOC_TYPE_RE.match(line) or _STATUS_RE.match(line) or _MASS_RE.match(line):
        return False
    if any(_ROLE_TOKEN.match(word.strip(" .,:;")) for word in line.split()):
        return False
    # «Иванов И.И.» / «Иванов Иван Иванович» — подписант, а не наименование;
    # одно слово («Корпус») подписью не считается.
    if _NAME_RE.fullmatch(line) and (" " in line or "." in line):
        return False
    if re.match(r"^(?:ООО|АО|ПАО|ЗАО|ИП|ФГУП|ОАО)\b", line):
        return False
    if re.search(r"(?:адрес|тел\.|телефон|факс|инн|огрн|масштаб|лист\s*\d)", line, re.I):
        return False

    return True


def parse_header(text: str) -> dict:
    """Реквизиты до таблицы: designation, name, spec_number, document_type, status, mass.

    Значения — кандидаты из текста OCR, не документ-достоверные: оператор видит
    их на карточке и может исправить (Header XML/JSON содержит их как есть плюс
    поле source).
    """
    lines = [_squash(ln) for ln in (text or "").splitlines() if _squash(ln)]
    area = " ".join(lines)[:6000]
    designation = ""
    spec_number = ""
    name = ""
    m = _SPEC_NO_RE.search(area)
    if m:
        spec_number = m.group(1).rstrip(".,;:-")[:64]
        if _DESIGNATION_RE.fullmatch(spec_number):
            designation = spec_number
    document_type = ""
    for line in lines:
        doc = _DOC_TYPE_RE.match(line)
        if doc:
            document_type = _squash(doc.group(1)).capitalize()[:64]
            break
    if not designation:
        for line in lines:
            if _DOC_TYPE_RE.match(line) or _STATUS_RE.match(line):
                continue
            candidate = _DESIGNATION_RE.search(line)
            if candidate and len(candidate.group(0)) >= 8:
                designation = candidate.group(0)[:64]
                break
    if spec_number:
        # Наименование — строка сразу после «СПЕЦИФИКАЦИЯ № …» (или в той же
        # строке после номера), до первой служебной строки. В OCR-таблице
        # основная надпись часто сжата в одну строку: «… № 41-ПЗ   Корпус   Разраб. Иванов И.И.»
        for i, line in enumerate(lines):
            if spec_number not in line:
                continue
            tail = line.split(spec_number, 1)[1].strip(" .,:;-")
            for cell in split_cells(tail):
                if _looks_like_name(cell):
                    name = cell[:255]
                    break
            if not name:
                for following in lines[i + 1:i + 4]:
                    for cell in split_cells(following):
                        if _looks_like_name(cell):
                            name = cell[:255]
                            break
                    if name:
                        break
            break
    if not name:
        # Без номера: первая «похожая на наименование» строка после шапки-типа.
        for i, line in enumerate(lines):
            if _looks_like_name(line) and (i > 0 or document_type == ""):
                name = line[:255]
                break
    status = ""
    for line in lines:
        st = _STATUS_RE.match(line)
        if st:
            status = _squash(st.group(1)).capitalize()[:64]
            break
    mass = None
    mass_unit = "kg"
    mm = _MASS_RE.search(area)
    if mm:
        try:
            mass = float(mm.group(1).replace(",", "."))
        except ValueError:
            mass = None
        if mm.group(2):
            mass_unit = {"кг": "kg", "kg": "kg", "г": "g", "g": "g", "т": "t", "t": "t"}.get(mm.group(2).lower(), "kg")

    return {
        "designation": designation, "name": name, "spec_number": spec_number,
        "document_type": document_type, "status": status,
        "mass": mass, "mass_unit": mass_unit if mass is not None else None,
        "people": _header_people(text),
    }


# --- Раздел (Section) между листами ------------------------------------------
# Заголовок раздела может стоять один раз на листе, где раздел начинается, а
# продолжение таблицы на следующем листе печатается без него (или с
# «Продолжение таблицы»). Если такая строка — первая после шапки на новом
# листе, раздел НЕ начинается заново: позиция относится к предыдущему разделу
# (иначе «Материалы» первого листа «съедал» бы детали второго). Если на листе
# повторно напечатан тот же заголовок раздела, раздел продолжается штатно.
CONTINUATION_MARKS = re.compile(
    r"^(?:продолжение(?:\s+таблицы)?|прод\.?\s*табл\w*|лист\s*\d+|таблица\s+\d+)\b", re.I)


_SECTION_TITLES = {name for _, name in SECTION_CANON}


def _section_title(text: str) -> bool:
    """Строка — канонический заголовок раздела ГОСТ 2.106 («Детали», «Материалы»)?"""
    stripped = text.strip(" .:;-")
    if not (2 <= len(stripped) <= 64) or not re.fullmatch(r"[А-ЯЁа-яё][А-ЯЁа-яё\s\-()]{1,62}", stripped):
        return False
    return section_canon(stripped) in _SECTION_TITLES


def continued_section(previous: str | None, found: str | None, at_page_top: bool) -> bool:
    """Строка-раздел — хвост раздела с прошлого листа, а не новый раздел?"""
    if not previous or not at_page_top:
        return False
    if not found:
        # заголовок без распознаваемого имени — не повод менять раздел
        return True
    return section_canon(previous) == section_canon(found)


def mark_section_source(rows: list[dict]) -> None:
    """section_source: 'document' — раздел напечатан рядом со строкой, 'inherited' — с прошлого листа."""
    previous_page = None
    for row in rows:
        page = row.get("page")
        if page is not None and previous_page is not None and page != previous_page:
            row["section_source"] = "inherited"
        else:
            row["section_source"] = "document"
        previous_page = page if page is not None else previous_page


def normalize_levels(rows: list[dict]) -> None:
    """Явные уровни BOM от минимального в документе (0 = корень), предел 7."""
    levels = [r["level"] for r in rows if isinstance(r.get("level"), int)]
    if not levels:
        return
    base = min(levels)
    for r in rows:
        if isinstance(r.get("level"), int):
            r["level"] = min(7, r["level"] - base)


def _parent_path(path: str) -> str:
    return path.rsplit(".", 1)[0] if "." in path else ""


def run_math_checks(rows: list[dict], totals: dict, rules: dict) -> dict:
    """Формульный контроль, непрерывность нумерации, единицы измерения."""
    checks = rules.get("math_checks") or []
    want_row = any("qty * unit_price" in str(c.get("rule", "")) for c in checks)
    want_totals = any("sum(total_price)" in str(c.get("rule", "")) for c in checks)
    want_seq = any("is_continuous_sequence" in str(c.get("rule", "")) for c in checks)

    row_errors = []
    for r in rows:
        if want_row and r["qty"] is not None and r["unit_price"] is not None and r["total_price"] is not None:
            expected = round(r["qty"] * r["unit_price"], 2)
            if abs(expected - r["total_price"]) > 0.01:
                r["flags"].append({"type": "math_row", "expected": expected})
                row_errors.append({
                    "pos": r["pos"], "expected": expected, "actual": r["total_price"]})
        # непрерывность нумерации — одним проходом ниже

    # Непрерывность — среди «братьев» (тот же родитель «1.2» для «1.2.N»);
    # плоская нумерация — частный случай (родитель — корень).
    gaps: list[dict] = []
    prev: dict[str, tuple[int, str]] = {}
    for r in rows:
        if r["pos"] is None:
            continue
        path = str(r.get("pos_path") or r["pos"])
        parent = _parent_path(path)
        last = prev.get(parent)
        if last is not None and r["pos"] > last[0] + 1:
            after = last[0] if parent == "" else last[1]
            gaps.append({"after_pos": after, "next_pos": r["pos"] if parent == "" else path})
            r["flags"].append({"type": "gap", "after_pos": after})
        prev[parent] = (r["pos"], path)

    # единицы: дробное количество штучных изделий
    for r in rows:
        unit = (r["unit"] or "").strip().lower().rstrip(".,")
        if r["qty"] is not None and unit in COUNT_UNITS and float(r["qty"]) != int(r["qty"]):
            r["flags"].append({"type": "unit_fractional", "unit": r["unit"]})

    computed = None
    if rows and all(r["total_price"] is not None for r in rows):
        computed = round(sum(float(r["total_price"]) for r in rows), 2)
    declared = totals.get("total_price") if isinstance(totals, dict) else None
    totals_ok = None
    if want_totals and computed is not None and declared is not None:
        totals_ok = abs(computed - float(declared)) <= 0.01
        if not totals_ok:
            totals["flags"] = (totals.get("flags") or []) + [{"type": "totals_mismatch"}]

    summary_parts = []
    if row_errors:
        summary_parts.append(f"арифметика строк: {len(row_errors)} расхожд.")
    if gaps:
        summary_parts.append(f"пропуски нумерации: {len(gaps)}")
    if totals_ok is False:
        summary_parts.append("итог не сходится")
    if computed is not None and totals_ok is not False:
        summary_parts.append("итог по строкам сходится")
    if not summary_parts:
        summary_parts.append("математика сходится")

    return {
        "row_errors": row_errors,
        "gaps": gaps,
        "totals": {"declared": declared, "computed": computed, "ok": totals_ok},
        "summary": "; ".join(summary_parts),
    }


def text_sha256(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()
