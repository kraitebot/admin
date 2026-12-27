import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const script = app.slice(app.indexOf('window.acctCard ='), app.indexOf('Livewire.start()'));

const deferred = () => {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });

    return { promise, resolve };
};

/** An account card with a fake server: each request is recorded and answered by `answer`. */
const mount = (answer = () => ({ ok: true, data: {} }), overrides = {}) => {
    const calls = [];
    const timers = [];
    const window = {
        hubUiFetch: async (url, options = {}) => {
            calls.push({ url, ...options });

            return answer(url, options);
        },
    };
    new Function('window', 'setTimeout', 'clearTimeout', 'AbortSignal', script)(
        window,
        (run) => timers.push(run),
        () => {},
        { timeout: () => undefined },
    );

    const card = window.acctCard({
        accountId: 7,
        hasCredentials: true,
        isActive: true,
        subscriptionActive: true,
        openPositionsCount: 0,
        needsPass: false,
        quotes: ['USDT'],
        connectivityHealth: { kind: 'healthy', label: 'No active server blocks' },
        resumesTradingOnSuccess: false,
        cfg: { cfgName: 'Main', canTrade: false, pq: 'USDT', tq: 'USDT' },
        servers: [{ id: 1, hostname: 'eos' }],
        urls: { start: 'start', status: 'status/__UUID__', save: 'save', update: 'update', disableTrading: 'disable', quotes: 'quotes' },
        ...overrides,
    });

    return { card, calls, timers };
};

const saved = (canTrade) => ({
    ok: true,
    data: { account: { can_trade: canTrade, portfolio_quote: 'USDT', trading_quote: 'USDT', subscription_active: true, open_positions_count: 0 } },
});

test('the header keeps saying not trading until the switch is saved', async () => {
    const { card } = mount(() => ({ ok: false, data: { error: 'Could not save.' } }));

    await card.requestCanTradeToggle();

    assert.equal(card.cfg.canTrade, true);
    assert.equal(card.tradingActive(), false);
    assert.equal(card.status().t, 'Not trading');

    await card.saveCfg();

    assert.equal(card.status().t, 'Not trading');
});

test('a save posts the trading flag only when the trader changed it', async () => {
    const { card, calls } = mount(() => saved(true), { cfg: { cfgName: 'Main', canTrade: true, pq: 'USDT', tq: 'USDT' } });

    await card.saveCfg();

    assert.equal('can_trade' in calls[0].body, false);

    const changed = mount(() => saved(true));
    await changed.card.requestCanTradeToggle();
    await changed.card.saveCfg();

    assert.equal(changed.calls[0].body.can_trade, true);
    assert.equal(changed.card.status().t, 'Trading enabled');
});

test('a save waits while trading is being stopped', async () => {
    const pending = deferred();
    const { card, calls } = mount(() => pending.promise, { cfg: { cfgName: 'Main', canTrade: true, pq: 'USDT', tq: 'USDT' } });

    const stop = card.disableTrading();
    await card.saveCfg();

    assert.equal(calls.length, 1);
    pending.resolve({ ok: true, data: { account: { can_trade: false } } });
    await stop;
    assert.equal(card.status().t, 'Not trading');
});

test('leaving the page ends the connectivity polling, even with a request in flight', async () => {
    const pending = deferred();
    const { card, timers } = mount(() => pending.promise);
    card.blockUuid = 'block';

    const poll = card.pollConnectivity();
    card.destroy();
    pending.resolve({ ok: true, data: { is_complete: false, servers: [] } });
    await poll;

    assert.equal(timers.length, 0);
});

test('a too many requests answer keeps the running test and asks again', async () => {
    const { card, timers } = mount(() => ({ ok: false, status: 429, data: {} }));
    card.blockUuid = 'block';
    card.phase = 'testing';

    await card.pollConnectivity();

    assert.equal(card.blockUuid, 'block');
    assert.equal(card.phase, 'testing');
    assert.equal(card.connError, null);
    assert.equal(timers.length, 1);
});

