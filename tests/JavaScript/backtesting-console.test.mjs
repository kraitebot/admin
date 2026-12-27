import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../resources/js/pages/backtesting.js', import.meta.url), 'utf8');

const deferred = () => {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });

    return { promise, resolve };
};

const listing = (id, symbolId, token, quote = 'USDT') => ({
    id, symbolId, token, quote, rank: id, status: null, decidedAt: null, gapL: '4', gapS: '5',
    liveTp: '', liveSl: '', immediateTradeable: true,
});

const runResult = { ok: true, data: { result: { rows: [], totals: { tp_market_only: 200, candles: 200 }, meta: {} }, pair: 'AAAUSDT' } };

/** A console with a fake server: each request is recorded and answered by `answer`. */
const mount = (answer = () => undefined) => {
    const calls = [];
    const fetcher = async (url, options = {}) => {
        calls.push({ url, body: options.body });
        const custom = answer(url, options);
        if (custom !== undefined) return custom;
        if (url === 'run') return runResult;
        if (url === 'ensure') return { ok: false, data: {} };

        return { ok: true, data: { backtesting_review_status: 'approved', backtesting_reviewed_at: '2026-01-01T00:00:00Z' } };
    };
    const window = { scrollTo() {} };
    new Function('window', 'hubUiFetch', script)(window, fetcher);

    const page = window.btConsole({
        symbols: [listing(1, 10, 'AAA'), listing(2, 10, '1000AAA', 'USDC'), listing(3, 30, 'CCC')],
        defaults: { tp_percent: '0.4', sl_percent: '3' },
        timeframes: ['1h', '1d'],
        envelope: { margin: '5000', leverage: 20, totalLimitOrders: 4, multipliers: ['2', '2', '2', '2'], approveStopsBelow: 5, rejectStopsAbove: 10 },
        routes: { run: 'run', ensure: 'ensure', status: 'status', toggle: 'toggle', ai: 'ai', fetch: 'fetch', adjust: 'adjust', verify: 'verify' },
    });
    page.$root = { closest: () => ({ scrollTo() {} }) };
    page.flashToast = (text, kind) => { page.toast = { text, kind }; };

    return { page, calls };
};

const sent = (calls, url) => calls.filter((call) => call.url === url).map((call) => call.body);

test('approve is offered only while the form matches the run, and sends what was run', async () => {
    const { page, calls } = mount();
    page.selectToken(page.symbols[0]);
    await page.doRun();

    assert.equal(page.configMatchesResult, true);

    page.cfg.sl = '12';
    assert.equal(page.configMatchesResult, false);
    await page.submitDecision(true);
    assert.equal(sent(calls, 'toggle').length, 0);

    page.cfg.sl = '3';
    page.selectTimeframe('1h');
    assert.equal(page.configMatchesResult, false);
    await page.submitDecision(true);
    assert.equal(sent(calls, 'toggle').length, 0);

    page.selectTimeframe('1d');
    page.advanceToNextToken = () => false;
    await page.submitDecision(true);
    assert.deepEqual(sent(calls, 'toggle'), [{
        exchange_symbol_id: 1, approve: true, timeframe: '1d',
        gap_long_percent: 4, gap_short_percent: 5, tp_percent: 0.4, sl_percent: 3,
    }]);
});

test('a decision in flight locks the page, and marks only the decided token', async () => {
    const save = deferred();
    const { page, calls } = mount((url) => (url === 'toggle' ? save.promise : undefined));
    page.selectToken(page.symbols[0]);
    await page.doRun();
    page.advanceToNextToken = () => false;

    const decision = page.submitDecision(true);
    page.selectToken(page.symbols[2]);
    page.selectTimeframe('1h');
    page.submitDecision(true);

    assert.equal(page.selId, 1);
    assert.equal(page.tf, '1d');
    assert.equal(sent(calls, 'toggle').length, 1);

    save.resolve({ ok: true, data: { backtesting_review_status: 'approved', backtesting_reviewed_at: 'now' } });
    await decision;

    // Every listing of the same token, whatever its ticker, and no other.
    assert.deepEqual(page.symbols.map((s) => s.status), ['approved', 'approved', null]);
});

test('an AI answer arriving after the token changed is dropped', async () => {
    const answer = deferred();
    const { page } = mount((url) => (url === 'ai' ? answer.promise : undefined));
    page.selectToken(page.symbols[0]);
    await page.doRun();

    const asking = page.doAI();
    page.selectToken(page.symbols[2]);
    answer.resolve({ ok: true, data: { insights: 'about AAA', model: 'm' } });
    await asking;

    assert.deepEqual(page.ai, { loading: false, text: null, model: null });
});

test('leaving the page during coverage polling stops the poll and runs nothing', async () => {
    const poll = deferred();
    const { page, calls } = mount((url) => {
        if (url === 'ensure') return { ok: true, data: { block_uuid: 'b' } };
        if (url.startsWith('status')) return poll.promise;

        return undefined;
    });
    page.selectToken(page.symbols[0]);

    const running = page.doRun();
    await new Promise((done) => setImmediate(done));
    page.destroy();
    poll.resolve({ ok: true, data: { state: 'done', ready: true } });
    await running;

    assert.equal(sent(calls, 'run').length, 0);
    assert.equal(calls.filter((call) => call.url.startsWith('status')).length, 1);
});

test('a fetch with a failed source is not reported as a success', async () => {
    const partial = { ok: true, data: { message: 'x', taapi: { inserted: 1 }, rest_error: 'down', coverage: {} } };
    const clean = { ok: true, data: { message: 'x', taapi: { inserted: 1 }, coverage: {} } };

    for (const [reply, warn] of [[partial, true], [clean, false]]) {
        const { page } = mount((url) => (url === 'fetch' ? reply : undefined));
        page.selectToken(page.symbols[0]);
        await page.doFetch();

        assert.equal(page.fetchReport.warn, warn);
        assert.equal(page.toast.kind, warn ? 'warn' : 'ok');
    }
});

test('a token without stored gaps sends empty gaps to the adjustment search', async () => {
    const { page, calls } = mount((url) => (url === 'adjust' ? { ok: true, data: { candidates: [], best: null } } : undefined));
    page.selectToken(page.symbols[0]);
    page.cfg.gapL = '';
    page.cfg.gapS = '';
    await page.suggestAdjustment();

    assert.equal(sent(calls, 'adjust')[0].gap_long_percent, null);
    assert.equal(sent(calls, 'adjust')[0].gap_short_percent, null);
});

test('a status the console does not know renders as not reviewed', () => {
    const { page } = mount();

    assert.equal(page.reviewMeta('pending').label, 'Not reviewed');
});

test('no run starts while an adjustment search is still answering', async () => {
    const search = deferred();
    const { page, calls } = mount((url) => (url === 'adjust' ? search.promise : undefined));
    page.selectToken(page.symbols[0]);

    const searching = page.suggestAdjustment();
    await page.doRun();
    assert.equal(sent(calls, 'run').length, 0);

    search.resolve({ ok: true, data: { candidates: [], best: null } });
    await searching;
    await page.doRun();
    assert.equal(sent(calls, 'run').length, 1);
});
