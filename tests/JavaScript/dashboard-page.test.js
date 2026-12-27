import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../resources/js/pages/trader-dashboard.js', import.meta.url), 'utf8');

const deferred = () => {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });

    return { promise, resolve };
};

/** Builds the dashboard component with the network and storage faked. */
function dashboard({ fetch, hubUiFetch, initial } = {}) {
    const window = { innerWidth: 1400, location: { reloads: 0, reload() { this.reloads++; } } };
    const storage = new Map();
    const localStorage = {
        getItem: (key) => storage.get(key) ?? null,
        setItem: (key, value) => storage.set(key, value),
        removeItem: (key) => storage.delete(key),
    };
    new Function('window', 'document', 'fetch', 'hubUiFetch', 'localStorage', 'setTimeout', script)(
        window, { hidden: false }, fetch, hubUiFetch, localStorage, () => 0,
    );
    const accounts = [{ id: 1, is_trading: true }, { id: 2, is_trading: true }];
    const page = window.dashPage(initial ?? { kpis: { balance: '111' }, positions: [], bscs: { paused: false } }, accounts, 1, '/data', {
        start: '/start', status: '/status/__UUID__',
    });

    return { page, window, storage };
}

const reply = (balance) => ({ ok: true, json: async () => ({ kpis: { balance }, positions: [] }) });

test('a late reply for the previous account never replaces the new account', async () => {
    const pending = [deferred(), deferred()];
    const asked = [];
    const { page } = dashboard({ fetch: (url) => { asked.push(url); return pending[asked.length - 1].promise; } });
    page.hydrateConn = () => {};

    const first = page.refresh();
    page.setAccount(2);
    assert.deepEqual(asked, ['/data?account_id=1', '/data?account_id=2'], 'the switch is not blocked by the request in flight');
    assert.deepEqual(page.d.kpis, {}, 'the old figures are gone at once');

    pending[1].resolve(reply('222'));
    await new Promise((done) => setImmediate(done));
    pending[0].resolve(reply('111'));
    await first;

    assert.equal(page.d.kpis.balance, '222');
});

test('a single account keeps one request at a time', async () => {
    const pending = deferred();
    let calls = 0;
    const { page } = dashboard({ fetch: () => { calls++; return pending.promise; } });

    const first = page.refresh();
    page.refresh();
    assert.equal(calls, 1);

    pending.resolve(reply('333'));
    await first;
    assert.equal(page.d.kpis.balance, '333');
});

test('a connectivity check started just before a switch is stored under its own account', async () => {
    const start = deferred();
    const { page, storage } = dashboard({ hubUiFetch: () => start.promise, fetch: () => deferred().promise });

    const run = page.runConnCheck();
    page.setAccount(2);
    start.resolve({ ok: true, data: { block_uuid: 'block-of-one', servers: [{ id: 9 }] } });
    await run;

    assert.equal(storage.get('kraite.connCheck.1'), 'block-of-one');
    assert.equal(storage.has('kraite.connCheck.2'), false);
    assert.equal(page.conn.rows, null);
});

for (const [accept, reloads] of [[true, 1], [false, 0]]) {
    test(`the day basis dialog closes only after a saved answer (accept: ${accept})`, async () => {
        let ok = false;
        const hint = { country_code: 'PT', suggested_offset_minutes: 60 };
        const { page, window } = dashboard({ hubUiFetch: async () => ({ ok, status: ok ? 200 : 422 }), initial: { day_basis_hint: hint } });

        await page.answerBasisHint(accept);
        assert.equal(page.basisHintAnswered, false);
        assert.match(page.basisHintError, /not saved/);
        assert.equal(window.location.reloads, 0);

        ok = true;
        await page.answerBasisHint(accept);
        assert.equal(page.basisHintAnswered, true);
        assert.equal(window.location.reloads, reloads);
    });
}

test('a throttled status answer keeps the running check', async () => {
    const { page, storage } = dashboard({ hubUiFetch: async () => ({ ok: false, status: 429 }) });
    storage.set('kraite.connCheck.1', 'block-of-one');
    page.conn.block = 'block-of-one';

    await page.pollConn();

    assert.equal(storage.get('kraite.connCheck.1'), 'block-of-one');
    assert.equal(page.conn.block, 'block-of-one');
});

test('a status answer arriving after leaving the page changes nothing', async () => {
    const status = deferred();
    const { page } = dashboard({ hubUiFetch: () => status.promise });
    page.conn.block = 'block-of-one';

    const poll = page.pollConn();
    page.destroy();
    status.resolve({ ok: true, data: { servers: [{ id: 9 }], is_complete: false } });
    await poll;

    assert.equal(page.conn.rows, null);
});

test('the header claims a running engine only when openings are on and the account trades', () => {
    const { page } = dashboard();
    assert.equal(page.engineLabel(), 'Engine running autonomously');

    page.accounts[0].is_trading = false;
    assert.equal(page.engineActive(), false);
    assert.equal(page.engineLabel(), 'Trading is off on this account');

    page.d.bscs = { paused: true };
    assert.equal(page.engineLabel(), 'New openings paused');
});
