import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const root = new URL('../../', import.meta.url);
const source = readFileSync(new URL('public_html/assets/js/prx447-bench.js', root), 'utf8');

const OCR = {
    kind: 'ocr', engine: 'pdf_layout', provider: 'pdftotext', chars: 40, warnings: [],
    pages: [
        { page: 1, text: 'Поз.  Наименование\n1     <img src=x onerror=alert(1)>', lines: [
            { text: 'Поз.  Наименование', bbox: [0.1, 0.1, 0.5, 0.12] },
            { text: '1     <img src=x onerror=alert(1)>', bbox: [0.1, 0.2, 0.6, 0.22], conf: 41 },
        ] },
        { page: 2, text: '2     Гайка', lines: [{ text: '2     Гайка', bbox: [0.1, 0.1, 0.4, 0.12] }] },
    ],
};
const TPL = {
    kind: 'template', template: { id: 'spec_generic_v1', how: 'auto' }, error: null,
    header: { line: 0, page: 1, mapping: { pos: 0, item_name: 1 }, cells: ['Поз.', 'Наименование'] },
    detection: [{ template_id: 'spec_generic_v1', hits: ['поз'], anchors: 3, need: 2, chosen: true }],
    candidates: [{ line: 0, hits: 2 }],
    rows: [{ pos: 1, pos_path: '1', raw_name: 'Болт', qty: 8, page: 1, lines: [1], flags: [] },
           { pos: 2, pos_path: '2', raw_name: 'Гайка', qty: 4, page: 2, lines: [2], flags: [] }],
    trace: [{ i: 0, page: 1, kind: 'header', text: 'Поз.  Наименование' }, { i: 1, page: 1, kind: 'row', row: 0, text: '1     Болт', cells: ['1', 'Болт'] },
            { i: 2, page: 2, kind: 'row', row: 1, text: '2     Гайка' }],
    math: { summary: 'математика сходится', row_errors: [], gaps: [] },
};
const LLM = {
    kind: 'llm', mode: 'hybrid', model: 'qwen', failed_pages: 0, warnings: [],
    rows: [{ pos: 1, pos_path: '1', raw_name: 'Болт', qty: 8, page: 1 }, { pos: 3, pos_path: '3', raw_name: 'Шайба', qty: 2, page: 2 }],
    pages: [{ page: 1, raw: '{"rows":[]}', prompt: { system: 's', user: 'u', image: 'PNG 1600×2263' }, error: null }],
};

function page({ stages, pages = [{ page: 1, width: 1600, height: 2263 }, { page: 2, width: 1600, height: 2263 }], saved = null, extra = {} } = {}) {
    const data = { run_id: 4, pages, stages, templates: [{ template_id: 'spec_generic_v1', template_name: 'Г' }] };
    const html = `<form><input type="radio" name="engine" value="pdf_layout" checked data-prx447-engine><input type="radio" name="engine" value="tesseract" data-prx447-engine>
        <div data-prx447-tesseract><select name="psm"><option>6</option></select></div></form>
        <select data-prx447-template-pick><option value="spec_generic_v1" selected>g</option></select><textarea data-prx447-template-json></textarea><button data-prx447-template-copy></button>
        <span data-prx447-poll hidden></span>
        <button data-prx447-count="2"></button><button data-prx447-count="3"></button><button data-prx447-count="4"></button>
        <input type="checkbox" data-prx447-sync checked><input type="checkbox" data-prx447-wrap>
        <div data-prx447-panes></div>
        <select data-prx447-diff="a"></select><select data-prx447-diff="b"></select><div data-prx447-diff-out></div>
        <script type="application/json" id="prx447-data">${JSON.stringify(data)}</script>`;
    const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'https://portal.local/prx447_specbench/run/4' });
    const w = dom.window;
    if (saved) w.localStorage.setItem('prx447:4', JSON.stringify(saved));
    const timers = [];
    const fetched = [];
    w.setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
    w.requestAnimationFrame = (fn) => fn();
    const bodies = { 11: OCR, 12: TPL, 13: LLM, ...extra };
    w.fetch = (url) => {
        fetched.push(url);
        const id = Number(String(url).split('/').pop());
        return Promise.resolve({ ok: true, json: () => Promise.resolve(bodies[id] || { stages }) });
    };
    w.eval(source);
    return { dom, w, timers, fetched };
}

const DONE = [
    { id: 10, kind: 'pages', label: 'Страницы', status: 'done', source_stage_id: null },
    { id: 11, kind: 'ocr', label: 'OCR · pdf_layout', status: 'done', source_stage_id: null },
    { id: 12, kind: 'template', label: 'Шаблон · авто ← #11', status: 'done', source_stage_id: 11 },
    { id: 13, kind: 'llm', label: 'LLM · hybrid ← #11', status: 'done', source_stage_id: 11 },
];
const plain = (v) => JSON.parse(JSON.stringify(v));
const tick = () => new Promise((r) => setTimeout(r, 0));

