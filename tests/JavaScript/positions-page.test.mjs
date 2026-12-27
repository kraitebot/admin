// Runs the Positions page's script against a minimal browser stand-in.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../resources/js/pages/account-positions.js', import.meta.url), 'utf8');

function harness({ fetch, freshDoc = null, hasContent = true } = {}) {
    const stores = {};
    const timers = [];
    const calls = { reloads: 0, focused: [], selections: [] };
    const window = {
        Alpine: {
            store(name, value) {
                if (value !== undefined) stores[name] = value;
                return stores[name];
            },
        },
        location: { reload: () => { calls.reloads++; } },
    };
    const document = { hidden: false, activeElement: null };
    const DOMParser = class { parseFromString() { return freshDoc; } };
    const build = new Function('window', 'document', 'fetch', 'DOMParser', 'setInterval', 'clearInterval', 'setTimeout', script);
    build(window, document, fetch, DOMParser, (fn, ms) => timers.push(ms), () => {}, (fn) => fn());

    const page = window.positionsRefresh('/positions', '/positions/data', [1, 2]);
    page.$refs = { content: hasContent ? content() : undefined };
    function content() {
        return { innerHTML: 'old', contains: () => true, querySelectorAll: () => [], querySelector: () => null };
    }

    return { window, document, page, stores, timers, calls };
}

const answer = (json) => ({ ok: true, json: async () => json });
const clean = { pairs: [], orphan_orders: [], exchange_as_of_seconds: 5, exchange_snapshots_missing: false };
const drifting = { ...clean, pairs: [{ status: 'db_only', db: { id: 7 }, orders: [] }] };
const byAccount = (map) => async (url) => map[url.split('=')[1]]();

async function reconciled(map) {
    const h = harness({ fetch: byAccount(map) });
    h.page.init();
    await new Promise((resolve) => setImmediate(resolve));

    return h;
}

test('every account checked and clean reads in sync', async () => {
    const h = await reconciled({ 1: () => answer(clean), 2: () => answer(clean) });

    assert.equal(h.page.reconcileStatus(h.stores.reconcile).text, 'In sync with exchange');
});

for (const [name, failure] of [
    ['a refused request', () => ({ ok: false, status: 429 })],
    ['a server error', () => ({ ok: false, status: 500 })],
    ['a lost connection', () => { throw new TypeError('offline'); }],
    ['a sign-in page', () => ({ ok: true, json: async () => { throw new SyntaxError('<'); } })],
]) {
    test(`${name} never reads as in sync`, async () => {
        const h = await reconciled({ 1: failure, 2: () => answer(clean) });
        const status = h.page.reconcileStatus(h.stores.reconcile);

        assert.equal(status.text, 'Could not check 1 of 2 accounts');
        assert.equal(status.tone, 'warn');
    });
}

test('a missing picture on one account does not hide drift on another', async () => {
    const missing = { ...clean, exchange_as_of_seconds: null, exchange_snapshots_missing: true };
    const h = await reconciled({ 1: () => answer(missing), 2: () => answer(drifting) });

    assert.equal(h.page.reconcileStatus(h.stores.reconcile).text, '1 out of sync · No exchange picture for 1 of 2 accounts');
});

test('no picture for any account keeps the plain notice', async () => {
    const missing = { ...clean, exchange_as_of_seconds: null, exchange_snapshots_missing: true };
    const h = await reconciled({ 1: () => answer(missing), 2: () => answer(missing) });

    assert.equal(h.page.reconcileStatus(h.stores.reconcile).text, 'No exchange picture yet — nothing to compare against');
});

test('a failed re-check keeps the drift last proven for that account', async () => {
    let first = true;
    const h = await reconciled({ 1: () => (first ? answer(drifting) : { ok: false }), 2: () => answer(clean) });
    first = false;
    await h.page.reconcile();

    assert.ok(h.stores.reconcile.drift[7]);
    assert.equal(h.page.reconcileStatus(h.stores.reconcile).text, '1 out of sync · Could not check 1 of 2 accounts');
});

