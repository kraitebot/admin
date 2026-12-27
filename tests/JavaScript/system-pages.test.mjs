import assert from 'node:assert/strict';
import { test } from 'node:test';

import { systemDash } from '../../resources/js/pages/system-dashboard.js';
import { infraPage } from '../../resources/js/pages/system-infra.js';
import { positionsPage } from '../../resources/js/pages/system-positions.js';

globalThis.document = { hidden: false };

// Runs the body with timers recorded instead of fired.
const withTimers = async (body) => {
    const timers = { live: new Set(), next: 0 };
    const originals = [globalThis.setTimeout, globalThis.setInterval, globalThis.clearTimeout, globalThis.clearInterval];
    const add = () => { timers.live.add(++timers.next); return timers.next; };
    const remove = (id) => timers.live.delete(id);
    globalThis.setTimeout = add;
    globalThis.setInterval = add;
    globalThis.clearTimeout = remove;
    globalThis.clearInterval = remove;
    try {
        await body(timers);
    } finally {
        [globalThis.setTimeout, globalThis.setInterval, globalThis.clearTimeout, globalThis.clearInterval] = originals;
    }
};

const clipboard = (writeText) => Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: writeText === null ? {} : { clipboard: { writeText } },
});

test('infra says copied only when the clipboard took the text', async () => {
    await withTimers(async () => {
        const page = infraPage('/data', '/health', { eos: '10.0.0.4' });

        clipboard(() => Promise.reject(new Error('denied')));
        await page.copyIp({ hostname: 'eos', ip_address: '10.0.0.4' });
        assert.equal(page.copied, null);
        assert.equal(page.copyFailed, 'eos');
        await page.copyAllEgress();
        assert.equal(page.copiedAll, false);

        clipboard(null);
        await page.copyIp({ hostname: 'eos', ip_address: '10.0.0.4' });
        assert.equal(page.copied, null);

        clipboard(() => Promise.resolve());
        await page.copyIp({ hostname: 'eos', ip_address: '10.0.0.4' });
        assert.equal(page.copied, 'eos');
        await page.copyAllEgress();
        assert.equal(page.copiedAll, true);
    });
});

test('infra leaves no timer behind and tells a pause from a stall', async () => {
    await withTimers(async (timers) => {
        globalThis.window = { hubUiFetch: async () => ({ ok: false, data: {} }) };
        clipboard(() => Promise.resolve());
        const page = infraPage('/data', '/health', {});
        page.init();
        await page.copyAllEgress();
        page.destroy();
        assert.equal(timers.live.size, 0);
    });

    const page = infraPage('/data', '/health', {});
    assert.equal(page.dispatch().label, '…');
    page.loadedHealth = true;
    for (const [state, label] of [['running', 'Running'], ['paused', 'Paused'], ['stalled', 'Stalled'], ['unavailable', 'Unavailable']]) {
        page.control = { step_dispatcher: { state, last_tick_age_seconds: null } };
        assert.equal(page.dispatch().label, label);
    }
    page.control = { slow_queries: { last_hour_count: null } };
    assert.equal(page.slowCount(), null);
});

test('infra marks its data as old when a poll fails and keeps the last fleet', async () => {
    let fail = false;
    globalThis.window = {
        hubUiFetch: async (url, options) => {
            assert.ok(options.signal instanceof AbortSignal);
            if (fail) return { ok: false, data: {} };

            return { ok: true, data: url === '/data' ? { fleet: [{ status: 'online' }] } : { step_dispatcher: {} } };
        },
    };
    const page = infraPage('/data', '/health', {});

    await page.refresh();
    assert.equal(page.syncFailed, false);
    fail = true;
    await page.refresh();
    assert.equal(page.syncFailed, true);
    assert.equal(page.loading, false);
    assert.equal(page.fleet.length, 1);
    assert.match(page.syncText(), /^Not updated since \d\d:\d\d:\d\d$/);
});

test('infra treats an unreadable fleet as unavailable, not as no servers', async () => {
    globalThis.window = { hubUiFetch: async () => ({ ok: true, data: { fleet: null } }) };
    const page = infraPage('/data', '/health', {});

    await page.refresh();
    assert.equal(page.loaded, false);
    assert.equal(page.fleetSummary(), 'unavailable');
});

test('the overview poll has a time cap, keeps old data on failure and says how old it is', async () => {
    await withTimers(async (timers) => {
        const calls = [];
        let answer = { ok: false, data: {} };
        globalThis.window = { hubUiFetch: async (url, options) => { calls.push(options); return answer; } };
        const page = systemDash('/data', { fleet: null, venues: null, regime: { unavailable: false, score: 20, is_stale: true } });
        page.init();

        await page.refresh();
        assert.ok(calls[0].signal instanceof AbortSignal);
        assert.equal(page.syncFailed, true);
        assert.equal(page.ov.regime.score, 20);
        assert.match(page.syncText(), /^Not updated since /);
        assert.equal(page.regimeStale(), true);
        assert.equal(page.fleetSummary(), 'unavailable');
        assert.equal(page.venueSummary(), 'unavailable');

        page.loading = false;
        answer = { ok: true, data: { regime: { unavailable: true, score: null, is_stale: true } } };
        await page.refresh();
        assert.equal(page.syncText(), 'Auto-sync · 10s');
        assert.equal(page.regimeStale(), false);
        assert.equal(page.regimePosture(), 'Regime reading unavailable');

        page.destroy();
        assert.equal(timers.live.size, 0);
    });
});

test('a failed expand shows an error and retry, and a slower older answer is dropped', async () => {
    const pending = [];
    globalThis.window = { hubUiFetch: () => new Promise((resolve) => pending.push(resolve)) };
    const page = positionsPage({ data: '/data', account: '/a/__ID__' }, { accounts: [] });

    page.toggle({ id: 7 });
    pending.shift()({ ok: false, data: {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(page.expanded[7].loading, false);
    assert.equal(page.expanded[7].failed, true);

    page.retry(7);
    assert.equal(page.expanded[7].loading, true);
    const older = pending.shift();
    const newer = page.loadAccount(7);
    pending.shift()({ ok: true, data: { longs: [], shorts: ['new'] } });
    await newer;
    older({ ok: true, data: { longs: [], shorts: ['old'] } });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(page.expanded[7].data.shorts, ['new']);
    assert.equal(page.expanded[7].failed, false);
});

test('the account list never turns a failed read into an empty book', async () => {
    globalThis.window = { hubUiFetch: async () => ({ ok: false, data: {} }) };

    const unread = positionsPage({ data: '/data', account: '/a/__ID__' }, { accounts: null });
    assert.equal(unread.accountsLoaded, false);
    await unread.loadAccounts();
    assert.equal(unread.accountsLoaded, false);
    assert.equal(unread.syncFailed, true);

    const page = positionsPage({ data: '/data', account: '/a/__ID__' }, { accounts: [{ id: 1 }] });
    await page.loadAccounts();
    assert.equal(page.accounts.length, 1);
    assert.equal(page.pnlLabel({ pnl: -2, pnl_age_seconds: 7200 }), 'pnl · 2h ago');
    assert.equal(page.pnlLabel({ pnl: null, pnl_age_seconds: null }), 'current pnl');
});
