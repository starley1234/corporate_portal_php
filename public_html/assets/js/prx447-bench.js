/*
 * prx447 — стенд разбора спецификаций: сравнение этапов бок о бок.
 *
 * Панель показывает картинки страниц или результат этапа (OCR, шаблон, LLM).
 * Содержимое каждой панели — блоки <section data-page>; синхронная прокрутка
 * переносит «страницу + долю внутри страницы» (у панелей разная высота
 * страниц, пропорция всей высоты врёт уже на второй странице). Наведение на
 * строку подсвечивает связанное: рамку строки на картинке (координаты из
 * OCR), строки OCR, из которых шаблон собрал позицию.
 *
 * Только интерфейс: данные — JSON из /prx447_specbench/stage_data/<id>, всё
 * выводится через textContent. Чистые функции — window.PRX447 (тесты
 * tests/Js/prx447.test.mjs).
 */
(function () {
    'use strict';

    var KIND = {
        header: ['шапка', 'border-l-4 border-blue-500 bg-blue-50 font-semibold dark:bg-blue-950/40'],
        row: ['позиция', 'border-l-4 border-emerald-500 bg-emerald-50 dark:bg-emerald-950/40'],
        continuation: ['продолжение', 'border-l-4 border-emerald-300 dark:border-emerald-700'],
        section: ['раздел', 'border-l-4 border-blue-300 font-semibold dark:border-blue-700'],
        totals: ['итог', 'border-l-4 border-gray-400 font-semibold'],
        orphan: ['потеряна', 'border-l-4 border-rose-500 bg-rose-50 dark:bg-rose-950/40'],
        before_header: ['до шапки', 'border-l-4 border-transparent text-gray-400 dark:text-gray-500'],
        skip: ['пропуск', 'border-l-4 border-transparent text-gray-400 dark:text-gray-500'],
        echo_header: ['повтор шапки', 'border-l-4 border-transparent text-gray-400 dark:text-gray-500'],
        num_header: ['номера граф', 'border-l-4 border-transparent text-gray-400 dark:text-gray-500'],
        empty: ['пусто', 'border-l-4 border-transparent text-gray-400 dark:text-gray-500'],
        unparsed: ['не разобрано', 'border-l-4 border-transparent text-gray-500 dark:text-gray-400']
    };
    var FIELDS = [
        ['code_doc', 'Обозначение'], ['raw_name', 'Наименование'], ['qty', 'Кол.'],
        ['unit', 'Ед.'], ['unit_price', 'Цена'], ['total_price', 'Сумма']
    ];
    var MODES = {
        ocr: [['text', 'Текст']],
        template: [['trace', 'Трассировка строк'], ['rows', 'Позиции']],
        llm: [['rows', 'Позиции'], ['raw', 'Сырой ответ'], ['prompt', 'Промпт']]
    };
    var PROVIDER_RU = {
        'prx400.local': 'как prx400: текстовый слой PDF, где его нет — tesseract',
        'prx400.remote': 'как prx400: удалённый OCR',
        pdftotext: 'текстовый слой PDF с координатами'
    };
    var KIND_RU = { pages: 'Страницы', ocr: 'OCR', template: 'Шаблон', llm: 'LLM' };
    var HL = 'outline outline-2 outline-blue-500';

    // ------------------------------------------------------------ чистые --

    /** Якорь прокрутки: в какой странице верх окна и на какой доле её высоты. */
    function anchorOf(blocks, scrollTop) {
        var hit = null;
        for (var i = 0; i < blocks.length; i++) {
            if (blocks[i].top <= scrollTop + 1) hit = blocks[i]; else break;
        }
        if (!hit) return blocks.length ? { page: blocks[0].page, frac: 0 } : null;
        var frac = hit.height > 0 ? (scrollTop - hit.top) / hit.height : 0;
        return { page: hit.page, frac: Math.max(0, Math.min(1, frac)) };
    }

    /** Куда прокрутить панель, чтобы её верх встал на тот же якорь; null — такой страницы нет. */
    function targetTop(blocks, anchor) {
        if (!anchor) return null;
        for (var i = 0; i < blocks.length; i++) {
            if (blocks[i].page === anchor.page) return blocks[i].top + anchor.frac * blocks[i].height;
        }
        return null;
    }

    function normText(value) {
        return String(value == null ? '' : value).toLowerCase().replace(/ё/g, 'е')
            .replace(/\s+/g, ' ').replace(/\s*([.,\-\/×x])\s*/g, '$1').trim();
    }

    function sameValue(field, a, b) {
        if (field === 'qty' || field === 'unit_price' || field === 'total_price') {
            var na = a === '' || a == null ? null : Number(a);
            var nb = b === '' || b == null ? null : Number(b);
            if (na === null || nb === null || isNaN(na) || isNaN(nb)) return na === nb;
            return Math.abs(na - nb) <= 1e-6 * Math.max(1, Math.abs(na), Math.abs(nb));
        }
        if (field === 'unit') return normText(a).replace(/\.$/, '') === normText(b).replace(/\.$/, '');
        if (field === 'code_doc') return normText(a).replace(/\s/g, '') === normText(b).replace(/\s/g, '');
        return normText(a) === normText(b);
    }

    function rowKey(row, index) {
        if (row && typeof row.pos_path === 'string' && row.pos_path) return row.pos_path;
        if (row && typeof row.pos === 'number') return String(row.pos);
        return '#' + (index + 1);
    }

    function keyCompare(a, b) {
        var pa = a.split('.'), pb = b.split('.');
        for (var i = 0; i < Math.max(pa.length, pb.length); i++) {
            var x = pa[i], y = pb[i];
            if (x === undefined) return -1;
            if (y === undefined) return 1;
            var nx = /^\d+$/.test(x) ? Number(x) : NaN, ny = /^\d+$/.test(y) ? Number(y) : NaN;
            if (!isNaN(nx) && !isNaN(ny) && nx !== ny) return nx - ny;
            if (isNaN(nx) || isNaN(ny)) { if (x !== y) return x < y ? -1 : 1; }
        }
        return 0;
    }

    function keyed(rows) {
        var out = {}, order = [], seen = {};
        (rows || []).forEach(function (row, i) {
            var key = rowKey(row, i);
            seen[key] = (seen[key] || 0) + 1;
            if (seen[key] > 1) key += ' (' + seen[key] + ')';
            out[key] = row;
            order.push(key);
        });
        return { map: out, order: order };
    }

    /** Сверка двух таблиц позиций по номеру позиции. */
    function diffRows(rowsA, rowsB) {
        var a = keyed(rowsA), b = keyed(rowsB);
        var keys = a.order.slice();
        b.order.forEach(function (k) { if (!(k in a.map)) keys.push(k); });
        keys.sort(function (x, y) {
            var hx = x.charAt(0) === '#', hy = y.charAt(0) === '#';
            if (hx !== hy) return hx ? 1 : -1;
            return keyCompare(x, y);
        });
        var counts = { same: 0, diff: 0, only_a: 0, only_b: 0 };
        var items = keys.map(function (key) {
            var ra = a.map[key], rb = b.map[key];
            var item = { key: key, a: ra || null, b: rb || null, fields: [] };
            if (!ra) item.status = 'only_b';
            else if (!rb) item.status = 'only_a';
            else {
                FIELDS.forEach(function (f) { if (!sameValue(f[0], ra[f[0]], rb[f[0]])) item.fields.push(f[0]); });
                item.status = item.fields.length ? 'diff' : 'same';
            }
            counts[item.status]++;
            return item;
        });
        return { items: items, counts: counts };
    }

    /** Номер строки внутри страницы для каждой строки трассировки шаблона. */
    function traceLineIndex(trace) {
        var perPage = {};
        return (trace || []).map(function (t) {
            var p = Number(t.page) || 0;
            perPage[p] = perPage[p] === undefined ? 0 : perPage[p] + 1;
            return perPage[p];
        });
    }

    window.PRX447 = {
        anchorOf: anchorOf, targetTop: targetTop, diffRows: diffRows, rowKey: rowKey,
        sameValue: sameValue, traceLineIndex: traceLineIndex, keyCompare: keyCompare
    };

    // -------------------------------------------------------------- DOM --

    var dataNode = document.getElementById('prx447-data');
    if (!dataNode) return;
    var DATA;
    try { DATA = JSON.parse(dataNode.textContent || '{}'); } catch (e) { return; }
    var RUN = Number(DATA.run_id) || 0;
    var STAGES = Array.isArray(DATA.stages) ? DATA.stages : [];
    var PAGES = Array.isArray(DATA.pages) ? DATA.pages : [];
    var stageById = {};
    STAGES.forEach(function (s) { stageById[s.id] = s; });
    var cache = {};
    var STORE = 'prx447:' + RUN;

    function el(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function load(stageId) {
        if (!cache[stageId]) {
            cache[stageId] = fetch('/prx447_specbench/stage_data/' + stageId, { cache: 'no-store', headers: { Accept: 'application/json' } })
                .then(function (r) {
                    return r.json().then(function (body) {
                        if (!r.ok) throw new Error((body && body.error && body.error.message) || 'Не удалось загрузить этап');
                        return body;
                    });
                });
            cache[stageId].catch(function () { delete cache[stageId]; });
        }
        return cache[stageId];
    }

    function readyStages(kinds) {
        return STAGES.filter(function (s) { return s.status === 'done' && kinds.indexOf(s.kind) >= 0; });
    }

    function stageTitle(s) {
        return '#' + s.id + ' · ' + s.label;
    }

    // ----------------------------------------------------------- панели --

    var panesNode = document.querySelector('[data-prx447-panes]');
    var syncBox = document.querySelector('[data-prx447-sync]');
    var wrapBox = document.querySelector('[data-prx447-wrap]');
    var panes = [];
    var state = restore();

    function restore() {
        var saved = null;
        try { saved = JSON.parse(window.localStorage.getItem(STORE) || 'null'); } catch (e) { saved = null; }
        var ocr = readyStages(['ocr']), rows = readyStages(['template', 'llm']);
        var defaults = [{ view: 'pdf' }];
        if (ocr.length) defaults.push({ view: 'stage:' + ocr[ocr.length - 1].id });
        if (rows.length) defaults.push({ view: 'stage:' + rows[rows.length - 1].id });
        if (ocr.length > 1 && defaults.length < 3) defaults.push({ view: 'stage:' + ocr[ocr.length - 2].id });
        while (defaults.length < 2) defaults.push({ view: 'pdf' });
        var st = saved && Array.isArray(saved.views) ? saved : { count: Math.min(3, Math.max(2, defaults.length)), views: defaults, sync: true, wrap: false };
        st.count = [2, 3, 4].indexOf(st.count) >= 0 ? st.count : 3;
        st.views = st.views.map(function (v) { return valid(v) ? v : { view: 'pdf' }; });
        while (st.views.length < 4) st.views.push(defaults[st.views.length] || { view: 'pdf' });
        return st;
    }

    function valid(v) {
        if (!v || typeof v.view !== 'string') return false;
        if (v.view === 'pdf') return true;
        var m = /^stage:(\d+)$/.exec(v.view);
        return !!(m && stageById[m[1]] && stageById[m[1]].status === 'done' && MODES[stageById[m[1]].kind]);
    }

    function save() {
        try { window.localStorage.setItem(STORE, JSON.stringify(state)); } catch (e) { /* приватный режим */ }
    }

    function buildPanes() {
        if (!panesNode) return;
        panesNode.textContent = '';
        panesNode.className = 'mt-3 grid gap-3 md:grid-cols-2' + (state.count === 3 ? ' xl:grid-cols-3' : state.count === 4 ? ' xl:grid-cols-4' : '');
        panes = [];
        for (var i = 0; i < state.count; i++) panes.push(makePane(i));
        document.querySelectorAll('[data-prx447-count]').forEach(function (b) {
            var on = Number(b.getAttribute('data-prx447-count')) === state.count;
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.classList.toggle('font-semibold', on);
        });
    }

    function makePane(index) {
        var box = el('div', 'flex min-w-0 flex-col rounded-xl border border-gray-200 dark:border-gray-700');
        var bar = el('div', 'flex flex-wrap items-center gap-2 border-b border-gray-200 p-2 dark:border-gray-700');
        var pick = el('select', 'prx-input min-w-0 flex-1 text-sm');
        pick.setAttribute('aria-label', 'Что показать в панели ' + (index + 1));
        pick.appendChild(new Option('Страницы PDF (картинки)', 'pdf'));
        STAGES.forEach(function (s) {
            if (s.status === 'done' && MODES[s.kind]) pick.appendChild(new Option(KIND_RU[s.kind] + ' ' + stageTitle(s), 'stage:' + s.id));
        });
        var mode = el('select', 'prx-input text-sm');
        mode.setAttribute('aria-label', 'Вид');
        var scroll = el('div', 'relative h-[72vh] overflow-auto p-2 text-xs');
        scroll.setAttribute('data-prx447-scroll', String(index));
        var pane = { index: index, box: box, pick: pick, mode: mode, scroll: scroll, stage: null, blocks: [] };
        bar.appendChild(pick);
        bar.appendChild(mode);
        box.appendChild(bar);
        box.appendChild(scroll);
        panesNode.appendChild(box);
        pick.value = state.views[index].view;
        pick.addEventListener('change', function () { state.views[index] = { view: pick.value }; save(); render(pane); });
        mode.addEventListener('change', function () { state.views[index].mode = mode.value; save(); render(pane); });
        scroll.addEventListener('scroll', function () { onScroll(pane); }, { passive: true });
        render(pane);
        return pane;
    }

    function fillModes(pane, kind) {
        pane.mode.textContent = '';
        var list = MODES[kind] || [];
        list.forEach(function (m) { pane.mode.appendChild(new Option(m[1], m[0])); });
        pane.mode.hidden = list.length < 2;
        var want = state.views[pane.index].mode;
        pane.mode.value = list.some(function (m) { return m[0] === want; }) ? want : (list[0] ? list[0][0] : '');
        return pane.mode.value;
    }

    function render(pane) {
        var view = state.views[pane.index].view;
        pane.scroll.textContent = '';
        pane.stage = null;
        pane.scroll.classList.toggle('font-mono', view !== 'pdf');
        if (view === 'pdf') {
            fillModes(pane, 'pdf');
            renderPdf(pane);
            return;
        }
        var stage = stageById[view.slice(6)];
        pane.stage = stage;
        var mode = fillModes(pane, stage.kind);
        pane.scroll.appendChild(el('p', 'prx-hint p-2', 'Загрузка…'));
        load(stage.id).then(function (body) {
            if (state.views[pane.index].view !== view) return;
            pane.scroll.textContent = '';
            if (stage.kind === 'ocr') renderOcr(pane, stage, body);
            else if (stage.kind === 'template') { renderTemplate(pane, stage, body, mode); if (stage.source_stage_id) load(stage.source_stage_id).catch(function () {}); }
            else renderLlm(pane, stage, body, mode);
            measure(pane);
        }).catch(function (err) {
            pane.scroll.textContent = '';
            pane.scroll.appendChild(el('p', 'prx-flash prx-flash-err', err.message));
        });
    }

    function section(pane, page, title, meta) {
        var sec = el('section', 'mb-3');
        sec.setAttribute('data-page', String(page));
        var head = el('div', 'mb-1 flex flex-wrap items-baseline gap-2 border-b border-gray-200 pb-0.5 font-sans dark:border-gray-700');
        head.appendChild(el('span', 'text-xs font-semibold text-gray-700 dark:text-gray-200', title));
        if (meta) head.appendChild(el('span', 'prx-hint', meta));
        sec.appendChild(head);
        pane.scroll.appendChild(sec);
        return sec;
    }

    function pageTitle(page) {
        return Number(page) > 0 ? 'Страница ' + page : 'Весь документ (без разбивки на страницы)';
    }

    function renderPdf(pane) {
        if (!PAGES.length) {
            pane.scroll.appendChild(el('p', 'prx-hint p-2', 'Картинки страниц ещё не готовы (этап «Страницы»).'));
            return;
        }
        PAGES.forEach(function (p) {
            var sec = section(pane, p.page, pageTitle(p.page), p.width + '×' + p.height + ' px');
            var wrap = el('div', 'relative');
            wrap.style.aspectRatio = p.width + ' / ' + p.height;
            var img = el('img', 'block h-auto w-full rounded border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-100');
            img.loading = 'lazy';
            img.alt = 'Страница ' + p.page;
            img.width = p.width;
            img.height = p.height;
            img.src = '/prx447_specbench/page/' + RUN + '?n=' + p.page;
            img.addEventListener('load', function () { measure(pane); });
            wrap.appendChild(img);
            var overlay = el('div', 'pointer-events-none absolute inset-0');
            overlay.setAttribute('data-prx447-overlay', String(p.page));
            wrap.appendChild(overlay);
            sec.appendChild(wrap);
        });
        measure(pane);
    }

    function lineNode(text, cls) {
        var line = el('div', 'flex gap-2 rounded-sm px-1 ' + (cls || ''));
        var body = el('span', state.wrap ? 'whitespace-pre-wrap break-all' : 'whitespace-pre', text === '' ? ' ' : text);
        line.appendChild(body);
        return line;
    }

    function gutter(line, n) {
        line.insertBefore(el('span', 'w-8 shrink-0 select-none text-right tabular-nums text-gray-400 dark:text-gray-500', n), line.firstChild);
    }

    function renderOcr(pane, stage, body) {
        var top = el('div', 'mb-2 font-sans');
        top.setAttribute('data-prelude', '');
        top.appendChild(el('span', 'prx-count mr-1', PROVIDER_RU[body.provider] || body.provider || body.engine || ''));
        top.appendChild(el('span', 'prx-count mr-1', 'символов ' + (body.chars || 0)));
        (body.warnings || []).forEach(function (w) { top.appendChild(el('span', 'prx-badge prx-badge-wait mr-1', w)); });
        pane.scroll.appendChild(top);
        (body.pages || []).forEach(function (p) {
            var meta = [];
            if (p.words !== undefined) meta.push('слов ' + p.words);
            if (p.mean_conf !== undefined && p.mean_conf !== null) meta.push('уверенность ' + p.mean_conf + '%');
            if (!(p.lines || []).some(function (l) { return l.bbox; })) meta.push('без координат');
            var sec = section(pane, p.page, pageTitle(p.page), meta.join(' · '));
            (p.lines || []).forEach(function (l, i) {
                var conf = typeof l.conf === 'number' && l.conf < 60 ? ' text-rose-700 dark:text-rose-300' : '';
                var line = lineNode(l.text, 'cursor-default hover:bg-gray-100 dark:hover:bg-gray-800' + conf);
                gutter(line, i + 1);
                line.setAttribute('data-hl', 'ocr');
                line.setAttribute('data-src', String(stage.id));
                line.setAttribute('data-p', String(p.page));
                line.setAttribute('data-line', String(i));
                if (l.bbox) line.setAttribute('data-bbox', l.bbox.join(','));
                if (typeof l.conf === 'number') line.title = 'Уверенность OCR: ' + l.conf + '%';
                sec.appendChild(line);
            });
        });
    }

    function renderTemplate(pane, stage, body, mode) {
        var top = el('div', 'mb-2 space-y-1 font-sans');
        top.setAttribute('data-prelude', '');
        var t = body.template || {};
        var line1 = el('div');
        var how = { forced: 'шаблон: ', fallback: 'якоря не найдены, взят: ' }[t.how] || 'авто: ';
        line1.appendChild(el('span', 'prx-count mr-1', how + (t.id || 'не определён')));
        if (body.source_kind === 'llm') line1.appendChild(el('span', 'prx-badge prx-badge-info mr-1', 'поверх ответа LLM: правила шаблона без поиска шапки'));
        line1.appendChild(el('span', 'prx-count mr-1', 'позиций ' + (body.rows || []).length));
        if (body.header) line1.appendChild(el('span', 'prx-count mr-1', 'шапка: стр. ' + body.header.page + ', строка ' + (body.header.line + 1)));
        if (body.error) line1.appendChild(el('span', 'prx-badge prx-badge-err mr-1', body.error));
        if (body.math && body.math.summary) line1.appendChild(el('span', 'prx-badge prx-badge-info mr-1', body.math.summary));
        top.appendChild(line1);
        if (body.header && body.header.mapping) {
            var map = el('div', 'prx-hint');
            map.textContent = 'Графы шапки → поля: ' + Object.keys(body.header.mapping).map(function (k) {
                var cell = (body.header.cells || [])[body.header.mapping[k]];
                return k + ' ← «' + (cell === undefined ? '?' : cell) + '»';
            }).join('; ');
            top.appendChild(map);
        }
        (body.detection || []).forEach(function (d) {
            var row = el('div', 'prx-hint');
            row.textContent = (d.chosen ? '✓ ' : '· ') + d.template_id + ': якорей ' + d.hits.length + ' из ' + d.anchors + ' (нужно ' + d.need + ')' + (d.hits.length ? ' — ' + d.hits.join(', ') : '');
            top.appendChild(row);
        });
        if (body.candidates && body.candidates.length > 1) {
            top.appendChild(el('div', 'prx-hint', 'Кандидаты в шапку: ' + body.candidates.map(function (c) {
                return 'строка ' + (c.line + 1) + ' (совпадений ' + c.hits + ')';
            }).join(', ')));
        }
        if (mode === 'trace') {
            var legend = el('div', 'flex flex-wrap gap-1 pt-1');
            Object.keys(KIND).forEach(function (k) { legend.appendChild(el('span', 'rounded-sm px-1 ' + KIND[k][1], KIND[k][0])); });
            top.appendChild(legend);
        }
        pane.scroll.appendChild(top);

        if (mode === 'rows') { rowsByPage(pane, body.rows || [], stage, body.trace || []); return; }
        var idx = traceLineIndex(body.trace);
        var sec = null, cur = null;
        (body.trace || []).forEach(function (item, n) {
            if (sec === null || Number(item.page) !== cur) {
                cur = Number(item.page);
                sec = section(pane, cur, pageTitle(cur));
            }
            var kind = KIND[item.kind] || KIND.unparsed;
            var line = lineNode(item.text, kind[1]);
            gutter(line, idx[n] + 1);
            var tag = el('span', 'w-24 shrink-0 select-none font-sans text-gray-500 dark:text-gray-400', kind[0] + (item.row !== undefined ? ' ' + (item.row + 1) : ''));
            line.insertBefore(tag, line.children[1]);
            if (item.cells) line.title = 'Ячейки: ' + item.cells.map(function (c) { return '«' + c + '»'; }).join(' | ');
            line.setAttribute('data-hl', 'trace');
            line.setAttribute('data-src', String(stage.source_stage_id || ''));
            line.setAttribute('data-p', String(cur));
            line.setAttribute('data-line', String(idx[n]));
            if (item.row !== undefined) line.setAttribute('data-row', String(item.row));
            sec.appendChild(line);
        });
    }

    function rowsByPage(pane, rows, stage, trace) {
        var idx = traceLineIndex(trace);
        var groups = {}, order = [];
        rows.forEach(function (r, n) {
            var p = Number(r.page) || 0;
            if (!groups[p]) { groups[p] = []; order.push(p); }
            groups[p].push([r, n]);
        });
        order.sort(function (a, b) { return a - b; });
        if (!order.length) pane.scroll.appendChild(el('p', 'prx-hint p-2', 'Позиций нет.'));
        order.forEach(function (p) {
            var sec = section(pane, p, pageTitle(p), 'позиций ' + groups[p].length);
            var table = el('table', 'w-full border-collapse font-sans');
            var head = el('tr', 'text-left text-gray-500 dark:text-gray-400');
            ['Поз.'].concat(FIELDS.map(function (f) { return f[1]; }), ['Раздел', 'Флаги']).forEach(function (h) { head.appendChild(el('th', 'px-1 font-semibold', h)); });
            table.appendChild(head);
            groups[p].forEach(function (pair) {
                var r = pair[0];
                var flags = (r.flags || []).map(function (f) { return typeof f === 'string' ? f : f.type || ''; }).filter(Boolean);
                var tr = el('tr', 'border-t border-gray-100 align-top hover:bg-gray-100 dark:border-gray-800 dark:hover:bg-gray-800' + (flags.length ? ' bg-rose-50 dark:bg-rose-950/40' : ''));
                tr.appendChild(el('td', 'px-1 font-mono tabular-nums', r.pos_path || (r.pos == null ? '' : r.pos)));
                FIELDS.forEach(function (f) { tr.appendChild(el('td', 'px-1' + (f[0] === 'raw_name' ? ' min-w-[12rem]' : ' whitespace-nowrap'), r[f[0]] == null ? '' : r[f[0]])); });
                tr.appendChild(el('td', 'px-1 text-gray-500 dark:text-gray-400', r.section || ''));
                tr.appendChild(el('td', 'px-1 text-rose-700 dark:text-rose-300', flags.join(', ')));
                if (Array.isArray(r.lines) && r.lines.length && stage.kind === 'template') {
                    tr.setAttribute('data-hl', 'rowlines');
                    tr.setAttribute('data-src', String(stage.source_stage_id || ''));
                    tr.setAttribute('data-refs', r.lines.map(function (g) {
                        var t = trace[g];
                        return t ? t.page + ':' + idx[g] : '';
                    }).filter(Boolean).join(','));
                }
                table.appendChild(tr);
            });
            sec.appendChild(table);
        });
    }

    function renderLlm(pane, stage, body, mode) {
        var top = el('div', 'mb-2 font-sans');
        top.setAttribute('data-prelude', '');
        top.appendChild(el('span', 'prx-count mr-1', body.mode + ' · ' + (body.model || 'модель')));
        top.appendChild(el('span', 'prx-count mr-1', 'позиций ' + (body.rows || []).length));
        if (body.failed_pages) top.appendChild(el('span', 'prx-badge prx-badge-err mr-1', 'страниц с ошибкой ' + body.failed_pages));
        if (body.math && body.math.summary) top.appendChild(el('span', 'prx-badge prx-badge-info mr-1', body.math.summary));
        (body.warnings || []).forEach(function (w) { top.appendChild(el('span', 'prx-badge prx-badge-wait mr-1', w)); });
        pane.scroll.appendChild(top);
        if (mode === 'rows') { rowsByPage(pane, body.rows || [], stage, []); return; }
        (body.pages || []).forEach(function (p) {
            var meta = [];
            if (p.duration_ms !== undefined) meta.push((p.duration_ms / 1000).toFixed(1) + ' с');
            if (p.usage && p.usage.total_tokens) meta.push('токенов ' + p.usage.total_tokens);
            if (p.error) meta.push('ошибка: ' + p.error);
            var sec = section(pane, p.page, pageTitle(p.page), meta.join(' · '));
            var text = mode === 'raw' ? (p.raw || '(пустой ответ)') : (p.prompt ? 'SYSTEM:\n' + p.prompt.system + '\n\nUSER' + (p.prompt.image ? ' (+ картинка ' + p.prompt.image + ')' : '') + ':\n' + p.prompt.user : '');
            var pre = el('pre', (state.wrap || mode === 'prompt' ? 'whitespace-pre-wrap break-words' : 'whitespace-pre') + ' rounded bg-gray-50 p-2 dark:bg-gray-900', text);
            sec.appendChild(pre);
        });
    }

    // ----------------------------------------------- синхронная прокрутка --

    function measure(pane) {
        var blocks = [];
        var prelude = pane.scroll.querySelector('[data-prelude]');
        var first = pane.scroll.querySelector('section[data-page]');
        blocks.push({ page: 'top', top: 0, height: first ? first.offsetTop : (prelude ? prelude.offsetHeight : 0) });
        pane.scroll.querySelectorAll('section[data-page]').forEach(function (sec) {
            blocks.push({ page: sec.getAttribute('data-page'), top: sec.offsetTop, height: sec.offsetHeight });
        });
        pane.blocks = blocks;
    }

    var syncing = null;
    function onScroll(pane) {
        if (syncing === pane) return;
        if (syncing !== null) return;
        if (!state.sync) return;
        measure(pane);
        var anchor = anchorOf(pane.blocks, pane.scroll.scrollTop);
        var ratio = pane.scroll.scrollHeight > pane.scroll.clientHeight ? pane.scroll.scrollTop / (pane.scroll.scrollHeight - pane.scroll.clientHeight) : 0;
        panes.forEach(function (other) {
            if (other === pane) return;
            measure(other);
            var top = targetTop(other.blocks, anchor);
            if (top === null) top = ratio * Math.max(0, other.scroll.scrollHeight - other.scroll.clientHeight);
            if (Math.abs(other.scroll.scrollTop - top) < 1) return;
            syncing = other;
            other.scroll.scrollTop = top;
        });
        window.requestAnimationFrame(function () { window.requestAnimationFrame(function () { syncing = null; }); });
    }

    // --------------------------------------------------------- подсветка --

    var lit = [];
    function clearHl() {
        lit.forEach(function (node) {
            if (node.getAttribute('data-prx447-box') !== null) node.remove();
            else HL.split(' ').forEach(function (c) { node.classList.remove(c); });
        });
        lit = [];
    }

    function mark(node) {
        HL.split(' ').forEach(function (c) { node.classList.add(c); });
        lit.push(node);
    }

    function box(page, bbox) {
        document.querySelectorAll('[data-prx447-overlay="' + page + '"]').forEach(function (overlay) {
            var b = el('div', 'absolute rounded-sm border-2 border-blue-500 bg-blue-500/10');
            b.setAttribute('data-prx447-box', '');
            b.style.left = (bbox[0] * 100) + '%';
            b.style.top = (bbox[1] * 100) + '%';
            b.style.width = ((bbox[2] - bbox[0]) * 100) + '%';
            b.style.height = ((bbox[3] - bbox[1]) * 100) + '%';
            overlay.appendChild(b);
            lit.push(b);
        });
    }

    /** Подсветить строки (page:line) этапа OCR src во всех панелях + рамки на картинках. */
    function highlight(src, refs) {
        refs.forEach(function (ref) {
            document.querySelectorAll('[data-hl="ocr"][data-src="' + src + '"][data-p="' + ref[0] + '"][data-line="' + ref[1] + '"],'
                + '[data-hl="trace"][data-src="' + src + '"][data-p="' + ref[0] + '"][data-line="' + ref[1] + '"]').forEach(mark);
        });
        var withBox = function (body) {
            refs.forEach(function (ref) {
                var page = (body.pages || []).filter(function (p) { return String(p.page) === String(ref[0]); })[0];
                var line = page && page.lines ? page.lines[Number(ref[1])] : null;
                if (line && line.bbox) box(ref[0], line.bbox);
            });
        };
        if (src && cache[src]) cache[src].then(withBox).catch(function () {});
    }

    function onOver(event) {
        var node = event.target && event.target.closest ? event.target.closest('[data-hl]') : null;
        clearHl();
        if (!node) return;
        var src = node.getAttribute('data-src');
        var kind = node.getAttribute('data-hl');
        if (kind === 'rowlines') {
            mark(node);
            highlight(src, (node.getAttribute('data-refs') || '').split(',').filter(Boolean).map(function (r) { return r.split(':'); }));
            return;
        }
        highlight(src, [[node.getAttribute('data-p'), node.getAttribute('data-line')]]);
        if (kind === 'ocr' && node.getAttribute('data-bbox') && !cache[src]) {
            box(node.getAttribute('data-p'), node.getAttribute('data-bbox').split(',').map(Number));
        }
    }

    if (panesNode) {
        panesNode.addEventListener('mouseover', onOver);
        panesNode.addEventListener('mouseleave', clearHl);
    }

    document.querySelectorAll('[data-prx447-count]').forEach(function (b) {
        b.addEventListener('click', function () { state.count = Number(b.getAttribute('data-prx447-count')); save(); buildPanes(); });
    });
    if (syncBox) {
        syncBox.checked = state.sync !== false;
        syncBox.addEventListener('change', function () { state.sync = syncBox.checked; save(); });
    }
    if (wrapBox) {
        wrapBox.checked = !!state.wrap;
        wrapBox.addEventListener('change', function () { state.wrap = wrapBox.checked; save(); panes.forEach(render); });
    }
    buildPanes();

    // ------------------------------------------------------ сверка строк --

    var diffA = document.querySelector('[data-prx447-diff="a"]');
    var diffB = document.querySelector('[data-prx447-diff="b"]');
    var diffOut = document.querySelector('[data-prx447-diff-out]');
    var rowStages = readyStages(['template', 'llm']);
    if (diffA && diffB && diffOut && rowStages.length >= 2) {
        rowStages.forEach(function (s) {
            diffA.appendChild(new Option(stageTitle(s), String(s.id)));
            diffB.appendChild(new Option(stageTitle(s), String(s.id)));
        });
        var tpl = rowStages.filter(function (s) { return s.kind === 'template'; });
        var llm = rowStages.filter(function (s) { return s.kind === 'llm'; });
        diffA.value = String((tpl.length ? tpl[tpl.length - 1] : rowStages[rowStages.length - 2]).id);
        diffB.value = String((llm.length ? llm[llm.length - 1] : rowStages[rowStages.length - 1]).id);
        if (diffA.value === diffB.value) diffB.value = String(rowStages[rowStages.length - 1].id === Number(diffA.value) ? rowStages[0].id : rowStages[rowStages.length - 1].id);
        var runDiff = function () {
            diffOut.textContent = '';
            diffOut.appendChild(el('p', 'prx-hint', 'Загрузка…'));
            Promise.all([load(diffA.value), load(diffB.value)]).then(function (both) {
                renderDiff(diffRows(both[0].rows || [], both[1].rows || []));
            }).catch(function (err) {
                diffOut.textContent = '';
                diffOut.appendChild(el('p', 'prx-flash prx-flash-err', err.message));
            });
        };
        diffA.addEventListener('change', runDiff);
        diffB.addEventListener('change', runDiff);
        runDiff();
    } else if (diffA && diffB) {
        diffA.disabled = true;
        diffB.disabled = true;
    }

    function renderDiff(result) {
        diffOut.textContent = '';
        var c = result.counts;
        var head = el('div', 'mb-2 flex flex-wrap gap-1');
        head.appendChild(el('span', 'prx-badge prx-badge-ok', 'совпало ' + c.same));
        head.appendChild(el('span', 'prx-badge prx-badge-wait', 'расходится ' + c.diff));
        head.appendChild(el('span', 'prx-badge prx-badge-err', 'только в A ' + c.only_a));
        head.appendChild(el('span', 'prx-badge prx-badge-err', 'только в B ' + c.only_b));
        diffOut.appendChild(head);
        var table = el('table', 'prx-table w-full text-xs');
        var tr = el('tr');
        ['Поз.', ''].concat(FIELDS.map(function (f) { return f[1]; })).forEach(function (h) { tr.appendChild(el('th', 'text-left', h)); });
        var thead = el('thead');
        thead.appendChild(tr);
        table.appendChild(thead);
        var tbody = el('tbody');
        result.items.forEach(function (item) {
            var row = el('tr', 'align-top' + (item.status === 'only_a' || item.status === 'only_b' ? ' border-l-4 border-rose-500' : item.status === 'diff' ? ' border-l-4 border-amber-500' : ''));
            row.appendChild(el('td', 'font-mono tabular-nums', item.key));
            row.appendChild(el('td', 'whitespace-nowrap text-gray-500 dark:text-gray-400', item.status === 'only_a' ? 'только A' : item.status === 'only_b' ? 'только B' : item.status === 'diff' ? 'A / B' : ''));
            FIELDS.forEach(function (f) {
                var td = el('td', item.fields.indexOf(f[0]) >= 0 ? 'bg-amber-50 dark:bg-amber-950/40' : '');
                var a = item.a ? item.a[f[0]] : null, b = item.b ? item.b[f[0]] : null;
                td.appendChild(el('div', '', a == null ? '' : a));
                if (item.status === 'diff' && item.fields.indexOf(f[0]) >= 0) td.appendChild(el('div', 'text-gray-500 dark:text-gray-400', b == null ? '—' : b));
                if (item.status === 'only_b') td.firstChild.textContent = b == null ? '' : b;
                row.appendChild(td);
            });
            tbody.appendChild(row);
        });
        table.appendChild(tbody);
        diffOut.appendChild(table);
    }

    // ----------------------------------------------------------- формы --

    var engines = document.querySelectorAll('[data-prx447-engine]');
    var tess = document.querySelector('[data-prx447-tesseract]');
    function toggleTess() {
        if (!tess) return;
        var on = false;
        engines.forEach(function (r) { if (r.checked && r.value === 'tesseract') on = true; });
        tess.hidden = !on;
        tess.querySelectorAll('select').forEach(function (s) { s.disabled = !on; });
    }
    engines.forEach(function (r) { r.addEventListener('change', toggleTess); });
    toggleTess();

    var copy = document.querySelector('[data-prx447-template-copy]');
    var pick = document.querySelector('[data-prx447-template-pick]');
    var draft = document.querySelector('[data-prx447-template-json]');
    if (copy && draft) {
        copy.addEventListener('click', function () {
            var list = Array.isArray(DATA.templates) ? DATA.templates : [];
            var want = pick && pick.value ? pick.value : (list[0] ? list[0].template_id : '');
            var tplData = list.filter(function (t) { return t.template_id === want; })[0];
            if (!tplData) return;
            draft.value = JSON.stringify(tplData, null, 2);
            draft.focus();
        });
    }

    // ------------------------------------------- опрос статусов этапов --

    var pending = STAGES.some(function (s) { return s.status === 'queued' || s.status === 'running'; });
    var pollNote = document.querySelector('[data-prx447-poll]');
    function poll() {
        fetch('/prx447_specbench/stages/' + RUN, { cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (body) {
                if (!body || !Array.isArray(body.stages)) { window.setTimeout(poll, 10000); return; }
                var changed = body.stages.length !== STAGES.length || body.stages.some(function (s) {
                    return !stageById[s.id] || stageById[s.id].status !== s.status;
                });
                if (changed) { window.location.reload(); return; }
                window.setTimeout(poll, 3000);
            })
            .catch(function () { window.setTimeout(poll, 10000); });
    }
    if (pending && RUN) {
        if (pollNote) pollNote.hidden = false;
        window.setTimeout(poll, 3000);
    }
})();
