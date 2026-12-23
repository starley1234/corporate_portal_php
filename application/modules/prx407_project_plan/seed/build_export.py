#!/usr/bin/env python3
"""Шаблон XLSX + template.json → export.json: части книги, в которые PHP вписывает значения.

    python3 application/modules/prx407_project_plan/seed/build_export.py          # пересобрать
    python3 application/modules/prx407_project_plan/seed/build_export.py --check  # сверить

Здесь один раз применяются правила rules.json: формулы, форматы, номера, названия и
недостающие столбцы изделий. Рантайм не открывает XLSX и не разбирает его: он меняет
значения ячеек в готовом XML. Форматирование, ширины, группировка и формулы — из шаблона.
"""
from __future__ import annotations

import json
import re
import sys
import zipfile
from copy import deepcopy
from pathlib import Path
from xml.etree import ElementTree as ET

from build_template import BuildError, SOURCE, TARGET as TEMPLATE, clean
from xlsx_reader import NS, REL, Workbook, col_index, col_letters, shift_formula

HERE = Path(__file__).resolve().parent
TARGET = HERE / 'export.json'
MAIN = NS.strip('{}')
PRODUCTS = 9
# value — столбец «Системы»; изделия идут сразу за ним.
SHEETS = {
    'works': {'path': 'xl/worksheets/sheet1.xml'},
    'design': {'path': 'xl/worksheets/sheet2.xml', 'code': 'C', 'title': 'D', 'unit': 'E', 'value': 'F', 'executor': 'P', 'header': 4},
    'tests': {'path': 'xl/worksheets/sheet3.xml', 'code': 'B', 'title': 'C', 'unit': 'D', 'value': 'E', 'executor': 'P', 'header': 5},
}
UNITS = {'norm_hour': 'н.час.', 'machine_hour': 'маш.час.', 'kilo_rub': 'тыс. руб.', 'ratio': '%'}
WRONG_FORMAT = {'design': range(79, 87), 'tests': [136, 138, *range(139, 143), *range(144, 161), *range(162, 170)]}
KEEP_NAMES = {'_xlnm._FilterDatabase', '_xlnm.Print_Area', '_xlnm.Print_Titles'}

ET.register_namespace('', MAIN)
ET.register_namespace('r', REL.strip('{}'))


def plain(root: ET.Element) -> ET.Element:
    """Убрать расширения Microsoft: они не нужны для показа и хранят путь к исходному файлу."""
    for node in root.iter():
        for name in list(node.attrib):
            if name.startswith('{') and not name.startswith((REL, '{http://www.w3.org/XML')):
                del node.attrib[name]
        for child in list(node):
            if not child.tag.startswith(NS):
                node.remove(child)
    return root


def dump(root: ET.Element) -> str:
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n' + ET.tostring(root, encoding='unicode')


class Sheet:
    def __init__(self, xml: bytes, strings: list[str]):
        self.root, self.strings = plain(ET.fromstring(xml)), strings
        self.rows = {int(r.get('r')): r for r in self.root.iter(f'{NS}row')}

    def cell(self, col: str, row: int, create: bool = True) -> ET.Element | None:
        line, ref = self.rows[row], f'{col}{row}'
        for at, node in enumerate(line):
            if node.get('r') == ref:
                return node
            if col_index(re.sub(r'\d', '', node.get('r'))) > col_index(col):
                break
        else:
            at = len(line)
        if not create:
            return None
        node = ET.Element(f'{NS}c', {'r': ref})
        line.insert(at, node)
        return node

    def text(self, col: str, row: int) -> str:
        node = self.cell(col, row, False)
        raw = node.find(f'{NS}v') if node is not None else None
        return '' if raw is None or not raw.text else self.strings[int(raw.text)] if node.get('t') == 's' else raw.text

    def put(self, col: str, row: int, *, text: str | None = None, formula: str | None = None) -> None:
        node = self.cell(col, row)
        for child in list(node):
            node.remove(child)
        node.attrib.pop('t', None)
        if formula is not None:
            ET.SubElement(node, f'{NS}f').text = formula
        elif text is not None:
            node.set('t', 'inlineStr')
            ET.SubElement(ET.SubElement(node, f'{NS}is'), f'{NS}t').text = text


class Styles:
    """Копии стилей ячеек с другим числовым форматом (R05–R07)."""

    def __init__(self, root: ET.Element):
        self.root, self.formats, self.made = root, root.find(f'{NS}numFmts'), {}
        self.xfs = root.find(f'{NS}cellXfs')

    def with_format(self, style: str, code: str) -> str:
        if (style, code) not in self.made:
            ident = next((f.get('numFmtId') for f in self.formats if f.get('formatCode') == code), None)
            if ident is None:
                ident = str(max([200, *(int(f.get('numFmtId')) for f in self.formats)]) + 1)
                ET.SubElement(self.formats, f'{NS}numFmt', {'numFmtId': ident, 'formatCode': code})
                self.formats.set('count', str(len(self.formats)))
            xf = deepcopy(self.xfs[int(style)])
            xf.set('numFmtId', ident)
            xf.set('applyNumberFormat', '1')
            self.xfs.append(xf)
            self.xfs.set('count', str(len(self.xfs)))
            self.made[style, code] = str(len(self.xfs) - 1)
        return self.made[style, code]


