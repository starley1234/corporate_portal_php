"""Синтетические DXF с ИЗВЕСТНЫМ ответом (правильный ответ задан до запуска кода).

Используется тестами разбора: схемы (цепи, T-узел, пересечение, узел из трёх
проводов, висячий конец, допуск совпадения) и сборочные чертежи (выноски,
лидеры, спецификация). Не импортирует прод-код.
"""

from __future__ import annotations

from pathlib import Path

import ezdxf


def new_doc(units: int = 4):
    doc = ezdxf.new("R2018")
    doc.header["$INSUNITS"] = units
    return doc


def block_rect(doc, name: str, w: float, h: float) -> None:
    """Блок-символ: прямоугольник w×h с началом в (0,0). Внутренность блока — не провод."""
    blk = doc.blocks.new(name=name)
    blk.add_line((0, 0), (w, 0))
    blk.add_line((w, 0), (w, h))
    blk.add_line((w, h), (0, h))
    blk.add_line((0, h), (0, 0))


def save(doc, directory: Path, name: str = "sheet.dxf") -> str:
    path = directory / name
    doc.saveas(path)
    return str(path)


def wire(msp, pts) -> None:
    for a, b in zip(pts, pts[1:]):
        msp.add_line(a, b)


def text(msp, value: str, at, height: float = 2.5) -> None:
    msp.add_text(value, dxfattribs={"height": height, "insert": at})


def series_rc(tmp: Path) -> tuple[str, dict]:
    """R2 — R1 — C1 последовательно; цепи: {R2,R1}, {R1,C1}, {C1,R2}.

    Метки: VCC на цепи R2–R1, GND на цепи C1–R2. Обозначения R1, R2, C1.
    """
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    block_rect(doc, "CAP", 4, 10)
    msp = doc.modelspace()
    msp.add_blockref("RES", (20, 50))   # R2: pins (20,52) и (30,52)
    msp.add_blockref("RES", (50, 50))   # R1: pins (50,52) и (60,52)
    msp.add_blockref("CAP", (80, 50))   # C1: pins (80,55) и (82,50)
    wire(msp, [(30, 52), (50, 52)])                       # R2–R1
    wire(msp, [(60, 52), (75, 52), (75, 55), (80, 55)])   # R1–C1
    wire(msp, [(82, 50), (82, 40), (20, 40), (20, 52)])   # C1–R2 (через низ)
    text(msp, "R1", (55, 56))
    text(msp, "R2", (25, 56))
    text(msp, "C1", (86, 55))
    text(msp, "VCC", (38, 53))
    text(msp, "GND", (50, 41))
    path = save(doc, tmp, "series_rc.dxf")
    expected = {
        "components": {"R1", "R2", "C1"},
        "net_sets": {frozenset({"R2", "R1"}), frozenset({"R1", "C1"}), frozenset({"C1", "R2"})},
        "named": {"VCC", "GND"},
    }
    return path, expected


def t_junction(tmp: Path) -> str:
    """Провод R2 заканчивается на середине другого провода: это соединение (T-узел)."""
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    msp = doc.modelspace()
    msp.add_blockref("RES", (50, 50))   # R1: pin (60,52)
    msp.add_blockref("RES", (70, 30))   # R2: верхний край y=34, pin (75,34)
    wire(msp, [(60, 52), (90, 52)])     # длинный провод от R1
    wire(msp, [(75, 34), (75, 52)])     # конец ложится на середину предыдущего
    text(msp, "R1", (50, 57))
    text(msp, "R2", (70, 37))
    return save(doc, tmp, "t_junction.dxf")


def crossing(tmp: Path) -> str:
    """Два провода пересекаются без общего конца: соединения нет (правило ЕСКД)."""
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    msp = doc.modelspace()
    msp.add_blockref("RES", (0, 50))    # S1: pin (10,52)
    msp.add_blockref("RES", (80, 50))   # S2: pin (80,52)
    msp.add_blockref("RES", (25, 36))   # S3: pin (30,40)
    msp.add_blockref("RES", (25, 64))   # S4: pin (30,64)
    wire(msp, [(10, 52), (80, 52)])     # горизонтальный
    wire(msp, [(30, 40), (30, 64)])     # вертикальный, пересекает горизонтальный в (30,52)
    text(msp, "S1", (0, 57))
    text(msp, "S2", (80, 57))
    text(msp, "S3", (25, 33))
    text(msp, "S4", (25, 71))
    return save(doc, tmp, "crossing.dxf")


