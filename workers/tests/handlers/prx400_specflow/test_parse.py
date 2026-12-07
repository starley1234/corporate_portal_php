"""Парсер спецификаций prx400: шаблоны, синонимы, многострочность, математика.

Золотой корпус — реалистичная «болезненная» спецификация: многострочные
наименования, «Раздел N», эхо-шапка, пропуск нумерации, расхождение арифметики,
итог не сходится.
"""
import json

import pytest

from prx_workers.handlers.prx400_specflow import html_table, parse

TPL = json.loads("""
{
  "template_id": "spec_generic_v1",
  "template_name": "Спецификация (универсальная)",
  "detection_policy": {
    "mode": "auto",
    "anchor_keywords": ["спецификация", "кол-во"],
    "min_anchors_required": 2
  },
  "table_rules": {
    "header_search_depth_lines": 15,
    "columns": {
      "pos":         {"match": ["№", "поз.", "п/п"], "type": "integer"},
      "item_name":   {"match": ["наименование и техническая характеристика", "наименование"], "type": "text", "multiline": true},
      "code_doc":    {"match": ["тип, марка", "чертеж/гост"], "type": "text"},
      "qty":         {"match": ["кол-во", "кол.", "к-во"], "type": "decimal"},
      "unit":        {"match": ["ед. изм.", "ед."], "type": "text", "default": "шт."},
      "unit_price":  {"match": ["цена за ед., руб.", "цена"], "type": "decimal"},
      "total_price": {"match": ["всего, руб.", "сумма"], "type": "decimal"}
    },
    "skip_line_patterns": ["^лист\\\\s", "^продолжение"],
    "totals_patterns": ["^итого", "^всего по документу"],
    "section_patterns": ["^раздел\\\\s+\\\\d"],
    "math_checks": [
      {"rule": "qty * unit_price == total_price", "tolerance": 0.01},
      {"rule": "sum(total_price) == totals.total_price", "tolerance": 0.01},
      {"rule": "is_continuous_sequence(pos)"}
    ]
  }
}
""")

SPEC_TEXT = """\
ООО «Промсервис»

СПЕЦИФИКАЦИЯ № 41-ПЗ

№      Наименование и техническая характеристика      Тип, марка      Кол-во      Ед. изм.      Цена      Сумма
1      Гайка М12-6Н.5 (S18) ГОСТ 5915-70 цинк          Гайка М12        500         шт.           4,50      2 250,00
       класс прочности 6Н, оцинкованная
2      Болт М16х60 ГОСТ 7798-70                        Болт М16         1 200       шт.           12,30     14 760,00
3      Кран шаровой Ду50                               Кран 11с67п       10,5       шт.           1 850,00  19 425,00

Раздел 3. Запорная арматура

14     Вентиль запорный Ду80                           Вентиль 15кч18п  6           шт.           3 400,00  20 400,00
16     Задвижка Ду100 чугунная                         Задвижка 30ч6бр  4           шт.           7 200,00  28 800,00

Итого  85 635,00
Лист 2 из 5
Продолжение таблицы
"""


def test_numbers_ru():
    assert parse.to_number("1 234,56") == 1234.56
    assert parse.to_number("2 250,00") == 2250.0
    assert parse.to_number("10,5") == 10.5
    assert parse.to_number("1,234.56") == 1234.56
    assert parse.to_number("12.30") == 12.3
    assert parse.to_number("") is None
    assert parse.to_number("шт.") is None


def test_template_detect_by_anchors():
    tpl, hits = parse.detect_template(SPEC_TEXT, [TPL])
    assert tpl is not None and hits == ["спецификация", "кол-во"]
    assert parse.detect_template("совсем другой текст", [TPL])[0] is None


def test_parse_golden_spec():
    result = parse.parse(SPEC_TEXT, TPL)
    rows = result["rows"]

    assert [r["pos"] for r in rows] == [1, 2, 3, 14, 16]
    # синоним «Кол-во» распознан, RU-числа прочитаны
    assert rows[0]["qty"] == 500 and rows[0]["unit"] == "шт."
    assert rows[0]["unit_price"] == 4.5 and rows[0]["total_price"] == 2250.0
    # многострочное наименование склеено smart_concat
    assert "класс прочности 6Н" in rows[0]["raw_name"]
    # «Раздел 3» — категория последующих позиций
    assert rows[3]["section"] == "Раздел 3. Запорная арматура"
    assert rows[2]["section"] is None
    # «Лист 2», «Продолжение» — пропущены, не попали в наименование
    assert all("Лист" not in r["raw_name"] and "Продолжение" not in r["raw_name"] for r in rows)


def test_math_checks_gaps_and_totals():
    result = parse.parse(SPEC_TEXT, TPL)
    math = result["math"]

    # нумерация 3 → 14: пропуск (возможно замятие страницы)
    assert {"after_pos": 3, "next_pos": 14} in math["gaps"]
    assert any(f["type"] == "gap" for f in result["rows"][3]["flags"])

    # арифметика строк сходится (в золотом корпусе всё честно)
    assert math["row_errors"] == []

    # итог по строкам: 2250 + 14760 + 19425 + 20400 + 28800 = 85635 — сходится
    assert math["totals"]["computed"] == 85635.0
    assert math["totals"]["declared"] == 85635.0
    assert math["totals"]["ok"] is True
    assert "пропуски нумерации: 2" in math["summary"]
    assert "итог по строкам сходится" in math["summary"]