def columns(sheet: Sheet, first: str, value: str) -> None:
    """Ширины: «Система» и пять изделий видны, остальные скрыты; PHP открывает нужные."""
    cols = sheet.root.find(f'{NS}cols')
    wide = {}
    for node in cols:
        for index in range(int(node.get('min')), min(int(node.get('max')), 16) + 1):
            wide[index] = dict(node.attrib)
    tail = dict(cols[-1].attrib)
    start = col_index(value)
    for product in range(1, PRODUCTS + 1):
        wide[start + product] = dict(wide[start + 1])
        wide[start + product].pop('hidden', None)
        if product > 5:
            wide[start + product]['hidden'] = '1'
    wide[16] = {**tail, 'width': '24.140625', 'customWidth': '1'}
    for node in list(cols):
        cols.remove(node)
    for index in range(1, 17):
        ET.SubElement(cols, f'{NS}col', {**wide[index], 'min': str(index), 'max': str(index)})
    ET.SubElement(cols, f'{NS}col', {**tail, 'min': '17', 'max': '16384'})


def fix_sheet(name: str, sheet: Sheet, styles: Styles, rows: list[dict], book: dict) -> dict[str, int]:
    layout = SHEETS[name]
    value = col_index(layout['value'])
    letters = [col_letters(value + n) for n in range(PRODUCTS + 1)]
    columns(sheet, layout['code'], layout['value'])
    header = layout['header']

    # На листе 1 только пять столбцов изделий: остальные повторяют оформление последнего.
    for row in range(header, max(sheet.rows) + 1):
        if row not in sheet.rows:
            continue
        pattern = sheet.cell(letters[5], row, False)
        for col in letters[6:]:
            if pattern is not None:
                sheet.put(col, row)
                if pattern.get('s'):
                    sheet.cell(col, row).set('s', pattern.get('s'))
        sheet.rows[row].attrib.pop('spans', None)

    for n, col in enumerate(letters):
        if name == 'design':
            sheet.put(col, header, text='Система' if n == 0 else f'Изделие {n}')
            sheet.put(col, header + 1, text=str(n + 4))
        else:
            sheet.put(col, header, formula=f"'1. ЭП,ТП, РКД'!{col_letters(col_index('F') + n)}4")
            sheet.put(col, header + 1, text=str(n + 5))
    sheet.put(layout['executor'], header, text='Исполнитель')
    sheet.cell(layout['executor'], header).set('s', sheet.cell(letters[0], header).get('s'))

    used = {}
    for row in rows:
        number = row.get('sheet_row')
        if row['form'] != name or number is None:
            continue
        used[row['key']] = number
        if row['kind'] == 'heading':
            continue
        for field, new in (('code', row['code']), ('title', row['title']), ('unit', UNITS.get(row.get('unit'), ''))):
            if field == 'unit' and row['kind'] == 'duplicate':
                continue
            if clean(sheet.text(layout[field], number)).rstrip('.') != new.rstrip('.'):
                sheet.put(layout[field], number, text=new)
        if sheet.cell(layout['executor'], number).get('s') is None:
            sheet.cell(layout['executor'], number).set('s', '1')
        if name == 'tests':
            sheet.put('P', number)  # исполнителя вписывает PHP
        first = row.get('xlsx_formula') or (book[f'{letters[0]}{number}'].formula if f'{letters[0]}{number}' in book else None)
        calculated = row['kind'] in ('total', 'reference')
        if calculated and not first:
            raise BuildError(f"{name}: у итога {row['key']} нет формулы")
        for n, col in enumerate(letters):
            sheet.put(col, number, formula=shift_formula(first, n, 0) if calculated else None)
            if number in WRONG_FORMAT[name]:
                node = sheet.cell(col, number)
                node.set('s', styles.with_format(node.get('s', '0'), row['number_format']))
    if name == 'design':
        # R18: в подписи блока стояла фамилия сотрудника.
        for number in (39, 56):
            sheet.put('B', number)
        ignored = sheet.root.find(f'{NS}ignoredErrors')
        if ignored is not None:
            sheet.root.remove(ignored)
    return used


