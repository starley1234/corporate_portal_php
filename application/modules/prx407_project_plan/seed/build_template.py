#!/usr/bin/env python3
"""Шаблон XLSX + rules.json → template.json: справочник работ, строки форм, связи, формулы.

Запускается разработчиком при смене шаблона, не порталом:

    python3 application/modules/prx407_project_plan/seed/build_template.py          # пересобрать
    python3 application/modules/prx407_project_plan/seed/build_template.py --check  # сверить

Миграция читает только template.json. Исправления дефектов шаблона — данные в
rules.json; здесь их применение и проверки. Любое расхождение, которого нет в
правилах, — ошибка сборки, а не догадка.
"""
from __future__ import annotations

import hashlib
import json
import re
import sys
from pathlib import Path

from xlsx_reader import Cell, Workbook, col_index, col_letters, shift_formula

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[3]
SOURCE = ROOT / 'initial_data/plan_project_template.xlsx'
RULES = HERE / 'rules.json'
TARGET = HERE / 'template.json'

UNITS = {'н.час.': 'norm_hour', 'маш.час.': 'machine_hour', 'тыс. руб.': 'kilo_rub', '%': 'ratio'}
FORMATS = {'norm_hour': '#,##0', 'machine_hour': '#,##0', 'kilo_rub': '#,##0.0', 'ratio': '0%'}
# Раскладка листов: столбец номера, названия, единицы, исполнителя, первый и последний столбец значений.
LAYOUT = {
    'design': {'code': 'C', 'title': 'D', 'unit': 'E', 'executor': 'B', 'first': 'F', 'last': 'K', 'rows': (6, 86)},
    'tests': {'code': 'B', 'title': 'C', 'unit': 'D', 'executor': 'P', 'first': 'E', 'last': 'N', 'rows': (8, 169)},
}
STAGES = [('design.1', 'pre_contract'), ('design.2.1', 'ep'), ('design.2.2', 'tp'), ('design.2.3', 'rkd'),
          ('design.2.4', 'lit_o'), ('design.2.5', 'lit_o1'), ('design.2.6', 'design_other'),
          ('design.6.3', 'object_tests'), ('tests.5.4', 'object_tests'), ('tests', 'tests')]
PHASES = ('ep', 'tp', 'rkd')
TERM = re.compile(r"(?:SUM\((?P<a>[A-Z]+\d+):(?P<b>[A-Z]+\d+)\)|(?:'(?P<sheet>[^']+)'!)?(?P<ref>[A-Z]+\d+))(?:\*(?P<k>[A-Z]+\d+))?")


class BuildError(RuntimeError):
    pass


def clean(text: str | None) -> str:
    return ' '.join((text or '').replace('\xad', '').split())


def split_ref(ref: str) -> tuple[str, int]:
    m = re.fullmatch(r'([A-Z]+)(\d+)', ref)
    return m[1], int(m[2])


def natural(code: str) -> list[int]:
    return [int(part) for part in code.split('.')]


def without_nulls(item: dict) -> dict:
    return {k: v for k, v in item.items() if v is not None and v != []}