def test_math_row_error_detected():
    text = SPEC_TEXT.replace("20 400,00", "24 400,00")  # вентиль: 6*3400 ≠ 24400
    result = parse.parse(text, TPL)
    math = result["math"]

    assert len(math["row_errors"]) == 1
    assert math["row_errors"][0]["pos"] == 14
    assert math["row_errors"][0]["expected"] == 20400.0
    assert any(f["type"] == "math_row" for f in result["rows"][3]["flags"])


def test_fractional_unit_warning():
    text = SPEC_TEXT.replace("10,5       шт.", "10,5       шт.")
    result = parse.parse(text, TPL)
    flags = [f["type"] for f in result["rows"][2]["flags"]]
    assert "unit_fractional" in flags


def test_header_not_found_raises():
    with pytest.raises(ValueError):
        parse.parse("тут нет таблицы вообще", TPL)


def test_row_cap():
    tpl = dict(TPL)
    tpl["_max_rows"] = 3
    result = parse.parse(SPEC_TEXT, tpl)
    assert len(result["rows"]) == 3


# --- Иерархия BOM, страницы, уровни ----------------------------------------

BOM_TEXT = """\
СПЕЦИФИКАЦИЯ № КБ-20

№      Наименование                Тип, марка      Кол-во      Ед. изм.
1      Узел крепления сборный      КБ20.01         2           шт.
1.1    Кронштейн                   КБ20.01.01      1           шт.
1.2    Болт М16х60                 ГОСТ 7798-70    4           шт.
1.4    Гайка М16                   ГОСТ 5915-70    4           шт.
2.     Рама                        КБ20.02         1           шт.
\fЛист 2
№      Наименование                Тип, марка      Кол-во      Ед. изм.
2.1    Швеллер 10П                 ГОСТ 8240       6           м
"""


def test_hierarchical_positions_pages_and_sibling_gaps():
    out = parse.parse(BOM_TEXT, TPL)
    rows = out["rows"]
    assert [r["pos_path"] for r in rows] == ["1", "1.1", "1.2", "1.4", "2", "2.1"]
    assert [r["pos"] for r in rows] == [1, 1, 2, 4, 2, 1]
    assert [r["page"] for r in rows] == [1, 1, 1, 1, 1, 2], "страница строки — по \\f"
    # пропуск только среди «братьев» 1.x (1.3), переход 1.4 → 2 и 2 → 2.1 — не пропуски
    assert out["math"]["gaps"] == [{"after_pos": "1.2", "next_pos": "1.4"}]
    assert {"type": "gap", "after_pos": "1.2"} in rows[3]["flags"]
    assert "level" not in rows[0], "без колонки уровня его выводит сервер из pos_path"


def test_flat_text_without_pages_keeps_old_contract():
    rows = parse.parse(SPEC_TEXT, TPL)["rows"]
    assert all("page" not in r for r in rows)
    assert rows[0]["pos_path"] == "1"


def test_level_column_sap_style_normalized_from_minimum():
    tpl = json.loads(json.dumps(TPL))
    tpl["table_rules"]["columns"]["level"] = {"match": ["уровень"], "type": "text"}
    text = """\
СПЕЦИФИКАЦИЯ

Уровень   №    Наименование          Кол-во    Ед. изм.
.1        1    Редуктор              1         шт.
..2       2    Вал                   1         шт.
..2       3    Подшипник 6205        2         шт.
.1        4    Двигатель             1         шт.
"""
    rows = parse.parse(text, tpl)["rows"]
    assert [r["level"] for r in rows] == [0, 1, 1, 0]
    assert parse._level("3") == 3 and parse._level("...") == 3 and parse._level("abc") is None


# --- Section между листами и Header документа --------------------------------

SECTION_TEXT = """\
СПЕЦИФИКАЦИЯ № АБВГ.301412.001
Корпус прибора в сборе
Масса: 1,45 кг
Утверждено
Разраб. Иванов И.И.
Пров. Петров П.П.

№      Наименование                        Тип, марка      Кол-во   Ед. изм.
Детали
1      Основание корпуса                   АБВГ.301412.002   1      шт.
2      Втулка распорная                    АБВГ.711141.005   4      шт.
\fЛист 2

№      Наименование                        Тип, марка      Кол-во   Ед. изм.
3      Крышка верхняя                      АБВГ.301412.010   1      шт.
Материалы
7      Клей герметизирующий                ГОСТ 18829-2017   15     г
"""


def _section_template():
    tpl = json.loads(json.dumps(TPL))
    tpl["table_rules"]["section_titles"] = True
    return tpl


