import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../resources/js/pages/projections.js', import.meta.url), 'utf8');

const payload = (wallet) => ({
    today: new Date().toISOString().slice(0, 10),
    current_wallet: wallet,
    month_start_wallet: wallet,
    realized_roi_pct: 0,
    actuals: {},
    scenarios: { pessimistic_pct: '0.010000', neutral_pct: '0.010000', optimistic_pct: '0.010000', days_observed: 1 },
    investment_basis: { amount: wallet, is_complete: true, missing_pnl_positions: 0 },
});
const ok = (wallet) => ({ ok: true, status: 200, json: async () => payload(wallet) });
const failed = { ok: false, status: 500, json: async () => ({}) };

/** Builds the page model with a queue of fake responses. */
function page(responses) {
    const window = {};
    const fetch = async () => {
        const next = responses.shift();
        if (next instanceof Error) throw next;
        return next;
    };
    new Function('window', 'fetch', script)(window, fetch);
    const model = window.projectionsPage([
        { id: 1, name: 'First', exchange: 'Binance' },
        { id: 2, name: 'Second', exchange: 'Binance' },
    ], 1, '/projections/data');
    model.ym = { year: new Date().getUTCFullYear(), month: new Date().getUTCMonth() };

    return model;
}

test('a loaded account shows its figures and no error', async () => {
    const model = page([ok('1000')]);
    await model.recompute(true);

    assert.equal(model.error, null);
    assert.equal(model.fetched.current_wallet, '1000');
    assert.equal(model.totalsCells.length, 5);
});

for (const [label, response] of [['a server error', failed], ['a timeout', new Error('timeout')]]) {
    test(`switching account then meeting ${label} drops the other account's figures`, async () => {
        const model = page([ok('1000'), response]);
        await model.recompute(true);
        model.setAcct(1);
        await new Promise((resolve) => setImmediate(resolve));

        assert.notEqual(model.error, null);
        assert.equal(model.fetched, null);
        assert.deepEqual(model.totalsCells, []);
        assert.equal(model.m.S0, 0);
        assert.equal(model.loading, false);

        model.setScenario('opt');
        assert.equal(model.fetched, null);
        assert.deepEqual(model.totalsCells, []);
    });
}

test('a successful retry clears the error', async () => {
    const model = page([failed, ok('500')]);
    await model.recompute(true);
    await model.recompute(true);

    assert.equal(model.error, null);
    assert.equal(model.fetched.current_wallet, '500');
});

test('an older response body cannot overwrite a newer account', async () => {
    let release;
    const slow = { ok: true, json: () => new Promise((resolve) => { release = () => resolve(payload('1000')); }) };
    const model = page([slow, ok('2000')]);
    const first = model.recompute(true);
    await new Promise((resolve) => setImmediate(resolve));
    model.setAcct(1);
    await new Promise((resolve) => setImmediate(resolve));
    release();
    await first;

    assert.equal(model.fetched.current_wallet, '2000');
});

test('the account equity is written to the list the page watches', async () => {
    const model = page([ok('1000')]);
    // Stands in for the reactive proxy: only writes through `accts` are seen.
    const writes = [];
    model.accts = model.accts.map((account) => new Proxy({ ...account }, {
        set(target, key, value) {
            writes.push([target.id, key]);
            target[key] = value;

            return true;
        },
    }));
    await model.recompute(true);

    assert.deepEqual(writes, [[1, 'equityStr']]);
    assert.equal(model.acct().equityStr, '$1,000');
});

test('switching account blanks the old figures while the new ones are still on their way', async () => {
    const model = page([ok('1000'), new Promise(() => {})]);
    await model.recompute(true);
    model.setAcct(1);

    assert.equal(model.fetched, null);
    assert.equal(model.m.S0, 0);
    assert.deepEqual(model.totalsCells, []);
});