const positionsDoc = (content) => ({
    querySelector: () => ({}),
    getElementById: () => (content === null ? null : { innerHTML: content }),
});

test('a failed or foreign refresh marks the page as stale, and the next good one clears it', async () => {
    let response = { ok: false };
    const h = harness({ fetch: async () => response, freshDoc: positionsDoc('new') });

    await h.page.refresh();
    assert.equal(h.page.stale, true);
    assert.equal(h.page.$refs.content.innerHTML, 'old');

    response = { ok: true, text: async () => '' };
    await h.page.refresh();
    assert.equal(h.page.stale, false);
    assert.equal(h.page.$refs.content.innerHTML, 'new');

    const signedOut = harness({ fetch: async () => response, freshDoc: { querySelector: () => null } });
    await signedOut.page.refresh();
    assert.equal(signedOut.page.stale, true);
});

test('a page with no positions yet keeps polling and reloads when the first one arrives', async () => {
    const response = { ok: true, text: async () => '' };
    const still = harness({ fetch: async () => response, freshDoc: positionsDoc(null), hasContent: false });
    still.page.init();
    await still.page.refresh();

    assert.deepEqual(still.timers, [10000]);
    assert.equal(still.calls.reloads, 0);

    const arrived = harness({ fetch: async () => response, freshDoc: positionsDoc('rows'), hasContent: false });
    await arrived.page.refresh();

    assert.equal(arrived.calls.reloads, 1);
});

test('an answer that lands after leaving the page changes nothing', async () => {
    let release;
    const h = harness({ fetch: () => new Promise((resolve) => { release = resolve; }), freshDoc: positionsDoc('new') });
    const running = h.page.refresh();
    h.page.destroy();
    release({ ok: true, text: async () => '' });
    await running;

    assert.equal(h.page.$refs.content.innerHTML, 'old');
});

test('the content swap gives back the search focus, caret and table scroll', () => {
    const h = harness();
    const oldBox = { scrollLeft: 120 };
    const newBox = { scrollLeft: 0 };
    const input = {
        tagName: 'INPUT',
        selectionStart: 2,
        selectionEnd: 3,
        getAttribute: () => 'Search closed positions',
        focus: () => h.calls.focused.push(true),
        setSelectionRange: (from, to) => h.calls.selections.push([from, to]),
    };
    let swapped = false;
    const el = {
        set innerHTML(value) { swapped = true; },
        contains: (node) => node === input,
        querySelectorAll: () => [swapped ? newBox : oldBox],
        querySelector: () => input,
    };
    h.document.activeElement = input;

    h.page.swapContent(el, 'new');

    assert.equal(h.calls.focused.length, 1);
    assert.deepEqual(h.calls.selections, [[2, 3]]);
    assert.equal(newBox.scrollLeft, 120);
});

function table(rows) {
    const h = harness();
    const sorted = [];
    const component = h.window.posTable({ key: 'closed', sortKey: 'pnl' });
    const nodes = rows.map(([id, pnl]) => ({ id, style: {}, dataset: { side: 'LONG' }, getAttribute: () => pnl }));
    component.$refs = { table: { querySelectorAll: () => nodes, appendChild: (node) => sorted.push(node.id) } };

    return { component, sorted };
}

test('unknown results sort last in both directions', () => {
    for (const [direction, expected] of [['desc', ['high', 'low', 'unknown']], ['asc', ['low', 'high', 'unknown']]]) {
        const { component, sorted } = table([['unknown', ''], ['low', '-3'], ['high', '8']]);
        component.sortDir = direction;
        component.update();

        assert.deepEqual(sorted, expected);
    }
});

test('a sign-in page answering an empty positions page marks it as stale', async () => {
    const h = harness({
        hasContent: false,
        freshDoc: { querySelector: () => null, getElementById: () => null },
        fetch: async () => ({ ok: true, text: async () => '' }),
    });
    await h.page.refresh();

    assert.equal(h.page.stale, true);
    assert.equal(h.calls.reloads, 0);
});
