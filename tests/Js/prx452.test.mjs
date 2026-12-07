import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import YAML from 'yaml';
const root = new URL('../../', import.meta.url);
const load = path => readFileSync(new URL(path, root), 'utf8');
const script = load('public_html/assets/js/prx452-status.js');
const form = '<form data-prx452-submit><textarea name="content"></textarea><button type="submit">Go</button></form>';

test('submit is single-flight and restorable after back navigation', () => {
    const dom = new JSDOM(form, {runScripts: 'outside-only'});
    const w = dom.window; const calls = [];
    w.PRX = {run: (button, on) => { button.disabled = on; calls.push(on); }};
    w.eval(script);
    const el = w.document.querySelector('form');
    const submit = () => { const e = new w.Event('submit', {cancelable: true}); el.dispatchEvent(e); return e; };
    assert.equal(submit().defaultPrevented, false);
    assert.equal(submit().defaultPrevented, true);
    w.dispatchEvent(new w.Event('pageshow'));
    assert.deepEqual(calls, [true, false]);
    assert.equal(submit().defaultPrevented, false);
    dom.window.close();
});

test('page polls only while the job is pending', () => {
    for (const [markup, expected] of [['<div data-prx452-pending></div>', 1], ['<div></div>', 0]]) {
        const dom = new JSDOM(markup, {runScripts: 'outside-only'});
        const timers = [];
        dom.window.setTimeout = (fn, ms) => { timers.push(ms); };
        dom.window.eval(script);
        assert.equal(timers.length, expected);
        if (expected) assert.equal(timers[0], 2000);
        dom.window.close();
    }
});

test('OpenAPI result matches the client contract and the default slices', () => {
    const api = YAML.parse(load('openapi/prx452.yaml'));
    const result = api.components.schemas.Result;
    assert.deepEqual(result.required, ['ticket_id', 'assigned_categories']);
    assert.deepEqual(result.properties.assigned_categories.items.required, ['slice_id', 'slice_name', 'selected_category']);
    assert.deepEqual(api.components.schemas.ClassifyRequest.properties.ticket_data.required, ['ticket_id', 'content']);
    const example = api.paths['/api/v1/helpdesk-classifications/{job_id}'].get.responses['200'].content['application/json'].example;
    const request = api.paths['/api/v1/helpdesk-classifications'].post.requestBody.content['application/json'].example;
    // В примере выбранная категория всегда есть среди вариантов своего среза.
    for (const pick of example.result.assigned_categories) {
        const slice = request.category_slices.find(s => s.id === pick.slice_id);
        assert.ok(slice && slice.categories.includes(pick.selected_category), `slice ${pick.slice_id}`);
    }
    const page = load('application/modules/prx452_helpdesk_classify/views/prx452/index.php');
    assert.match(page, /data-prx452-submit/);
    assert.doesNotMatch(page, /\$this->/);
});
