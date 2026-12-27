import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const script = readFileSync(new URL('../../resources/js/pages/trader-dashboard.js', import.meta.url), 'utf8');

function dashboard(answer) {
    const window = { innerWidth: 1400 };
    const storage = { getItem: () => null, setItem: () => {}, removeItem: () => {} };
    new Function('window', 'document', 'fetch', 'hubUiFetch', 'localStorage', 'setTimeout', script)(
        window, { hidden: false }, async () => answer(), async () => ({}), storage, () => 0,
    );

    return window.dashPage({ kpis: {}, positions: [], bscs: {} }, [{ id: 1, is_trading: true }], 1, '/data', {});
}

const reply = (account = {}) => ({ ok: true, json: async () => ({ kpis: {}, positions: [], account }) });

test('a failed or refused poll marks the dashboard as not updating until one succeeds', async () => {
    let answer = () => ({ ok: false, status: 401 });
    const page = dashboard(() => answer());

    await page.refresh();
    assert.equal(page.stale, true);

    answer = () => reply();
    await page.refresh();
    assert.equal(page.stale, false);

    answer = () => { throw new Error('offline'); };
    await page.refresh();
    assert.equal(page.stale, true);
});

test('the account dot follows the polled trading state', async () => {
    const page = dashboard(() => reply({ id: 1, is_trading: false }));

    await page.refresh();

    assert.equal(page.account().is_trading, false);
});

test('a falling sparkline is not drawn in the gain colour', () => {
    const page = dashboard(() => reply());

    assert.equal(page.spark([1, 2, 3]).tone, 'var(--pnl-up-fg)');
    assert.equal(page.spark([3, 2, 1]).tone, 'var(--pnl-down-fg)');
});

test('the account header note follows a saved connection result', async () => {
    const app = read('../../resources/js/app.js');
    const window = {
        hubUiFetch: async () => ({
            ok: true,
            data: { account: { has_credentials: true, is_active: true, disabled_reason: null, can_trade: true, connectivity_health: {} } },
        }),
    };
    new Function('window', 'setTimeout', 'clearTimeout', app.slice(app.indexOf('window.acctCard ='), app.indexOf('Livewire.start()')))(
        window, () => 0, () => {},
    );
    const card = window.acctCard({
        accountId: 1, hasCredentials: true, isActive: false, note: 'Inactive', connectivityHealth: {},
        servers: [], cfg: {}, urls: { save: '/save' },
    });
    card.phase = 'ok';
    card.testedBlockUuid = 'block';

    await card.saveConn();

    assert.equal(card.note, 'Active');
});
