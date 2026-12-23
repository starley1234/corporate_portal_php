"""Чтение XLSX стандартной библиотекой: значения, формулы, форматы, отступы.

Нужен только сборщику seed (build_template.py) и его тестам. В рантайме портала
шаблон не читается. Внешних зависимостей нет намеренно: проверка идёт в
`make check`, где pip-пакеты не ставятся.
"""
from __future__ import annotations

import re
import zipfile
from dataclasses import dataclass
from pathlib import Path
from xml.etree import ElementTree as ET

NS = '{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
REL = '{http://schemas.openxmlformats.org/officeDocument/2006/relationships}'
REF = re.compile(r"(\$?)([A-Z]{1,3})(\$?)(\d+)(?![\d(])")
BUILTIN_FORMATS = {0: 'General', 1: '0', 2: '0.00', 3: '#,##0', 4: '#,##0.00', 9: '0%', 10: '0.00%', 16: 'd-mmm', 49: '@'}


def col_index(letters: str) -> int:
    number = 0
    for ch in letters:
        number = number * 26 + ord(ch) - 64
    return number


def col_letters(index: int) -> str:
    out = ''
    while index:
        index, rest = divmod(index - 1, 26)
        out = chr(65 + rest) + out
    return out


def shift_formula(formula: str, d_col: int, d_row: int) -> str:
    """Сдвиг относительных ссылок — так Excel разворачивает общую (shared) формулу."""
    def move(m: re.Match) -> str:
        col = m[2] if m[1] else col_letters(col_index(m[2]) + d_col)
        row = m[4] if m[3] else str(int(m[4]) + d_row)
        return f'{m[1]}{col}{m[3]}{row}'
    return REF.sub(move, formula)


@dataclass
class Cell:
    value: str | None = None
    formula: str | None = None
    number_format: str = 'General'
    indent: int = 0
    bold: bool = False


class Workbook:
    def __init__(self, path: Path):
        with zipfile.ZipFile(path) as archive:
            self._strings = self._read_strings(archive)
            self._styles = self._read_styles(archive)
            rels = {r.get('Id'): r.get('Target') for r in ET.fromstring(archive.read('xl/_rels/workbook.xml.rels'))}
            book = ET.fromstring(archive.read('xl/workbook.xml'))
            self.sheets: dict[str, dict[str, Cell]] = {}
            self.merges: dict[str, list[str]] = {}
            for sheet in book.find(f'{NS}sheets'):
                root = ET.fromstring(archive.read('xl/' + rels[sheet.get(f'{REL}id')].removeprefix('/xl/')))
                self.sheets[sheet.get('name')] = self._read_cells(root)
                self.merges[sheet.get('name')] = [m.get('ref') for m in root.iter(f'{NS}mergeCell')]

    @staticmethod
    def _read_strings(archive: zipfile.ZipFile) -> list[str]:
        root = ET.fromstring(archive.read('xl/sharedStrings.xml'))
        return [''.join(t.text or '' for t in item.iter(f'{NS}t')) for item in root.findall(f'{NS}si')]

    @staticmethod
    def _read_styles(archive: zipfile.ZipFile) -> list[tuple[str, int, bool]]:
        root = ET.fromstring(archive.read('xl/styles.xml'))
        formats = dict(BUILTIN_FORMATS)
        for item in root.iter(f'{NS}numFmt'):
            formats[int(item.get('numFmtId'))] = item.get('formatCode')
        bold = [font.find(f'{NS}b') is not None for font in root.find(f'{NS}fonts')]
        styles = []
        for xf in root.find(f'{NS}cellXfs'):
            align = xf.find(f'{NS}alignment')
            styles.append((formats.get(int(xf.get('numFmtId', 0)), 'General'),
                           int(align.get('indent', 0)) if align is not None else 0,
                           bold[int(xf.get('fontId', 0))]))
        return styles

    def _read_cells(self, root: ET.Element) -> dict[str, Cell]:
        cells: dict[str, Cell] = {}
        shared: dict[str, tuple[str, str]] = {}
        for node in root.iter(f'{NS}c'):
            ref = node.get('r')
            number_format, indent, bold = self._styles[int(node.get('s', 0))]
            raw = node.find(f'{NS}v')
            value = raw.text if raw is not None else None
            if node.get('t') == 's' and value is not None:
                value = self._strings[int(value)]
            formula = node.find(f'{NS}f')
            text = None
            if formula is not None:
                text = formula.text
                if formula.get('t') == 'shared':
                    if text:
                        shared[formula.get('si')] = (ref, text)
                    else:
                        base, source = shared[formula.get('si')]
                        a, b = REF.fullmatch(base), REF.fullmatch(ref)
                        text = shift_formula(source, col_index(b[2]) - col_index(a[2]), int(b[4]) - int(a[4]))
            cells[ref] = Cell(value, text, number_format, indent, bold)
        return cells