class Builder:
    def __init__(self, source: Path = SOURCE, rules: dict | None = None):
        self.source = source
        self.rules = rules or json.loads(RULES.read_text(encoding='utf-8'))
        self.book = Workbook(source)
        self.sheet = {key: self.book.sheets[name] for key, name in self.rules['sheets'].items()}
        self.sheet_key = {name: key for key, name in self.rules['sheets'].items()}
        self.row_key: dict[tuple[str, int], str] = {}

    def rule(self, section: str, scope: str, row: int, default=None):
        return self.rules[section].get(scope, {}).get(str(row), default)

    def cell(self, scope: str, column: str, row: int) -> Cell:
        return self.sheet[scope].get(f'{column}{row}') or Cell()

    # ------------------------------------------------------------ справочник

    def works(self) -> list[dict]:
        duplicates = {int(k): v for k, v in self.rules['duplicates']['works'].items()}
        items, by_row, stack, group_no = [], {}, {}, {}
        for row in range(4, 452):
            title_cell = self.cell('works', 'C', row)
            source_title = clean(title_cell.value)
            if not source_title:
                raise BuildError(f'Справочник: пустая строка {row}')
            if row in duplicates:
                original = by_row[duplicates[row]]
                if clean(self.cell('works', 'C', duplicates[row]).value) != source_title:
                    raise BuildError(f'Строка {row} не повторяет {duplicates[row]}')
                original['source_rows'].append(row)
                continue
            source_code = clean(self.cell('works', 'B', row).value).rstrip('.')
            level = 1 if title_cell.bold else {1: 2, 3: 3, 7: 4}[title_cell.indent]
            if (level <= 2) != bool(source_code):
                raise BuildError(f'Справочник: номер и уровень не согласованы, строка {row}')
            level = next((to for start, end, to in self.rules['levels'] if start <= row <= end), level)
            parent = stack.get(level - 1)
            if level > 1 and parent is None:
                raise BuildError(f'Справочник: нет родителя, строка {row}')
            if source_code:
                code = self.rule('codes', 'works', row, source_code)
            else:
                group_no[parent] = group_no.get(parent, 0) + 1
                code = f'{parent}.{group_no[parent]}'
            stack = {k: v for k, v in stack.items() if k < level} | {level: code}
            title = self.rule('names', 'works', row, source_title)
            item = {
                'code': code, 'title': title, 'parent': parent, 'level': level, 'unit': 'norm_hour',
                'source_code': source_code if source_code and source_code != code else None,
                'source_title': source_title if source_title != title else None,
                'source_rows': [row], 'phases': [], 'platforms': [], 'synonyms': [],
            }
            items.append(item)
            by_row[row] = item
        codes = [item['code'] for item in items]
        if len(set(codes)) != len(codes):
            raise BuildError('Справочник: номера повторяются: ' + ', '.join(sorted({c for c in codes if codes.count(c) > 1})))
        self.work_by_row = by_row
        return self._order_works(items)

    def _order_works(self, items: list[dict]) -> list[dict]:
        """Раздел 7 — по номеру; остальные разделы — как в шаблоне (2.11 стоит сразу после 2.1)."""
        seventh = sorted((i for i in items if i['code'].split('.')[0] == '7'), key=lambda i: natural(i['code']))
        return [i for i in items if i['code'].split('.')[0] != '7'] + seventh

    @staticmethod
    def explicit_phases(title: str) -> list[str]:
        """Этапы, прямо названные в тексте. «ТП» как «техническое предложение» сюда не попадает."""
        low = title.lower()
        found = set()
        if 'эскизн' in low or 'этп' in low:
            found.add('ep')
        if 'этп' in low or re.search(r'техническ\w+\)?,?( и рабоч\w+)? проект', low) or re.search(r'\bтп\b(?!\))', low):
            found.add('tp')
        if 'ркд' in low or re.search(r'рабоч\w+ проект', low):
            found.add('rkd')
        return [p for p in PHASES if p in found]

    def tag_works(self, works: list[dict], rows: list[dict], links: list[list[str]]) -> None:
        stage = {row['key']: row['stage'] for row in rows}
        linked: dict[str, set[str]] = {}
        for row_key, code in links:
            if stage[row_key] in PHASES:
                linked.setdefault(code, set()).add(stage[row_key])
        by_code = {w['code']: w for w in works}
        platforms = {self.work_by_row[int(row)]['code']: tags for row, tags in self.rules['work_platforms'].items()}
        for work in sorted(works, key=lambda w: w['level']):
            parent = by_code.get(work['parent'], {'phases': [], 'platforms': []})
            work['phases'] = (self.explicit_phases(work['title'])
                              or [p for p in PHASES if p in linked.get(work['code'], ())] or list(parent['phases']))
            military = re.search(r'МО РФ|ГОСТ РВ', work['title'])
            work['platforms'] = platforms.get(work['code']) or (['military'] if military else list(parent['platforms']))
            row = work['source_rows'][0]
            words = list(self.rules['synonyms']['works'].get(str(row), []))
            words += [m for m in re.findall(r'\(([^()]{2,12})\)', work['title']) if m.upper() == m and re.search(r'[A-ZА-Я]{2}', m)]
            if work['source_title']:
                words.append(work['source_title'])
            work['synonyms'] = list(dict.fromkeys(w for w in words if w.lower() != work['title'].lower()))

    # ------------------------------------------------------------ строки форм

    def rows(self) -> list[dict]:
        rows = []
        for form in ('design', 'tests'):
            rows += self._form_rows(form)
        for item in self.rules['summary']:
            rows.append({'key': item['key'], 'form': 'summary', 'code': item['code'], 'title': item['title'], 'parent': None,
                         'kind': 'total', 'unit': item['unit'], 'stage': None, 'number_format': FORMATS[item['unit']],
                         'platforms': [], 'synonyms': []})
        keys = [r['key'] for r in rows]
        if len(set(keys)) != len(keys):
            raise BuildError('Ключи строк повторяются: ' + ', '.join(sorted({k for k in keys if keys.count(k) > 1})))
        known = set(keys)
        for row in rows:
            if row['parent'] is not None and row['parent'] not in known:
                raise BuildError(f"{row['key']}: нет родителя {row['parent']}")
        for key in (*self.rules['row_platforms'], *self.rules['synonyms']['rows']):
            if key not in known:
                raise BuildError(f'Правило для неизвестной строки {key}')
        by_key = {r['key']: r for r in rows}
        for row in rows:  # виды техники наследуются от ближайшего помеченного предка
            own = self.rules['row_platforms'].get(row['key'])
            node = row
            while own is None and node['parent']:
                node = by_key[node['parent']]
                own = self.rules['row_platforms'].get(node['key'])
            row['platforms'] = own or []
        return rows

    def _form_rows(self, form: str) -> list[dict]:
        layout, out, block = LAYOUT[form], [], None
        executors = self._executors(form)
        placeholders, ignored = self.rules['placeholders'][form], self.rules['ignored_rows'].get(form, [])
        for row in range(layout['rows'][0], layout['rows'][1] + 1):
            source_title = clean(self.cell(form, layout['title'], row).value)
            source_code = clean(self.cell(form, layout['code'], row).value).rstrip('.')
            if not source_title and not re.match(r'\D', source_code):
                continue
            if row in ignored:
                continue
            if not source_title:  # заголовок блока стоит в столбце номера («Коэффициент участия…»)
                source_title, source_code = source_code, ''
            code = self.rule('codes', form, row, source_code)
            key = self.rule('keys', form, row, f'{form}.{code}')
            if not re.fullmatch(r'[a-z]+(\.[a-z0-9]+)+', key):
                raise BuildError(f'{form}, строка {row}: нет номера и ключа ({source_code!r})')
            unit_text = clean(self.cell(form, layout['unit'], row).value)
            if unit_text and unit_text not in UNITS:
                raise BuildError(f'{form}, строка {row}: неизвестная единица {unit_text!r}')
            formula = self.rule('formulas', form, row) or self.cell(form, layout['first'], row).formula
            unit = UNITS.get(unit_text)
            duplicate = self.rule('duplicates', form, row)
            if duplicate is not None:
                kind = 'duplicate'
            elif formula:
                kind = 'reference' if '!' in formula else 'total'
                unit = unit or 'norm_hour'  # единственный случай — строка 8, правило R17
            elif unit is None:
                kind = 'heading'
            else:
                kind = 'factor' if unit == 'ratio' else 'input'
            title = self.rule('names', form, row, source_title)
            executor = None if row in self.rules['drop_executors'].get(form, []) else executors.get(row)
            self.row_key[form, row] = key
            if kind == 'heading':
                block = key
            out.append({
                'key': key, 'form': form, 'code': code, 'title': title,
                'parent': self.rule('parents', form, row) or self._parent(form, code, block),
                'kind': kind, 'unit': unit,
                'stage': next((stage for prefix, stage in STAGES if f'{key}.'.startswith(f'{prefix}.')), None),
                'executor': executor, 'is_placeholder': True if row in placeholders else None,
                'source_code': source_code if source_code != code else None,
                'source_title': source_title if source_title != title else None,
                'sheet_row': row, 'number_format': FORMATS.get(unit),
                'xlsx_formula': self.rule('formulas', form, row),
                'duplicate_of': self.row_key[form, duplicate] if duplicate is not None else None,
                'platforms': [], 'synonyms': list(self.rules['synonyms']['rows'].get(key, [])),
            })
        return out

    def _parent(self, form: str, code: str, block: str | None) -> str | None:
        """Родитель по номеру; строки ВВФ — под своим стандартом (ближайший заголовок выше)."""
        parent = f"{form}.{code.rpartition('.')[0]}"
        if block and block.startswith(f'{parent}.'):
            return block
        return parent if parent in self.row_key.values() else None

    def _executors(self, form: str) -> dict[int, str]:
        """Исполнитель; объединённые ячейки листа 1 раскладываются на все свои строки."""
        column = LAYOUT[form]['executor']
        found = {split_ref(ref)[1]: clean(cell.value) for ref, cell in self.sheet[form].items()
                 if split_ref(ref)[0] == column and clean(cell.value)}
        for area in self.book.merges[self.rules['sheets'][form]]:
            start, end = (split_ref(part) for part in area.split(':'))
            if start[0] == column and start[1] in found:
                found.update({row: found[start[1]] for row in range(start[1], end[1] + 1)})
        return {row: text for row, text in found.items() if re.search(r'\w', text)}

    # ------------------------------------------------------------ формулы → слагаемые

    def terms(self, rows: list[dict]) -> list[list[str | None]]:
        self._check_columns(rows)
        by_key = {r['key']: r for r in rows}
        terms: list[list[str | None]] = []
        exact_sum: dict[tuple[str, tuple[int, ...]], str] = {}
        parsed = {}
        for row in rows:
            if row['kind'] not in ('total', 'reference') or row['form'] == 'summary':
                continue
            form, first = row['form'], LAYOUT[row['form']]['first']
            formula = row['xlsx_formula'] or self.cell(form, first, row['sheet_row']).formula
            parsed[row['key']] = parts = self._parse(form, formula, row['key'])
            if len(parts) == 1 and parts[0][2] is None and len(parts[0][1]) > 1:
                exact_sum[parts[0][0], parts[0][1]] = row['key']
        double = {}  # 5.1.4 = SUM(климат) + SUM(мороз): пара диапазонов тоже чей-то готовый итог
        for key, parts in parsed.items():
            if all(k is None for *_, k in parts) and len(parts) > 1:
                double[tuple(sorted((f, r) for f, r, _ in parts))] = key
        for key, parts in parsed.items():
            factors = sorted({k for *_, k in parts if k})
            if factors:  # трудоёмкость = длительность × сумма коэффициентов
                ranges = tuple(sorted({(f, r) for f, r, _ in parts}))
                base = double.get(ranges) or (exact_sum.get(ranges[0]) if len(ranges) == 1 else None)
                if base is None or len(parts) != len(ranges) * len(factors):
                    raise BuildError(f'{key}: формула трудоёмкости не опирается на итог длительности')
                terms += [[key, base, self.row_key['tests', f]] for f in factors]
                continue
            for form, refs, _ in parts:
                for ref in refs:
                    source = self.row_key.get((form, ref))
                    if source is None or by_key[source]['kind'] in ('heading', 'duplicate'):
                        continue
                    if by_key[source]['unit'] != by_key[key]['unit']:
                        raise BuildError(f'{key}: складываются разные единицы ({source})')
                    terms.append([key, source, None])
        for item in self.rules['summary']:
            terms += [[item['key'], source, None] for source in item['terms']]
        for target, source, _ in terms:
            if source not in by_key:
                raise BuildError(f'{target}: неизвестное слагаемое {source}')
            if target.startswith('summary.') and by_key[source]['unit'] != by_key[target]['unit']:
                raise BuildError(f'{target}: складываются разные единицы ({source})')
        return terms

    def _parse(self, form: str, formula: str, key: str) -> list[tuple[str, tuple[int, ...], int | None]]:
        text, parts, position = re.sub(r'\s+(?=[A-Z+*(])', '', formula.replace('\n', '')), [], 0
        while position < len(text):
            m = TERM.match(text, position)
            if not m:
                raise BuildError(f'{key}: формула не разобрана: {formula}')
            sheet = self.sheet_key[m['sheet']] if m['sheet'] else form
            if m['ref']:
                refs = (split_ref(m['ref'])[1],)
            else:
                refs = tuple(range(split_ref(m['a'])[1], split_ref(m['b'])[1] + 1))
            parts.append((sheet, refs, split_ref(m['k'])[1] if m['k'] else None))
            position = m.end()
            if position < len(text):
                if text[position] != '+':
                    raise BuildError(f'{key}: неожиданный знак в формуле: {formula}')
                position += 1
        return parts

    def _check_columns(self, rows: list[dict]) -> None:
        """Формула обязана ссылаться на свой столбец и повторяться во всех столбцах, если нет правила."""
        for row in rows:
            if row['form'] == 'summary' or row['kind'] not in ('total', 'reference') or row['xlsx_formula']:
                continue
            layout = LAYOUT[row['form']]
            base = self.cell(row['form'], layout['first'], row['sheet_row']).formula
            for index in range(col_index(layout['first']), col_index(layout['last']) + 1):
                column, shift = col_letters(index), index - col_index(layout['first'])
                actual = self.cell(row['form'], column, row['sheet_row']).formula or ''
                if ''.join(actual.split()) != ''.join(shift_formula(base, shift, 0).split()):
                    raise BuildError(f"{row['form']}!{column}{row['sheet_row']}: формула не повторяет {layout['first']}: {actual!r}")
                if {c for c in re.findall(r'([A-Z]+)\d+', actual)} != {column}:
                    raise BuildError(f"{row['form']}!{column}{row['sheet_row']}: ссылка на чужой столбец: {actual}")

    # ------------------------------------------------------------ сборка

    def links(self) -> list[list[str]]:
        return [[self.row_key[form, int(row)], self.work_by_row[target]['code']]
                for form, table in self.rules['links'].items() for row, targets in table.items() for target in targets]

    def build(self) -> dict:
        works, rows = self.works(), self.rows()
        links = self.links()
        self.tag_works(works, rows, links)
        terms = self.terms(rows)
        return {
            'format': 'prx407-template/1',
            'id': self.rules['template_id'],
            'title': self.rules['title'],
            'source': {'file': str(self.source.relative_to(ROOT)), 'sha256': hashlib.sha256(self.source.read_bytes()).hexdigest()},
            'sheets': self.rules['sheets'],
            'fixes': self.rules['fixes'],
            'works': [without_nulls(w) for w in works],
            'rows': [without_nulls(r) for r in rows],
            'terms': terms,
            'links': links,
        }


def dump(data: dict) -> str:
    """Одна запись — одна строка: правка шаблона видна в diff построчно."""
    parts = []
    for key, value in data.items():
        if isinstance(value, list):
            body = ',\n'.join('    ' + json.dumps(item, ensure_ascii=False) for item in value)
            parts.append(f'  {json.dumps(key)}: [\n{body}\n  ]')
        else:
            parts.append(f'  {json.dumps(key)}: {json.dumps(value, ensure_ascii=False)}')
    return '{\n' + ',\n'.join(parts) + '\n}\n'


def main() -> int:
    text = dump(Builder().build())
    if '--check' in sys.argv:
        if not TARGET.is_file() or TARGET.read_text(encoding='utf-8') != text:
            print('template.json не соответствует шаблону и правилам: пересоберите build_template.py', file=sys.stderr)
            return 1
        return 0
    TARGET.write_text(text, encoding='utf-8')
    data = json.loads(text)
    print(', '.join(f'{key}: {len(data[key])}' for key in ('works', 'rows', 'terms', 'links', 'fixes')))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