test('sync anchor: page + fraction, not proportion of total height', () => {
    const p = page({ stages: [] });
    try {
        const { anchorOf, targetTop } = p.w.PRX447;
        const a = [{ page: 'top', top: 0, height: 50 }, { page: '1', top: 50, height: 1000 }, { page: '2', top: 1050, height: 1000 }];
        const b = [{ page: 'top', top: 0, height: 120 }, { page: '1', top: 120, height: 300 }, { page: '2', top: 420, height: 900 }];
        const anchor = anchorOf(a, 1550);
        assert.deepEqual(plain(anchor), { page: '2', frac: 0.5 });
        assert.equal(targetTop(b, anchor), 420 + 450);
        assert.deepEqual(plain(anchorOf(a, 25)), { page: 'top', frac: 0.5 });
        assert.equal(targetTop(b, { page: '7', frac: 0 }), null);
    } finally { p.dom.window.close(); }
});

test('row diff by position: same / differing fields / only in one side', () => {
    const p = page({ stages: [] });
    try {
        const r = p.w.PRX447.diffRows(
            [{ pos_path: '1', raw_name: 'Болт  М6', qty: 8, unit: 'шт.' }, { pos_path: '2', raw_name: 'Гайка', qty: 4 }, { pos_path: '10', raw_name: 'Лак' }],
            [{ pos_path: '1', raw_name: 'болт м6', qty: '8.0', unit: 'шт' }, { pos_path: '2', raw_name: 'Гайка', qty: 5 }, { pos_path: '3', raw_name: 'Шайба' }]);
        assert.deepEqual(plain(r.counts), { same: 1, diff: 1, only_a: 1, only_b: 1 });
        assert.deepEqual(plain(r.items.map((i) => i.key)), ['1', '2', '3', '10']);
        assert.deepEqual(plain(r.items[1].fields), ['qty']);
        assert.equal(p.w.PRX447.sameValue('code_doc', 'КБ 20.01', 'кб20.01'), true);
        assert.deepEqual(plain(p.w.PRX447.traceLineIndex([{ page: 1 }, { page: 1 }, { page: 2 }, { page: 1 }])), [0, 1, 0, 2]);
    } finally { p.dom.window.close(); }
});

test('default panes: PDF pages, latest OCR, latest row stage; OCR text is inert', async () => {
    const p = page({ stages: DONE });
    try {
        await tick(); await tick();
        const panes = p.w.document.querySelectorAll('[data-prx447-scroll]');
        assert.equal(panes.length, 3);
        const imgs = panes[0].querySelectorAll('img');
        assert.equal(imgs.length, 2);
        assert.equal(imgs[1].getAttribute('src'), '/prx447_specbench/page/4?n=2');
        assert.deepEqual([...panes[1].querySelectorAll('section')].map((s) => s.dataset.page), ['1', '2']);
        assert.equal(p.w.document.querySelectorAll('img').length, 2, 'текст OCR не превращается в разметку');
        assert.ok(panes[1].textContent.includes('<img src=x onerror=alert(1)>'));
        assert.match(panes[1].querySelector('[data-line="1"]').className, /text-rose-700/);
        assert.ok(p.fetched.includes('/prx447_specbench/stage_data/11'));
        assert.equal(p.timers.length, 0, 'нет этапов в работе — нет опроса');
    } finally { p.dom.window.close(); }
});

test('hover OCR line draws its box on the page image; template row lights source lines', async () => {
    const p = page({ stages: DONE, saved: { count: 3, views: [{ view: 'pdf' }, { view: 'stage:11' }, { view: 'stage:12', mode: 'rows' }, { view: 'pdf' }], sync: true } });
    try {
        await tick(); await tick(); await tick();
        const doc = p.w.document;
        const line = doc.querySelector('[data-hl="ocr"][data-p="1"][data-line="1"]');
        line.dispatchEvent(new p.w.MouseEvent('mouseover', { bubbles: true }));
        await tick();
        const box = doc.querySelector('[data-prx447-overlay="1"] [data-prx447-box]');
        assert.ok(box, 'рамка на картинке');
        assert.equal(box.style.left, '10%');
        assert.equal(box.style.top, '20%');
        const row = doc.querySelector('[data-hl="rowlines"]');
        assert.equal(row.dataset.refs, '1:1');
        row.dispatchEvent(new p.w.MouseEvent('mouseover', { bubbles: true }));
        await tick();
        assert.match(doc.querySelector('[data-hl="ocr"][data-p="1"][data-line="1"]').className, /outline-blue-500/);
        assert.equal(doc.querySelectorAll('[data-prx447-box]').length, 1, 'старая подсветка снята');
    } finally { p.dom.window.close(); }
});

