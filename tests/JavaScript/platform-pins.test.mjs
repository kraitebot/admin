import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const app = read('../../resources/js/app.js');

/** An account card whose requests are recorded. */
function accountCard(cfg, overrides = {}) {
    const calls = [];
    const window = {
        hubUiFetch: async (url, options = {}) => {
            calls.push({ url, ...options });

            return { ok: true, data: { account: { can_trade: false, connectivity_health: {} } } };
        },
    };
    new Function('window', 'setTimeout', 'clearTimeout', app.slice(app.indexOf('window.acctCard ='), app.indexOf('Livewire.start()')))(
        window, () => 0, () => {},
    );
    const card = window.acctCard({
        accountId: 7, hasCredentials: true, isActive: true, subscriptionActive: true, openPositionsCount: 0,
        quotes: ['USDT'], connectivityHealth: { kind: 'healthy' }, servers: [], cfg,
        urls: { disableTrading: '/disable' }, ...overrides,
    });

    return { card, calls };
}

test('the trading switch says what the bot will do with open positions', () => {
    assert.equal(accountCard({ canTrade: false }).card.tradingHelper(), 'Bot will continue managing open positions but will not open new ones.');
    assert.equal(accountCard({ canTrade: true }).card.tradingHelper(), 'Bot may open new positions and will continue managing open positions on this account.');
});

test('the quote pickers say why they are locked', () => {
    const trading = accountCard({ canTrade: true }).card;
    const open = accountCard({ canTrade: false }, { openPositionsCount: 1 }).card;

    assert.equal(trading.quotesLocked(), true);
    assert.equal(trading.quoteHelper('Quote currency.'), 'Turn off Can trade to change this quote.');
    assert.equal(open.quotesLocked(), true);
    assert.equal(open.quoteHelper('Quote currency.'), 'Locked while this account has open positions.');
});

test('switching trading off with nothing open stops it at once', async () => {
    const { card, calls } = accountCard({ canTrade: true });

    await card.requestCanTradeToggle();

    assert.deepEqual(calls.map(({ url, method, body }) => ({ url, method, body })), [
        { url: '/disable', method: 'PATCH', body: { account_id: 7 } },
    ]);
    assert.equal(card.cfg.canTrade, false);
});

test('the open positions heading carries the count and the last close', () => {
    const window = { innerWidth: 1400 };
    new Function('window', 'document', 'localStorage', 'setTimeout', read('../../resources/js/pages/trader-dashboard.js'))(
        window, { hidden: false }, { getItem: () => null, setItem: () => {} }, () => 0,
    );
    const closedAt = new Date(Date.now() - 3 * 3600 * 1000).toISOString();
    const page = window.dashPage({ kpis: {}, positions: [{ direction: 'LONG' }], last_position_closed_at: closedAt }, [{ id: 1 }], 1, '/data', {});
    page.nowTick = Date.now();

    assert.equal(page.rangeLabel(), '1 active position · Last closed 3 hours ago');

    page.d = { positions: [], last_position_closed_at: null };
    assert.equal(page.rangeLabel(), 'No positions open right now · engine standing by');
});

/** The sortable, searchable positions table with its saved per-section state. */
function positionsTable(saved = {}) {
    const stores = { posUi: { history: saved } };
    const window = {
        Alpine: {
            store(name, value) {
                if (value !== undefined) stores[name] = value;

                return stores[name];
            },
        },
    };
    new Function('window', 'document', read('../../resources/js/pages/account-positions.js'))(window, {});
    const table = window.posTable({ key: 'history', sortKey: 'closed', per: 10 });
    const watchers = {};
    table.$watch = (name, run) => { watchers[name] = run; };
    table.updates = 0;
    table.update = () => { table.updates++; };
    table.init();

    return { table, watchers, stores };
}

const row = (dataset) => ({ dataset });

test('the closed positions search takes a token or the pair a trader types', () => {
    const { table } = positionsTable();
    const matches = (query, dataset) => {
        table.query = query;

        return table.matchesQuery(row(dataset));
    };

    assert.equal(matches('toshi', { sSym: 'TOSHI' }), true);
    assert.equal(matches('TOSHIUSDT', { sSym: 'TOSHI' }), true);
    assert.equal(matches('toshi/usdc', { sSym: 'TOSHI' }), true);
    assert.equal(matches('solusdt', { sSym: 'TOSHI' }), false);
    assert.equal(matches('short', { sSym: 'TOSHI', side: 'SHORT' }), true);
    assert.equal(matches('stop', { sSym: 'TOSHI', sReason: 'Stop loss' }), true);
});

test('searching goes back to the first page and survives the content swap', () => {
    const { table, watchers, stores } = positionsTable({ query: 'sol', page: 3 });
    assert.equal(table.query, 'sol');
    table.open = 9;

    table.query = 'btc';
    watchers.query();

    assert.deepEqual([table.page, table.open, stores.posUi.history.query], [0, null, 'btc']);

    table.clearQuery();
    assert.equal(table.query, '');
});