test('leaving the page while a test is starting never starts polling', async () => {
    const pending = deferred();
    const { card, calls } = mount(() => pending.promise);

    const run = card.runTest();
    card.destroy();
    pending.resolve({ ok: true, data: { block_uuid: 'block', servers: [] } });
    await run;

    assert.equal(calls.length, 1);
});

test('an inactive account never reads as trading, and the server explanation is kept', async () => {
    const message = 'Connectivity result applied. Every server connected, but this account remains inactive.';
    const { card } = mount(() => ({
        ok: true,
        data: { message, account: { has_credentials: true, is_active: false, can_trade: true, connectivity_health: { kind: 'healthy' }, resumes_trading_on_success: false } },
    }), { isActive: false });
    card.phase = 'ok';
    card.testedBlockUuid = 'block';

    await card.saveConn();

    assert.equal(card.status().t, 'Not trading');
    assert.equal(card.connNotice, message);
});

test('the save button promises trading only when saving would switch it back on', () => {
    const off = mount();
    off.card.testedMode = 'saved';
    off.card.phase = 'ok';
    const resumes = mount(undefined, { resumesTradingOnSuccess: true });
    resumes.card.testedMode = 'saved';
    resumes.card.phase = 'ok';

    assert.equal(off.card.saveButtonLabel(), 'Apply connection result');
    assert.equal(resumes.card.saveButtonLabel(), 'Apply result & enable trading');
});

test('quote choices come from the exchange once the pickers are unlocked', async () => {
    const { card, calls } = mount(() => ({ ok: true, data: { assets: ['USDT', 'USDC'] } }));

    await card.loadQuotes();
    await card.loadQuotes();

    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, 'quotes?account_id=7');
    assert.deepEqual(card.quoteOptions(), ['USDT', 'USDC']);

    const locked = mount(undefined, { cfg: { cfgName: 'Main', canTrade: true, pq: 'USDT', tq: 'USDT' } });
    await locked.card.loadQuotes();

    assert.equal(locked.calls.length, 0);
});

test('a failed quote lookup keeps the saved choice and says so', async () => {
    const { card, calls } = mount(() => ({ ok: true, data: { assets: [], unavailable: true } }));

    await card.loadQuotes();
    await card.loadQuotes();

    assert.equal(calls.length, 1);
    assert.deepEqual(card.quoteOptions(), ['USDT']);
    assert.match(card.quoteHelper('Quote currency.'), /Could not read the exchange/);
});

const applied = (kind, canTrade = false) => ({
    ok: true,
    data: { message: 'applied', account: { has_credentials: true, is_active: true, can_trade: canTrade, connectivity_health: { kind, label: kind }, resumes_trading_on_success: false } },
});

test('applying a failed test never reports that every server passed', async () => {
    const { card } = mount(() => applied('healthy'));
    card.phase = 'fail';
    card.testedBlockUuid = 'block';

    await card.saveConn();

    assert.equal(card.phase, 'fail');
    assert.equal(card.connectivityStatus().t, 'Some servers failed the latest test');
});

test('applying a passed test on a still blocked account is not reported as a failed test', async () => {
    const { card } = mount(() => applied('degraded'));
    card.phase = 'ok';
    card.testedBlockUuid = 'block';

    await card.saveConn();

    assert.notEqual(card.phase, 'fail');
    assert.equal(card.connectivityStatus().t, 'degraded');
    assert.equal(card.connectionUsable(), false);
});

test('stopping trading withdraws the promise that a saved result enables it again', async () => {
    const { card } = mount(
        () => ({ ok: true, data: { account: { can_trade: false } } }),
        { resumesTradingOnSuccess: true, cfg: { cfgName: 'Main', canTrade: true, pq: 'USDT', tq: 'USDT' } },
    );
    card.phase = 'ok';
    card.testedMode = 'saved';

    await card.disableTrading();

    assert.equal(card.saveButtonLabel(), 'Apply connection result');
});
