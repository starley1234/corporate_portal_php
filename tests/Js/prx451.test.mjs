import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import YAML from 'yaml';
const root = new URL('../../', import.meta.url);
const load = path => readFileSync(new URL(path, root), 'utf8');
const module = 'application/modules/prx451_data_detection/';
const script = load(module + 'views/prx451/script.php').split('<script>')[1].split('</script>')[0];
const form = (extra = '') => `<form id="prx451-form-el" data-max-bytes="1024"><input type="file" id="prx451-file"><p id="prx451-file-error" hidden></p><button type="submit">Go</button></form>${extra}`;

test('submit is single-flight and restorable after back navigation', () => {
    const dom = new JSDOM(form(), {runScripts: 'outside-only'});
    const w = dom.window; const calls = [];
    w.PRX = {run: (button, on) => { button.disabled = on; calls.push(on); }};
    w.eval(script);
    const el = w.document.querySelector('form');
    const submit = () => { const e = new w.Event('submit', {cancelable: true}); el.dispatchEvent(e); return e; };
    assert.equal(submit().defaultPrevented, false);
    assert.equal(submit().defaultPrevented, true);
    assert.deepEqual(calls, [true]);
    w.dispatchEvent(new w.Event('pageshow'));
    assert.equal(el.querySelector('button').disabled, false);
    assert.equal(submit().defaultPrevented, false);
    dom.window.close();
});

test('oversized and empty files are flagged before upload', () => {
    const dom = new JSDOM(form(), {runScripts: 'outside-only'});
    const w = dom.window;
    w.eval(script);
    const input = w.document.getElementById('prx451-file');
    const error = w.document.getElementById('prx451-file-error');
    const pick = file => { Object.defineProperty(input, 'files', {value: [file], configurable: true}); input.dispatchEvent(new w.Event('change')); };
    pick(new w.File(['x'.repeat(2048)], 'big.txt'));
    assert.equal(error.hidden, false);
    assert.match(error.textContent, /больше 1 КиБ/);
    assert.equal(input.getAttribute('aria-invalid'), 'true');
    pick(new w.File([''], 'empty.txt'));
    assert.match(error.textContent, /пуст/);
    pick(new w.File(['ok'], 'ok.txt'));
    assert.equal(error.hidden, true);
    assert.equal(input.validationMessage, '');
    dom.window.close();
});

test('JSON download is a browser blob, never a stored portal artifact', () => {
    const dom = new JSDOM(form('<pre id="prx451-json">{"found_count":0}</pre><button id="prx451-download"></button>'), {runScripts: 'outside-only'});
    const w = dom.window; let blob; let name;
    w.URL.createObjectURL = value => { blob = value; return 'blob:x'; };
    w.URL.revokeObjectURL = () => {};
    w.HTMLAnchorElement.prototype.click = function () { name = this.download; };
    w.eval(script);
    w.document.getElementById('prx451-download').click();
    assert.equal(blob.type, 'application/json;charset=utf-8');
    assert.equal(name, 'data-detection.json');
    dom.window.close();
});

test('OpenAPI documents every finding type and every error code of the module', () => {
    const doc = YAML.parse(load('openapi/prx451.yaml'));
    const op = doc.paths['/api/v1/data-detection/analyze'].post;
    assert.match(doc.components.securitySchemes.ApiKey.description, /prx451\.analyze/);
    assert.ok(op.requestBody.content['application/json'] && op.requestBody.content['multipart/form-data']);
    const detail = doc.components.schemas.Detail;
    assert.deepEqual(detail.required, ['type', 'category', 'start_index', 'end_index', 'original_value', 'score', 'rule', 'line']);

    const rules = JSON.parse(load(module + 'rules/recognizers.json')).rules;
    const config = load(module + 'config/prx451_data_detection.php');
    const types = new Set([...rules.map(r => r.type), ...[...config.matchAll(/'type'\s*=>\s*'([a-z_]+)'/g)].map(m => m[1]), 'domain']);
    for (const type of types) assert.match(detail.properties.type.description, new RegExp(`\\b${type}\\b`), type);
    assert.deepEqual(doc.components.schemas.Category.enum, ['credentials', 'tokens', 'api_keys', 'personal_data', 'financial', 'network']);

    const dir = module + 'classes/';
    const sources = ['Service/Prx451/', 'Controller/Prx451/'].flatMap(sub => readdirSync(new URL(dir + sub, root)).map(f => load(dir + sub + f)));
    const codes = new Set(sources.flatMap(src => [...src.matchAll(/Prx451_Error\('([a-z_]+)', (\d+)/g)].map(m => `${m[2]}:${m[1]}`)));
    assert.ok(codes.size >= 15);
    for (const pair of codes) {
        const [status, code] = pair.split(':');
        assert.ok(op.responses[status], `status ${status}`);
        assert.match(op.responses[status].description, new RegExp(`\\b${code}\\b`), pair);
    }
});
