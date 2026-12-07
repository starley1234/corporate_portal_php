"""Разбор HTML-таблиц OCR с объединёнными ячейками, без выполнения HTML.

Только таблицы с опознанной шапкой спецификации. Основная надпись не является
строками BOM; подпись по текстовому OCR достоверно определить невозможно.
"""
from html.parser import HTMLParser
import re

from . import parse as p


class Tables(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tables = []
        self.table = None
        self.row = None
        self.cell = None
        self.depth = 0

    def handle_starttag(self, tag, attrs):
        if tag == 'table':
            self.depth += 1
            if self.depth == 1:
                self.table = []
                self.tables.append(self.table)
        elif self.depth == 1 and tag == 'tr':
            self.row = []
            self.table.append(self.row)
        elif self.depth == 1 and tag in ('td', 'th') and self.row is not None:
            attrs = dict(attrs)
            def span(key):
                try:
                    return min(64, max(1, int(attrs.get(key, 1))))
                except (ValueError, TypeError):
                    return 1
            self.cell = {'text': '', 'colspan': span('colspan'), 'rowspan': span('rowspan')}
            self.row.append(self.cell)
        elif tag == 'br' and self.cell is not None:
            self.cell['text'] += ' '

    def handle_data(self, data):
        if self.cell is not None and self.depth == 1:
            self.cell['text'] += data

    def handle_endtag(self, tag):
        if tag == 'table' and self.depth:
            self.depth -= 1
            if not self.depth:
                self.table = self.row = self.cell = None
        elif self.depth == 1 and tag in ('td', 'th') and self.cell is not None:
            self.cell['text'] = re.sub(r'\s+', ' ', self.cell['text']).strip()
            self.cell = None
        elif self.depth == 1 and tag == 'tr':
            self.row = None


def grid(table):
    """Вычислить координаты; продолжение rowspan оставляем пустым."""
    occupied = {}
    for row in table:
        cells = [''] * (max(occupied, default=-1) + 1)
        next_occupied = {i: n - 1 for i, n in occupied.items() if n > 1}
        col = 0
        for cell in row:
            width = cell['colspan']
            while any(i in occupied for i in range(col, col + width)):
                col += 1
            if len(cells) < col + width:
                cells.extend([''] * (col + width - len(cells)))
            cells[col] = cell['text']
            if cell['rowspan'] > 1:
                for i in range(col, col + width):
                    next_occupied[i] = cell['rowspan'] - 1
            col += width
        occupied = next_occupied
        yield cells


def header(cells, columns):
    mapping = {}
    for key, meta in columns.items():
        for i, cell in enumerate(cells):
            matches = meta.get('match') or []
            # Короткие метки («ед.», «кол.») не искать внутри «перед.» и т.п.
            if any((p._norm(cell) == p._norm(syn) if len(p._norm(syn)) <= 3 else p._matches(cell, [syn]))
                   for syn in matches if p._norm(syn)):
                mapping[key] = i
                break
    # Наименование и позиция отличают таблицу от основной надписи.
    return mapping if 'pos' in mapping and 'item_name' in mapping and len(mapping) >= 3 else None


def footer_metadata(table):
    # Разметка OCR основной надписи меняет колонки; используем исходные ячейки,
    # а не проекцию на сетку основной таблицы.
    roles = re.compile(r'^(?:разраб|разряд|пров|проб|нач\s*отд|нач\s*сам|н\s*контр|утв|учб|умб)', re.I)
    start = next((i for i, row in enumerate(table) if any(roles.match(p._norm(c['text'])) for c in row)), None)
    if start is None:
        return {}
    people = []
    for row in table[start:]:
        texts = [c['text'] for c in row]
        for i, text in enumerate(texts):
            if roles.match(p._norm(text)) and i + 1 < len(texts):
                name = texts[i + 1].strip()
                if name:
                    people.append({'role': text[:80], 'name': name[:160], 'signed': None})
                break
    designation = ''
    for row in table[max(0, start - 3):start + 2]:
        for c in row:
            value = c['text']
            if c['colspan'] >= 2 and re.fullmatch(r'[А-Яа-яA-Za-z0-9]+(?:[.\-][А-Яа-яA-Za-z0-9]+){3,}', value):
                designation = value[:64]
    title = ''
    for row in table[start:start + 6]:
        texts = [c['text'] for c in row]
        label = next ( (i for i, t in enumerate(texts) if p._norm(t) in ('лит', 'лист', 'листов')), None)
        if label is not None:
            for cell in reversed(row[:label]):
                if cell['colspan'] >= 2 and cell['text'] and not roles.match(p._norm(cell['text'])):
                    title = cell['text'][:255]
                    break
            if title:
                break
    return {'title': title, 'designation': designation, 'people': people}


def parse_html(text, tpl):
    rules = tpl.get('table_rules') or {}
    columns = rules.get('columns') or {}
    rows, metadata, row_pages = [], [], set()
    mapping = None
    width = None
    section = None
    section_page = None  # лист, где раздел напечатан в последний раз
    found = False
    for page, chunk in enumerate(text.split('\f'), 1):
        page_start = True  # до первой строки таблицы на этом листе
        parser = Tables()
        parser.feed(chunk)
        for table in parser.tables:
            table_rows = list(grid(table))
            header_index = next((i for i, cells in enumerate(table_rows) if header(cells, columns)), None)
            if header_index is None:
                # Продолжение только при той же сетке и наличии типичной позиции.
                # Отдельную основную надпись или произвольную таблицу не угадываем.
                if mapping is None or width is None or not any(
                    len(cells) == width and p._INT_RE.match(p._row_from_cells(cells, mapping).get('pos', ''))
                    and p._row_from_cells(cells, mapping).get('item_name', '')
                    for cells in table_rows
                ):
                    continue
                start = 0
            else:
                mapping = header(table_rows[header_index], columns)
                width = len(table_rows[header_index])
                start = header_index + 1
            found = True
            meta = footer_metadata(table)
            if meta:
                metadata.append({'page': page, **meta})
            footer_at = next((i for i, row in enumerate(table) if any(
                re.match(r'^(?:разраб|разряд|пров|проб|нач\s*отд|нач\s*сам|н\s*контр|утв|учб|умб)', p._norm(c['text']))
                for c in row)), len(table))
            for i in range(max(start, footer_at - 3), footer_at):
                if any(('докум' in p._norm(c['text']) or
                        (c['colspan'] >= 4 and re.fullmatch(r'[А-Яа-яA-Za-z0-9]+(?:[.\-][А-Яа-яA-Za-z0-9]+){3,}', c['text'])))
                       for c in table[i]):
                    footer_at = i
                    break
            for original, cells in zip(table[start:footer_at], table_rows[start:footer_at]):
                remap = header(cells, columns)
                if remap:
                    mapping = remap
                    continue
                vals = p._row_from_cells(cells, mapping)
                pos = p._INT_RE.match(vals.get('pos', ''))
                name = vals.get('item_name', '').strip()
                # Основная надпись — конец таблицы спецификации.
                texts = [c['text'] for c in original]
                if any(re.match(r'^(?:разраб|разряд|пров|проб|нач\s*отд|нач\s*сам|н\s*контр|утв|учб|умб)', p._norm(t)) for t in texts):
                    break
                if not pos and name and p.section_canon(name) in {
                        'Документация', 'Комплексы', 'Сборочные единицы', 'Детали',
                        'Стандартные изделия', 'Прочие изделия', 'Материалы', 'Комплекты'}:
                    # Раздел, начатый на прошлом листе, продолжается: заголовок
                    # на новом листе (эхо) не должен «переоткрывать» раздел.
                    if p.continued_section(section, name, page_start) and section_page != page:
                        pass
                    else:
                        section = p.section_canon(name)
                        section_page = page
                    page_start = False
                elif pos:
                    path = pos.group(1)
                    row = {'pos': int(path.rsplit('.', 1)[-1]), 'pos_path': path, 'section': section,
                           'section_source': 'inherited' if section_page is not None and section_page < page else 'document',
                           'raw_name': name, 'code_doc': vals.get('code_doc', ''), 'qty': p.to_number(vals.get('qty')),
                           'unit': vals.get('unit') or columns.get('unit', {}).get('default', ''),
                           'unit_price': p.to_number(vals.get('unit_price')), 'total_price': p.to_number(vals.get('total_price')),
                           'flags': [], 'page': page}
                    if 'level' in mapping:
                        level = p._level(vals.get('level', ''))
                        if level is not None:
                            row['level'] = level
                    rows.append(row)
                    row_pages.add(page)
                    page_start = False
                elif name and not vals.get('code_doc') and rows and rows[-1]['page'] == page and rows[-1]['section'] == section:
                    rows[-1]['raw_name'] = (rows[-1]['raw_name'] + ' ' + name).strip()[:4000]
    if not found:
        raise ValueError('header_not_found')
    p.normalize_levels(rows)
    totals = {}
    return {'rows': rows, 'totals': totals, 'math': p.run_math_checks(rows, totals, rules),
            'metadata': metadata, 'stats': {'rows': len(rows), 'row_pages': sorted(row_pages)}}
