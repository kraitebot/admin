import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../resources/views/system/sql-query.blade.php', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../resources/js/pages/sql-workbench.js', import.meta.url), 'utf8');

function workbench() {
    const calls = [];
    const window = {};
    new Function('window', 'hubUiFetch', script)(window, (url, options) => new Promise((resolve) => {
        calls.push({ body: JSON.parse(JSON.stringify(options.body)), resolve });
    }));
    const component = window.sqlWorkbench({ execute: 'execute' }, []);
    component.$refs = { editor: { focus() {} } };

    return { component, calls };
}

const page = (number, over = {}) => ({
    ok: true,
    data: { results: [{ id: number }], columns: ['id'], page: number, per_page: 10, last_page: 3, total: 23, duration: 1, ...over },
});

async function ran() {
    const { component, calls } = workbench();
    component.query = 'SELECT id FROM a';
    const run = component.execute(true);
    calls[0].resolve(page(1));
    await run;

    return { component, calls };
}

test('paging and filtering use the query that ran, not the text in the editor', async () => {
    const { component, calls } = await ran();

    component.query = 'SELECT secret FROM b';
    component.goTo(2);
    component.applyFilters();

    assert.deepEqual(calls.slice(1).map((call) => call.body.query), ['SELECT id FROM a', 'SELECT id FROM a']);
});

test('pressing Run again uses the edited text', async () => {
    const { component, calls } = await ran();

    component.query = 'SELECT id FROM b';
    component.execute(true);

    assert.equal(calls[1].body.query, 'SELECT id FROM b');
});

test('a late filter debounce does not replace a run that is still loading', async () => {
    const { component, calls } = await ran();

    component.query = 'SELECT id FROM b';
    component.execute(true);
    component.applyFilters();

    assert.equal(calls.length, 2);
});

test('a filter that errors keeps the rows, the columns and the page that are on screen', async () => {
    const { component, calls } = await ran();

    const load = component.goTo(2);
    calls[1].resolve({ ok: false, data: { error: 'bad filter' } });
    await load;
    await new Promise((done) => setImmediate(done));

    assert.equal(component.error, 'bad filter');
    assert.deepEqual(component.columns, ['id']);
    assert.deepEqual(component.results, [{ id: 1 }]);
    assert.equal(component.page, 1);
});

test('the result table stays on screen during a reload and after an error', () => {
    const table = view.match(/<div x-show="([^"]*)" x-cloak data-sql-results>/);

    assert.equal(table?.[1], 'hasRun && columns.length > 0');
});

test('the editor label is light in both themes because its strip is always dark', () => {
    const label = view.match(/<label for="sql-editor" class="([^"]*)"/)[1];

    assert.match(label, /text-slate-200/);
    assert.doesNotMatch(label, /text-fg-1/);
});
