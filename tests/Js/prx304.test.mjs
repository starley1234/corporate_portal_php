import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import YAML from 'yaml';

const root = new URL('../../', import.meta.url);
const load = path => readFileSync(new URL(path, root), 'utf8');
const script = load('public_html/assets/js/prx304-learning.js');

const markup = `
<form data-prx304-submit>
  <label class="prx-chip"><input type="radio" name="source_mode" value="text" checked></label>
  <label class="prx-chip"><input type="radio" name="source_mode" value="file"></label>
  <div data-prx304-text-panel><textarea id="prx304-source-text" required></textarea></div>
  <div data-prx304-file-panel hidden><input id="prx304-file" type="file"></div>
  <button type="submit">Generate</button>
</form>`;

test('source mode toggles file/text panel visibility and required fields', () => {
    const dom = new JSDOM(markup, { runScripts: 'outside-only' });
    dom.window.eval(script);
    const doc = dom.window.document;
    const text = doc.querySelector('[value="text"]');
    const file = doc.querySelector('[value="file"]');
    assert.equal(doc.querySelector('#prx304-source-text').required, true);
    file.checked = true;
    file.dispatchEvent(new dom.window.Event('change'));
    assert.equal(doc.querySelector('[data-prx304-text-panel]').hidden, true);
    assert.equal(doc.querySelector('#prx304-source-text').required, false);
    assert.equal(doc.querySelector('[data-prx304-file-panel]').hidden, false);
    assert.equal(doc.querySelector('#prx304-file').required, true);
    text.checked = true;
    text.dispatchEvent(new dom.window.Event('change'));
    assert.equal(doc.querySelector('#prx304-source-text').required, true);
    dom.window.close();
});

test('form submission is single-flight and button state is restored on pageshow', () => {
    const dom = new JSDOM(markup, { runScripts: 'outside-only' });
    const calls = [];
    dom.window.PRX = { run: (button, active) => { calls.push(active); button.disabled = active; } };
    dom.window.eval(script);
    const form = dom.window.document.querySelector('form');
    const submit = () => {
        const event = new dom.window.Event('submit', { cancelable: true });
        form.dispatchEvent(event);
        return event;
    };
    assert.equal(submit().defaultPrevented, false);
    assert.equal(submit().defaultPrevented, true);
    dom.window.dispatchEvent(new dom.window.Event('pageshow'));
    assert.deepEqual(calls, [true, false]);
    dom.window.close();
});

test('status polling runs only while a generation is pending', () => {
    const dom = new JSDOM('<div data-prx304-pending></div>', { runScripts: 'outside-only' });
    const delays = [];
    dom.window.setTimeout = (_callback, ms) => delays.push(ms);
    dom.window.eval(script);
    assert.deepEqual(delays, [2500]);
    dom.window.close();
});

test('UI supports both text and file intake and renders answer choices', () => {
    const page = load('application/modules/prx304_learning/views/prx304/index.php');
    assert.match(page, /name="source_text"/);
    assert.match(page, /name="file" type="file"/);
    assert.match(page, /\.pdf,\.docx/);
    assert.match(page, /name="csrf"/);
    assert.match(page, /\$question\['options'\]/);
    assert.match(page, /\$question\['answer'\]/);
    assert.doesNotMatch(page, /\$this->/);
});

test('OpenAPI describes async create and owner-scoped status lookup', () => {
    const api = YAML.parse(load('openapi/prx304.yaml'));
    assert.ok(api.paths['/api/v1/learning-question-sets'].post);
    assert.ok(api.paths['/api/v1/learning-question-sets/{job_id}'].get);
    assert.equal(api.components.securitySchemes.bearerAuth.description.includes('prx304.generate'), true);
});