def test_section_continues_across_pages_without_header_repeat():
    """Заголовок раздела остался на предыдущем листе — строки не теряют раздел."""
    rows = parse.parse(SECTION_TEXT, _section_template())["rows"]
    assert [(r["pos_path"], r["section"], r["section_source"]) for r in rows] == [
        ("1", "Детали", "document"),
        ("2", "Детали", "document"),
        ("3", "Детали", "inherited"),   # лист 2, заголовок остался на листе 1
        ("7", "Материалы", "document"),  # новый раздел — снова document
    ]
    assert all(r["page"] == 1 for r in rows[:2]) and rows[2]["page"] == 2


def test_section_titles_only_when_template_allows():
    """Без section_titles короткая строка-продолжение не становится разделом."""
    rows = parse.parse(SECTION_TEXT, TPL)["rows"]
    assert [r["section"] for r in rows] == [None, None, None, None]
    # «Детали» без номера не стало разделом — и не приклеилось к наименованию
    assert rows[0]["raw_name"] == "Основание корпуса"


def test_continued_section_rules():
    assert parse.continued_section("Детали", "Детали", True) is True, "тот же раздел на новом листе"
    assert parse.continued_section("Детали", "Раздел 3. Детали", True) is True, "канон по ГОСТ 2.106"
    assert parse.continued_section("Детали", "Материалы", True) is False, "другой раздел — новый"
    assert parse.continued_section("Детали", None, True) is True, "заголовок без имени не сбрасывает раздел"
    assert parse.continued_section("Детали", "Детали", False) is False, "не на границе листа — обычный раздел"
    assert parse.continued_section(None, "Детали", True) is False, "первый раздел документа"


def test_section_canon():
    assert parse.section_canon("Раздел 3. Детали") == "Детали"
    assert parse.section_canon("СБОРОЧНЫЕ ЕДИНИЦЫ") == "Сборочные единицы"
    assert parse.section_canon("Стандартные изделия (крепёж)") == "Стандартные изделия"
    assert parse.section_canon("Особый раздел заказчика") == "Особый раздел заказчика"


def test_header_of_document():
    """Header: реквизиты до таблицы — обозначение, наименование, тип, статус, масса, подписанты."""
    out = parse.parse(SECTION_TEXT, _section_template())
    header = out["header"]
    assert header["designation"] == "АБВГ.301412.001"
    assert header["name"] == "Корпус прибора в сборе"
    assert header["document_type"] == "Спецификация"
    assert header["status"] == "Утверждено"
    assert (header["mass"], header["mass_unit"]) == (1.45, "kg")
    assert [(p["role"], p["name"]) for p in header["people"]] == [
        ("Разраб", "Иванов И.И."), ("Пров", "Петров П.П.")]
    assert all(p["signed"] is None for p in header["people"]), "подпись текстом не подтверждается"


def test_header_status_is_not_signer():
    """«Утверждено» — статус документа, а не роль подписанта."""
    header = parse.parse_header("СПЕЦИФИКАЦИЯ № 41-ПЗ\nВентиляция цеха\nУтверждено\nРазраб. Сидоров А.Б.")
    assert header["status"] == "Утверждено"
    assert header["people"] == [{"role": "Разраб", "name": "Сидоров А.Б.", "signed": None}]
    assert header["name"] == "Вентиляция цеха" and header["designation"] == ""


def test_header_mass_units_and_absence():
    assert parse.parse_header("Масса изделия 320 г")["mass_unit"] == "g"
    assert parse.parse_header("Масса изделия 0,32 т")["mass_unit"] == "t"
    assert parse.parse_header("СПЕЦИФИКАЦИЯ № 1")["mass"] is None


def test_metadata_mirrors_header_for_html_path():
    doc = parse.metadata_of("СПЕЦИФИКАЦИЯ № 41-ПЗ\nКорпус\nРазраб. Иванов И.И.")
    assert doc[0]["designation"] == ""
    assert doc[0]["title"] == "Корпус"
    assert doc[0]["people"][0]["name"] == "Иванов И.И."


def test_html_table_section_inherited_between_pages():
    """HTML-OCR: раздел, начатый на листе 1, продолжается на листе 2 (заголовок повторён)."""
    html = """<table>
<tr><th>№</th><th>Наименование</th><th>Кол-во</th><th>Ед. изм.</th></tr>
<tr><td></td><td>Детали</td><td></td><td></td></tr>
<tr><td>1</td><td>Крышка</td><td>1</td><td>шт</td></tr>
\f<table>
<tr><th>№</th><th>Наименование</th><th>Кол-во</th><th>Ед. изм.</th></tr>
<tr><td></td><td>Детали</td><td></td><td></td></tr>
<tr><td>2</td><td>Основание</td><td>1</td><td>шт</td></tr>
"""
    rows = html_table.parse_html(html, TPL)["rows"]
    assert [(r["pos_path"], r["section"], r["section_source"], r["page"]) for r in rows] == [
        ("1", "Детали", "document", 1),
        ("2", "Детали", "inherited", 2),  # заголовок повторился, но раздел тот же
    ]
