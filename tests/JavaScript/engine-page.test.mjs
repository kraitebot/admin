import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../resources/js/pages/engine.js', import.meta.url), 'utf8');

function page(fetch, initial = { gauges: { combined: {}, fleets: {} }, failures: [] }) {
    const window = {};
    new Function('window', 'hubUiFetch', 'document', script)(window, fetch, { hidden: false, activeElement: null });
    const component = window.enginePage(
        { data: 'data', failures: 'failures', resolve: 'resolve', resolveAll: 'resolve-all', troubleshoot: 'triage', fleet: { default: 'fleet-default', trading: 'fleet-trading' } },
        initial,
    );
    component.$nextTick = (run) => run();
    component.$refs = {};
    return component;
}

function deferred() {
    const calls = [];
    const fetch = (url) => new Promise((resolve) => calls.push({ url, resolve }));
    return { calls, fetch };
}

test('a slow load of one fleet tab does not skip the other tab', () => {
    const { calls, fetch } = deferred();
    const component = page(fetch);

    component.loadFleet('default');
    component.switchTab('trading');

    assert.deepEqual(calls.map((call) => call.url), ['fleet-default', 'fleet-trading']);
});

test('a second click on Resolve while the first is in flight sends nothing', async () => {
    const { calls, fetch } = deferred();
    const row = { class: 'Boom' };
    const component = page(fetch, { gauges: {}, failures: [row] });

    const first = component.resolve(row);
    const second = component.resolve(row);
    assert.equal(calls.length, 1);

    calls[0].resolve({ ok: true, data: { resolved: 3 } });
    await Promise.all([first, second]);

    assert.equal(component.toast.text, 'Resolved 3 occurrences');
    assert.deepEqual(component.failures, []);
    assert.deepEqual(component.resolving, []);
});

test('a second Resolve all while the sweep is in flight sends nothing', async () => {
    const { calls, fetch } = deferred();
    const component = page(fetch, { gauges: {}, failures: [{ class: 'Boom' }] });

    component.resolveAll();
    component.resolveAll();
    component.resolveAll();
    component.resolveAll();

    assert.equal(calls.length, 1);
});

test('a failure list asked for before a resolve does not bring the resolved row back', async () => {
    const { calls, fetch } = deferred();
    const row = { class: 'Boom' };
    const component = page(fetch, { gauges: {}, failures: [row] });

    const load = component.loadFailures();
    const resolve = component.resolve(row);
    calls[1].resolve({ ok: true, data: { resolved: 1 } });
    await resolve;
    calls[0].resolve({ ok: true, data: { failures: [row] } });
    await load;

    assert.deepEqual(component.failures, []);
});

test('unreadable failures and fleets are flagged instead of shown as empty', async () => {
    const component = page(async (url) => (url === 'failures' ? { ok: true, data: { failures: null } } : { ok: false, data: {} }), { gauges: {}, failures: null });

    assert.equal(component.failuresError, true);
    assert.deepEqual(component.failures, []);

    await component.loadFailures();
    await component.loadFleet('default');

    assert.equal(component.failuresError, true);
    assert.equal(component.fleetError.default, true);
    assert.equal(component.fleetError.trading, false);
});

test('a later good read clears the flags', async () => {
    const component = page(async (url) => ({ ok: true, data: url === 'failures' ? { failures: [] } : { rows: [], totals: {} } }), { gauges: {}, failures: null });

    await component.loadFailures();
    await component.loadFleet('default');

    assert.equal(component.failuresError, false);
    assert.equal(component.fleetError.default, false);
});
