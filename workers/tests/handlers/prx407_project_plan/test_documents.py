"""prx407 project-plan.ingest: документ → абзацы с якорями."""
import zipfile

import pytest

from prx_workers.base import PermanentJobError
from prx_workers.handlers.prx407_project_plan import documents as d

LIMITS = {"max_file_bytes": 1 << 20, "max_pages": 10, "max_text_bytes": 1 << 20, "max_paragraphs": 100}


async def progress(*_args):
    pass


def test_paragraphs_glue_wrapped_lines_but_keep_table_rows():
    text = "Разработка блока\nвычислителя и пуль-\nта управления.\nВибрация 24 ч\nШум 12 ч"
    assert d.paragraphs_of(text) == ["Разработка блока вычислителя и пульта управления.", "Вибрация 24 ч", "Шум 12 ч"]


def test_long_paragraph_is_split_without_loss():
    text = "Требование номер один действует. " * 200
    parts = d.split_long(text)
    assert all(len(p) <= d.MAX_CHARS for p in parts)
    assert " ".join(parts).split() == text.split()


def test_table_row_keeps_column_labels():
    rows = d.table_rows([(3, ["Работа", "Трудоёмкость, н.час", "Исполнитель"]), (4, ["ЭП. Разработка КД", "340,5", "КБ-1"]), (5, ["", "", ""])], "Лист1, строка ")
    assert [r["text"] for r in rows] == ["Работа | Трудоёмкость, н.час | Исполнитель", "Работа: ЭП. Разработка КД | Трудоёмкость, н.час: 340,5 | Исполнитель: КБ-1"]
    assert rows[1]["locator"] == "Лист1, строка 4"


@pytest.mark.asyncio
async def test_xlsx_skips_hidden_sheet_and_reads_percent(tmp_path):
    openpyxl = pytest.importorskip("openpyxl")
    book = openpyxl.Workbook()
    sheet = book.active
    sheet.title = "Затраты"
    for row in (["Работа", "Доля"], ["Вибрация", 0.15]):
        sheet.append(row)
    sheet["B2"].number_format = "0%"
    hidden = book.create_sheet("Черновик")
    hidden.append(["Секрет", 1])
    hidden.sheet_state = "hidden"
    path = tmp_path / "a.xlsx"
    book.save(path)
    rows, pages = await d.extract(path, "xlsx", LIMITS, progress)
    assert pages is None
    assert rows[-1]["text"] == "Работа: Вибрация | Доля: 15%"
    assert not any("Секрет" in r["text"] for r in rows)


@pytest.mark.asyncio
@pytest.mark.parametrize("kind,data,code", [("xlsx", b"PK\x03\x04broken", "invalid_document"), ("txt", b"  \n ", "no_text")])
async def test_bad_document_has_stable_code(tmp_path, kind, data, code):
    path = tmp_path / f"a.{kind}"
    path.write_bytes(data)
    with pytest.raises(PermanentJobError, match=f"^{code}$"):
        await d.extract(path, kind, LIMITS, progress)


@pytest.mark.asyncio
async def test_limits_and_zip_bomb(tmp_path, monkeypatch):
    path = tmp_path / "a.txt"
    path.write_text("\n".join(f"Абзац {i}." for i in range(101)), encoding="utf-8")
    with pytest.raises(PermanentJobError, match="^text_too_large$"):
        await d.extract(path, "txt", LIMITS, progress)
    monkeypatch.setattr(d, "MAX_UNPACKED", 10)
    path = tmp_path / "a.xlsx"
    with zipfile.ZipFile(path, "w") as archive:
        archive.writestr("xl/workbook.xml", "x" * 100)
    with pytest.raises(PermanentJobError, match="^text_too_large$"):
        await d.extract(path, "xlsx", LIMITS, progress)
