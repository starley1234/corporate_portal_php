"""Структура OCR из двух пользовательских образцов; фамилии обезличены."""
import json
from pathlib import Path
from types import SimpleNamespace

import pytest

from prx_workers.handlers.prx400_specflow import parse, handler

HERE = Path(__file__).parent
ROOT = HERE.parents[3]
TPL = json.loads((ROOT / 'application/modules/prx400_specflow/config/templates/spec_generic_v1.json').read_text())
BAD = (HERE / 'fixtures/mineru_bad.html').read_text()
GOOD = (HERE / 'fixtures/mineru_good.html').read_text()


def test_mineru_bad_spans_footer_and_continuation():
    assert parse.detect_template(BAD, [TPL])[0] == TPL
    out = parse.parse(BAD, TPL)
    assert [r['pos'] for r in out['rows']] == [1, 2, 3, 5]
    assert [r['qty'] for r in out['rows']] == [1, 42, 2, 2]
    assert out['rows'][0]['code_doc'] == 'АСДБ.04.37.0473.00.91'
    assert out['rows'][0]['raw_name'].endswith('1127x4.93')
    assert out['rows'][2]['section'] == 'Материалы'
    assert out['rows'][2]['raw_name'] == 'Прокладка Ksil V-0 Soft Medium Grey PSA'
    meta = out['metadata'][0]
    assert (meta['title'], meta['designation']) == ('Панель пола', 'АСДБ.04.37.0173.00.99')
    assert len(meta['people']) == 5 and meta['people'][0]['name'] == 'Иванов'
    assert all(person['signed'] is None for person in meta['people'])


def test_mineru_good_width_and_rowspan():
    out = parse.parse(GOOD, TPL)
    assert [(r['pos'], r['raw_name'], r['qty']) for r in out['rows']] == [
        (1, 'Штуцер', 1), (2, 'Адаптер M20', 1), (3, 'Кольцо 208x178x20', 1), (4, 'Воздуховод 178x400', 1), (5, 'Кронштейн', 2)]
    assert all(r['unit'] == 'шт.' for r in out['rows'])
    assert out['metadata'][0]['title'] == 'Воздуховод измерительный'
    assert out['metadata'][0]['designation'] == 'АСДБ.04.27.907.00.99'


def test_html_multiple_pages_repeat_header_and_unknown_tables():
    out = parse.parse(BAD + '\f' + GOOD, TPL)
    assert [r['page'] for r in out['rows']] == [1]*4 + [2]*5
    assert [m['page'] for m in out['metadata']] == [1, 2]
    with pytest.raises(ValueError, match='header_not_found'):
        parse.parse('<table><tr><td>text</td></tr></table>', TPL)


def test_html_headerless_continuation():
    continuation = '<table><tr><td></td><td></td><td>A3</td><td></td><td>6</td><td colspan="2">КОД</td><td colspan="2">Гайка</td><td>3</td><td></td></tr></table>'
    out = parse.parse(BAD + '\f' + continuation, TPL)
    assert out['rows'][-1]['raw_name'] == 'Гайка'
    assert out['rows'][-1]['page'] == 2


@pytest.mark.asyncio
async def test_page_coverage_known_and_unknown(monkeypatch, tmp_path):
    async def probe(*a, **kw): return {'pages': 2}
    async def progress(*a, **kw): pass
    monkeypatch.setattr(handler, 'probe_pdf', probe)
    async def ocr_unknown(*a, **kw): return {'text': BAD, 'pages_processed': None}
    monkeypatch.setattr(handler, 'extract_pdf', ocr_unknown)
    ctx = SimpleNamespace(progress=progress)
    lim = {'max_pdf_bytes': 100, 'max_pages': 10, 'max_text_bytes': 100000, 'pdf_memory_mb': 100, 'max_rows': 100}
    out = await handler._parse_file(ctx, tmp_path / 'a.pdf', 'ocr', [TPL], None, None, lim)
    assert 'ocr_page_coverage_unknown' in out['warnings']
    assert 'page' not in out['result']['rows'][0]
    assert out['result']['stats']['pages_processed'] is None
    async def ocr_known(*a, **kw): return {'text': BAD, 'page_texts': [BAD, 'пустой лист'], 'pages_processed': 2}
    monkeypatch.setattr(handler, 'extract_pdf', ocr_known)
    out = await handler._parse_file(ctx, tmp_path / 'a.pdf', 'ocr', [TPL], None, None, lim)
    assert out['pages_without_rows'] == [2]
    assert out['result']['rows'][0]['page'] == 1