def fix_works(sheet: Sheet, works: list[dict]) -> int:
    """Справочник: номера (R11) и опечатки (R15). Порядок и повторы строк остаются как в шаблоне."""
    changed = 0
    for work in works:
        for number in work['source_rows']:
            code = clean(sheet.text('B', number)).rstrip('.')
            for col, new, old in (('B', work['code'], code), ('C', work['title'], clean(sheet.text('C', number)))):
                # Без номера в шаблоне — вложенный пункт или повтор: его номер есть только в справочнике.
                if old and old.rstrip('.') != new.rstrip('.'):
                    sheet.put(col, number, text=new)
                    changed += 1
    return changed


def build() -> dict:
    template = json.loads(TEMPLATE.read_text(encoding='utf-8'))
    book = Workbook(SOURCE)
    files: dict[str, str] = {}
    with zipfile.ZipFile(SOURCE) as archive:
        raw = {name: archive.read(name) for name in archive.namelist()}
    strings = [''.join(t.text or '' for t in item.iter(f'{NS}t')) for item in ET.fromstring(raw['xl/sharedStrings.xml']).findall(f'{NS}si')]
    styles = Styles(plain(ET.fromstring(raw['xl/styles.xml'])))
    rows = {}
    referenced: set[int] = set()
    for name, layout in SHEETS.items():
        sheet = Sheet(raw[layout['path']], strings)
        if name != 'works':
            rows |= fix_sheet(name, sheet, styles, template['rows'], book.sheets[template['sheets'][name]])
        else:
            fix_works(sheet, template['works'])
        referenced |= {int(c.find(f'{NS}v').text) for c in sheet.root.iter(f'{NS}c') if c.get('t') == 's'}
        for node in sheet.root.iter(f'{NS}sheetView'):
            node.attrib.pop('tabSelected', None)
            node.attrib.pop('view', None)
            if name == 'design':
                node.set('tabSelected', '1')
        dimension = sheet.root.find(f'{NS}dimension')
        if name != 'works':
            dimension.set('ref', f'A1:P{max(sheet.rows)}')
        setup = sheet.root.find(f'{NS}pageSetup')
        setup.attrib.pop(f'{REL}id', None)
        files[layout['path']] = dump(sheet.root)

    workbook = plain(ET.fromstring(raw['xl/workbook.xml']))
    names = workbook.find(f'{NS}definedNames')
    for node in list(names):
        if node.get('name') not in KEEP_NAMES or '#REF!' in (node.text or ''):
            names.remove(node)
        elif node.get('name') == '_xlnm.Print_Area' and node.get('localSheetId') in ('1', '2'):
            node.text = re.sub(r'\$[A-Z]+\$(\d+)$', r'$P$\1', node.text)
    calc = workbook.find(f'{NS}calcPr')
    if calc is None:
        raise BuildError('в книге нет calcPr')
    calc.attrib.clear()
    calc.set('fullCalcOnLoad', '1')
    view = workbook.find(f'{NS}bookViews')[0]
    view.set('activeTab', '1')
    files['xl/workbook.xml'] = dump(workbook)
    files['xl/styles.xml'] = dump(styles.root)
    shared = plain(ET.fromstring(raw['xl/sharedStrings.xml']))
    # Удалённые из ячеек тексты (фамилия из R18) не должны остаться внутри файла.
    for index, item in enumerate(list(shared)):
        if index not in referenced:
            for child in list(item):
                item.remove(child)
            ET.SubElement(item, f'{NS}t')
    files['xl/sharedStrings.xml'] = dump(shared)
    files['xl/theme/theme1.xml'] = raw['xl/theme/theme1.xml'].decode()
    files['xl/_rels/workbook.xml.rels'] = re.sub(r'<Relationship [^>]*calcChain[^>]*/>', '', raw['xl/_rels/workbook.xml.rels'].decode())
    types = raw['[Content_Types].xml'].decode()
    types = re.sub(r'<Override [^>]*(?:calcChain|docProps)[^>]*/>|<Default Extension="bin"[^>]*/>', '', types)
    files['[Content_Types].xml'] = types
    files['_rels/.rels'] = re.sub(r'<Relationship [^>]*docProps[^>]*/>', '', raw['_rels/.rels'].decode())
    layout = {name: {'path': SHEETS[name]['path'], 'header': SHEETS[name]['header'], 'executor': SHEETS[name]['executor'],
                     'columns': [col_letters(col_index(SHEETS[name]['value']) + n) for n in range(PRODUCTS + 1)]} for name in ('design', 'tests')}
    return {'template': template['id'], 'source_sha256': template['source']['sha256'], 'layout': layout, 'rows': rows, 'files': files}


def main() -> int:
    text = json.dumps(build(), ensure_ascii=False, indent=1, sort_keys=False) + '\n'
    if '--check' in sys.argv[1:]:
        if TARGET.read_text(encoding='utf-8') != text:
            print('export.json устарел: запустите build_export.py', file=sys.stderr)
            return 1
        print('export.json: OK')
        return 0
    TARGET.write_text(text, encoding='utf-8')
    print(f'export.json: {len(text)} символов')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
