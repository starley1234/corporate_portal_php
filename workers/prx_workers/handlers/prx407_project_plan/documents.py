"""Документ → абзацы с якорями: страница, место в таблице, текст.

Абзац — единица цитирования: цитату модели PHP ищет внутри одного абзаца. Строка
таблицы — тоже абзац, с подписями столбцов («Трудоёмкость, чел.-ч: 120»), чтобы число
не теряло единицу. Содержимое документа в журнал не пишется.
"""
from __future__ import annotations

import re
import zipfile
from datetime import datetime, timedelta
from pathlib import Path
from xml.etree import ElementTree as ET

from ...base import PermanentJobError
from ...ocr import extract_pdf
from ...ocr.probe import probe_pdf

MAX_CHARS = 1500
MAX_UNPACKED = 256 * 1024 * 1024
S = "{http://schemas.openxmlformats.org/spreadsheetml/2006/main}"
R = "{http://schemas.openxmlformats.org/officeDocument/2006/relationships}"
NUMBER = re.compile(r"[-+]?\d[\d\s\u00a0\u202f]*(?:[.,]\d+)?\s*%?")


def tidy(text: str) -> str:
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\u00ad\u200b\ufeff]", "", text)
    return re.sub(r"[ \t\u00a0\u202f]+", " ", text).strip()


def split_long(text: str) -> list[str]:
    """Длинный абзац режется по предложениям, а не посреди числа."""
    out = []
    while len(text) > MAX_CHARS:
        cut = max((m.end() for m in re.finditer(r"[.;!?]\s", text[:MAX_CHARS])), default=0)
        if cut < MAX_CHARS // 3:
            cut = text.rfind(" ", 0, MAX_CHARS) + 1 or MAX_CHARS
        out.append(text[:cut].strip())
        text = text[cut:].strip()
    return [*out, text] if text else out


def paragraphs_of(text: str) -> list[str]:
    """Строки → абзацы: перенос внутри предложения склеивается, строки таблиц остаются отдельными."""
    out: list[str] = []
    glue = False
    for raw in text.replace("\r\n", "\n").replace("\r", "\n").split("\n"):
        line = tidy(raw)
        if not line:
            glue = False
            continue
        if glue and out[-1].endswith("-") and line[0].islower():
            out[-1] = out[-1][:-1] + line
        elif glue and line[0].islower() and out[-1][-1] not in ".;:!?":
            out[-1] += " " + line
        else:
            out.append(line)
        glue = True
    return [part for item in out for part in split_long(item)]


def table_rows(rows: list[list[str]], name: str) -> list[dict]:
    """Строки таблицы с подписями столбцов. Шапка — первая строка без чисел с двумя и более ячейками."""
    out: list[dict] = []
    head: list[str] = []
    for number, row in rows:
        cells = [tidy(c.replace("\n", " ")) for c in row]
        filled = [c for c in cells if c]
        if not filled:
            continue
        # Новая шапка возможна только до первых чисел: «Итого | —» шапкой не станет.
        if len(filled) >= 2 and not any(NUMBER.fullmatch(c) for c in filled) and not head:
            head = cells
            text = " | ".join(filled)
        else:
            text = " | ".join(f"{head[i]}: {c}" if i < len(head) and head[i] and head[i] != c else c for i, c in enumerate(cells) if c)
        for part in split_long(text):
            out.append({"text": part, "page": None, "locator": f"{name}{number}"[:100]})
    return out


async def read_pdf(path: Path, limits: dict, progress) -> tuple[list[dict], int]:
    probe = await probe_pdf(path, local=True, limits=limits)
    pages = probe["text_layers"]
    if not all(pages):
        result = await extract_pdf(path, limits=limits, progress=progress, module="PRX407")
        # Удалённый OCR отдаёт общий текст: номера страниц неизвестны, и выдумывать их нельзя.
        if not result.get("page_texts"):
            return [{"text": t, "page": None} for t in paragraphs_of(result["text"])], int(result["pages_total"])
        pages = result["page_texts"]
    return [{"text": t, "page": n} for n, page in enumerate(pages, 1) for t in paragraphs_of(page)], len(pages)


def open_office(path: Path) -> zipfile.ZipFile:
    archive = zipfile.ZipFile(path)
    if sum(i.file_size for i in archive.infolist()) > MAX_UNPACKED:
        raise PermanentJobError("text_too_large")
    return archive


def read_docx(path: Path) -> list[dict]:
    from docx import Document
    from docx.table import Table

    with open_office(path):
        pass
    out: list[dict] = []
    tables = 0
    for block in Document(str(path)).iter_inner_content():
        if isinstance(block, Table):
            tables += 1
            rows = []
            for number, row in enumerate(block.rows, 1):
                cells, seen = [], None
                for cell in row.cells:  # объединённая ячейка повторяется — берём один раз
                    cells.append("" if cell._tc is seen else cell.text)
                    seen = cell._tc
                rows.append((number, cells))
            out += table_rows(rows, f"таблица {tables}, строка ")
        else:
            out += [{"text": t, "page": None} for t in paragraphs_of(block.text)]
    return out