test('template trace shows line kinds and header mapping; diff defaults to template vs LLM', async () => {
    const p = page({ stages: DONE, saved: { count: 2, views: [{ view: 'stage:12' }, { view: 'stage:13', mode: 'raw' }], sync: true } });
    try {
        await tick(); await tick(); await tick();
        const panes = p.w.document.querySelectorAll('[data-prx447-scroll]');
        assert.equal(panes.length, 2);
        assert.ok(panes[0].textContent.includes('pos ← «Поз.»'));
        assert.ok(panes[0].textContent.includes('позиция 1'));
        assert.ok(panes[1].textContent.includes('{"rows":[]}'));
        assert.equal(p.w.document.querySelector('[data-prx447-diff="a"]').value, '12');
        assert.equal(p.w.document.querySelector('[data-prx447-diff="b"]').value, '13');
        const out = p.w.document.querySelector('[data-prx447-diff-out]').textContent;
        assert.ok(out.includes('совпало 1') && out.includes('только в A 1') && out.includes('только в B 1'));
    } finally { p.dom.window.close(); }
});

test('pending stage starts polling; deleted stage in saved layout falls back to PDF; forms helpers', async () => {
    const stages = [...DONE.slice(0, 2), { id: 14, kind: 'llm', label: 'LLM', status: 'running', source_stage_id: null }];
    const p = page({ stages, saved: { count: 2, views: [{ view: 'stage:99' }, { view: 'stage:11' }] } });
    try {
        assert.equal(p.timers.length, 1);
        assert.equal(p.timers[0].ms, 3000);
        assert.equal(p.w.document.querySelector('[data-prx447-poll]').hidden, false);
        assert.equal(p.w.document.querySelector('[data-prx447-scroll="0"]').querySelectorAll('img').length, 2);
        assert.equal(p.w.document.querySelector('[data-prx447-tesseract]').hidden, true);
        p.w.document.querySelector('[data-prx447-template-copy]').click();
        assert.equal(JSON.parse(p.w.document.querySelector('[data-prx447-template-json]').value).template_id, 'spec_generic_v1');
        assert.equal(p.w.document.querySelector('[data-prx447-diff="a"]').disabled, true);
    } finally { p.dom.window.close(); }
});

test('view escapes data JSON and module files use the design system', () => {
    const view = readFileSync(new URL('application/modules/prx447_specbench/views/prx447/run.php', root), 'utf8');
    assert.match(view, /JSON_HEX_TAG/);
    assert.doesNotMatch(source, /innerHTML|insertAdjacentHTML|\bsticky\b|window\.confirm/);
    assert.doesNotMatch(view, /\bsticky\b|container mx-auto|<style/);
});

test('template over LLM output is labelled and its rows do not point at OCR lines', async () => {
    const TPL_LLM = { kind: 'template', source_kind: 'llm', template: { id: 'spec_generic_v1', how: 'fallback' }, error: null, header: null,
        detection: [], candidates: [], math: { summary: 'пропуски нумерации: 1' },
        rows: [{ pos_path: '3', raw_name: 'Крышка', page: 1, lines: [1] }],
        trace: [{ i: 0, page: 1, kind: 'orphan', text: 'Детали' }, { i: 1, page: 1, kind: 'row', row: 0, text: '3 | Крышка' }] };
    const stages = [...DONE, { id: 14, kind: 'template', label: 'Шаблон ← #13', status: 'done', source_stage_id: 13 }];
    const p = page({ stages, extra: { 14: TPL_LLM }, saved: { count: 2, views: [{ view: 'stage:11' }, { view: 'stage:14', mode: 'trace' }] } });
    try {
        await tick(); await tick(); await tick();
        const pane = p.w.document.querySelector('[data-prx447-scroll="1"]');
        assert.ok(pane.textContent.includes('якоря не найдены, взят: spec_generic_v1'));
        assert.ok(pane.textContent.includes('поверх ответа LLM'));
        assert.ok(pane.textContent.includes('потеряна'));
        const line = pane.querySelector('[data-hl="trace"][data-line="1"]');
        assert.equal(line.dataset.src, '13');
        line.dispatchEvent(new p.w.MouseEvent('mouseover', { bubbles: true }));
        await tick();
        assert.equal(p.w.document.querySelectorAll('[data-prx447-box]').length, 0, 'у строк LLM нет рамок на странице');
        assert.doesNotMatch(p.w.document.querySelector('[data-prx447-scroll="0"] [data-line="1"]').className, /outline-blue-500/);
    } finally { p.dom.window.close(); }
});