def three_way_junction(tmp: Path) -> str:
    """Три провода сходятся в одной точке (60,52): явный узел-«точка» и одна цепь из трёх выводов."""
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    msp = doc.modelspace()
    msp.add_blockref("RES", (40, 50))   # S: pin (50,52)
    msp.add_blockref("RES", (70, 50))   # T: pin (70,52)
    msp.add_blockref("RES", (55, 62))   # U: pin (60,62)
    wire(msp, [(50, 52), (60, 52)])
    wire(msp, [(60, 52), (70, 52)])
    wire(msp, [(60, 52), (60, 62)])
    text(msp, "S1", (40, 57))
    text(msp, "T1", (70, 57))
    text(msp, "U1", (55, 66))
    return save(doc, tmp, "three_way.dxf")


def dangling(tmp: Path) -> str:
    """Провод с одним выводом: второй конец висит в воздухе."""
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    msp = doc.modelspace()
    msp.add_blockref("RES", (40, 50))   # pin (50,52)
    wire(msp, [(50, 52), (70, 52)])     # свободный конец (70,52)
    return save(doc, tmp, "dangling.dxf")


def snap_gap(tmp: Path, gap: float) -> str:
    """Два провода с зазором gap между концами (допуск snap_mm = 0.5)."""
    doc = new_doc()
    block_rect(doc, "RES", 10, 4)
    msp = doc.modelspace()
    msp.add_blockref("RES", (0, 50))    # S1: pin (10,52)
    msp.add_blockref("RES", (20, 50))   # S2: pin (20,52)
    wire(msp, [(10, 52), (14.7, 52)])
    wire(msp, [(14.7 + gap, 52), (20, 52)])
    text(msp, "S1", (0, 57))
    text(msp, "S2", (20, 57))
    return save(doc, tmp, f"gap_{gap}.dxf")


def assembly(tmp: Path, duplicate_row: bool = False) -> tuple[str, dict]:
    """Сборка: выноски 1, 2 (с лидерами), 3 (без лидера); спецификация 1, 2, 5.

    Выноска 1 ведёт к контуру детали (не блок) → part без имени.
    Выноска 2 ведёт к блоку BRACKET → part с именем блока.
    Строка 5 спецификации без выноски; выноска 3 без строки спецификации.
    """
    doc = new_doc()
    block_rect(doc, "BRACKET", 20, 10)
    msp = doc.modelspace()
    msp.add_lwpolyline([(100, 100), (140, 100), (140, 120), (100, 120)], close=True)  # контур детали
    msp.add_blockref("BRACKET", (200, 100))                                            # кронштейн
    for cx, cy, label in ((80, 120, "1"), (180, 120, "2"), (30, 30, "3")):
        msp.add_circle((cx, cy), 4)
        text(msp, label, (cx - 0.8, cy - 1.2))
    wire(msp, [(84, 120), (100, 120)])     # лидер 1 → контур детали
    wire(msp, [(184, 120), (200, 110)])    # лидер 2 → угол блока BRACKET
    rows = [
        (60, [("1", 60), ("Вал", 75), ("1", 120), ("Сталь", 140)]),
        (55, [("2", 60), ("Крепёж", 75), ("4", 120)]),
        (50, [("5", 60), ("Шайба", 75), ("8", 120)]),
        (65, [("Поз.", 60), ("Наименование", 75)]),
    ]
    if duplicate_row:  # вторая строка с номером 1: совпадение неоднозначно
        rows.append((45, [("1", 60), ("Гайка", 75), ("2", 120)]))
    for y, cells in rows:
        for value, x in cells:
            text(msp, value, (x, y))
    path = save(doc, tmp, "assembly.dxf")
    expected = {
        "callouts": {"1", "2", "3"},
        "leaders": 2,
        "spec_matched": {"1", "2"},
        "unmatched_callout": True,      # выноска 3
        "unmatched_spec_row": True,     # строка 5
        "leader_unknown": True,         # выноска 1 → контур без блока
    }
    return path, expected