def _styles(archive: zipfile.ZipFile) -> list[str]:
    """Вид числа по индексу стиля: date, percent или пусто."""
    if "xl/styles.xml" not in archive.namelist():
        return []
    root = ET.fromstring(archive.read("xl/styles.xml"))
    custom = {int(f.get("numFmtId")): f.get("formatCode", "") for f in root.iter(f"{S}numFmt")}

    def kind(ident: int) -> str:
        if ident in (9, 10):
            return "percent"
        if 14 <= ident <= 17 or ident == 22:
            return "date"
        code = re.sub(r'"[^"]*"|\\.|\[[^\]]*\]', "", custom.get(ident, "")).lower()
        return "percent" if "%" in code else "date" if re.search(r"[yг]|d.*m|m.*d", code) else ""

    return [kind(int(xf.get("numFmtId", 0))) for xf in root.find(f"{S}cellXfs") or []]


def _number(raw: str, kind: str) -> str:
    try:
        value = float(raw)
    except ValueError:
        return raw
    if kind == "date" and 1 <= value < 2958466:
        return (datetime(1899, 12, 30) + timedelta(days=int(value))).strftime("%d.%m.%Y")
    text = f"{round(value * (100 if kind == 'percent' else 1), 6):.6f}".rstrip("0").rstrip(".")
    return text + ("%" if kind == "percent" else "")


def read_xlsx(path: Path, max_paragraphs: int) -> list[dict]:
    out: list[dict] = []
    with open_office(path) as archive:
        names = archive.namelist()
        strings = []
        if "xl/sharedStrings.xml" in names:
            strings = ["".join(t.text or "" for t in item.iter(f"{S}t")) for item in ET.fromstring(archive.read("xl/sharedStrings.xml")).findall(f"{S}si")]
        styles = _styles(archive)
        rels = {r.get("Id"): r.get("Target", "") for r in ET.fromstring(archive.read("xl/_rels/workbook.xml.rels"))}
        for sheet in ET.fromstring(archive.read("xl/workbook.xml")).iter(f"{S}sheet"):
            target = rels.get(sheet.get(f"{R}id"), "").lstrip("/")
            target = target if target.startswith("xl/") else "xl/" + target
            if sheet.get("state", "visible") != "visible" or target not in names:
                continue
            rows = []
            for row in ET.fromstring(archive.read(target)).iter(f"{S}row"):
                cells: dict[int, str] = {}
                for node in row.iter(f"{S}c"):
                    letters = re.match(r"[A-Z]+", node.get("r", ""))
                    index = 0
                    for ch in letters[0] if letters else "":
                        index = index * 26 + ord(ch) - 64
                    raw = node.findtext(f"{S}v")
                    if node.get("t") == "inlineStr":
                        value = "".join(t.text or "" for t in node.iter(f"{S}t"))
                    elif raw is None or node.get("t") in ("e", "b"):
                        continue
                    elif node.get("t") == "s":
                        value = strings[int(raw)]
                    elif node.get("t") == "str":
                        value = raw
                    else:
                        style = int(node.get("s", 0))
                        value = _number(raw, styles[style] if style < len(styles) else "")
                    if index and value.strip():
                        cells[index] = value
                if cells:
                    rows.append((int(row.get("r") or len(rows) + 1), [cells.get(i, "") for i in range(1, min(max(cells), 200) + 1)]))
                if len(rows) > max_paragraphs:
                    raise PermanentJobError("text_too_large")
            out += table_rows(rows, f"{sheet.get('name', '')[:60]}, строка ")
    return out


def read_txt(path: Path) -> list[dict]:
    raw = path.read_bytes()
    if b"\0" in raw:
        raise PermanentJobError("invalid_document")
    try:
        text = raw.decode("utf-8-sig")
    except UnicodeDecodeError:
        text = raw.decode("cp1251", errors="replace")
    return [{"text": t, "page": None} for t in paragraphs_of(text)]


async def extract(path: Path, kind: str, limits: dict, progress) -> tuple[list[dict], int | None]:
    pages = None
    try:
        if kind == "pdf":
            rows, pages = await read_pdf(path, limits, progress)
        elif kind == "docx":
            rows = read_docx(path)
        elif kind == "xlsx":
            rows = read_xlsx(path, limits["max_paragraphs"])
        else:
            rows = read_txt(path)
    except (zipfile.BadZipFile, ET.ParseError, KeyError, IndexError, ValueError):
        raise PermanentJobError("invalid_document") from None
    if not rows:
        raise PermanentJobError("no_text")
    if len(rows) > limits["max_paragraphs"] or sum(len(r["text"].encode()) for r in rows) > limits["max_text_bytes"]:
        raise PermanentJobError("text_too_large")
    return rows, pages