test('the search hides the rows it does not match and the count follows', () => {
    const { table } = positionsTable();
    const rows = ['TOSHI', 'SOL'].map((sSym) => ({ dataset: { sSym }, style: {}, getAttribute: () => '' }));
    table.$refs = { table: { querySelectorAll: () => rows, appendChild: () => {} } };
    const update = positionsTableUpdate();
    table.query = 'solusdt';

    update.call(table);

    assert.deepEqual(rows.map((r) => r.style.display), ['none', '']);
    assert.equal(table.count, 1);
});

/** The real re-filter step, which the harness above replaces with a counter. */
function positionsTableUpdate() {
    const window = {};
    new Function('window', 'document', read('../../resources/js/pages/account-positions.js'))(window, {});

    return window.posTable({ sortKey: 'closed', per: 10 }).update;
}

/** A backtesting console with one listing per given flag set. */
function backtestConsole(symbols = []) {
    const window = { scrollTo() {} };
    new Function('window', 'hubUiFetch', read('../../resources/js/pages/backtesting.js'))(window, async () => ({ ok: false, data: {} }));

    return window.btConsole({
        symbols, defaults: {}, timeframes: ['1d'], routes: {},
        envelope: { margin: '5000', leverage: 20, totalLimitOrders: 4, multipliers: [], approveStopsBelow: 5, rejectStopsAbove: 10 },
    });
}

test('the backtest proposal never recommends on no evidence or a thin sample', () => {
    const page = backtestConsole();
    const verb = (totals) => {
        page.result = { rows: [], totals, meta: {} };

        return page.proposal.verb;
    };

    assert.equal(verb({ inconclusive: 3, candles: 500 }), 'Cannot recommend — nothing simulated');
    assert.equal(verb({ tp_market_only: 20, candles: 20 }), 'Thin sample — review manually');
    assert.equal(verb({ tp_market_only: 200, stops: 0, candles: 200 }), 'Recommend approve');
});

test('the token list filters narrow each other', () => {
    const listing = (token, rank, immediateTradeable) => ({ token, quote: 'USDT', rank, immediateTradeable, status: null });
    const page = backtestConsole([listing('AAA', 5, true), listing('BBB', 500, true), listing('CCC', 8, false), listing('DDD', null, true)]);
    page.filters.top100 = true;
    page.filters.immediateTradeable = true;

    assert.deepEqual(page.filteredSymbols.map((s) => s.token), ['AAA']);
    assert.equal(page.countTop100, 2);
});

test('candle coverage reads complete only when fresh, gapless and two years deep', () => {
    const page = backtestConsole();
    const full = { earliest: '2000-01-01 00:00', is_fresh: true, holes: 0, candles: 900, contiguity: 100 };
    const young = { ...full, earliest: new Date().toISOString().slice(0, 10) + ' 00:00' };

    assert.equal(page.coverageHealthy(full), true);
    assert.equal(page.coverageLabel(young), 'Thin history — 900 candles');
    assert.equal(page.coverageHealthy(young), false);
    assert.equal(page.coverageHealthy({ ...full, holes: 2 }), false);
    assert.equal(page.coverageHealthy({ ...full, is_fresh: false }), false);
    assert.equal(page.relativeAge(null), '—');
});

test('the processing filter keeps the classes that show a running count', () => {
    const window = {};
    new Function('window', read('../../resources/js/pages/engine.js'))(window);
    const page = window.enginePage({}, {});
    page.fleet = { default: { rows: [
        { class: 'Parent', is_parent: true, states: { Running: 1 } },
        { class: 'Idle', states: { Pending: 2 } },
    ] } };
    page.onlyProcessing = true;

    assert.deepEqual(page.fleetRows('default').map((r) => r.class), ['Parent']);
});

test('a top-up submits its form once, through the browser checks', () => {
    const window = {};
    const timers = [];
    new Function('window', 'document', 'setTimeout', read('../../resources/js/pages/billing.js'))(window, {}, (run) => timers.push(run));
    const page = window.billingPage({});
    let submitted = 0;
    page.$refs = { topUpForm: { requestSubmit: () => { submitted++; } } };
    page._timers = [];
    page.belowMin = () => false;
    page.amtNum = () => 50;

    page.topUpGo();
    page.topUpGo();

    assert.equal(submitted, 1);
});

test('money moved in or out never counts as monthly return', () => {
    const window = {};
    new Function('window', 'fetch', read('../../resources/js/pages/projections.js'))(window, async () => ({}));
    const model = window.projectionsPage([{ id: 1, name: 'First', exchange: 'Binance' }], 1, '/projections/data');
    const now = new Date();
    const month = (year) => {
        model.ym = { year, month: now.getUTCMonth() };
        // The wallet doubled by a deposit; the engine's daily rates chain to 2%.
        model.fetched = {
            current_wallet: '2000', month_start_wallet: '1000', realized_roi_pct: '2', actuals: {},
            scenarios: { pessimistic_pct: '0', neutral_pct: '0', optimistic_pct: '0' },
        };

        return model.buildMonth();
    };

    assert.equal(Number(month(now.getUTCFullYear()).monthlyPct.toFixed(6)), 2);
    assert.equal(Number(month(now.getUTCFullYear() - 1).monthlyPct.toFixed(6)), 2);
    assert.equal(month(now.getUTCFullYear() - 1).realizedPct, 2);
});
