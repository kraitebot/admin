import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// Runs the billing page's script with the browser stood in for.
const view = readFileSync(new URL('../../resources/views/billing.blade.php', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../resources/js/pages/billing.js', import.meta.url), 'utf8');

const ledgerRow = (id, type, amount) => ({ id, type, amount, balance: null, date: 'Jan 1', desc: type });

function load(cfg = {}, fetch = async () => ({ ok: false })) {
    const listeners = new Map();
    const intervals = new Set();
    let nextInterval = 0;
    const window = { hubUiFetch: fetch };
    const document = {
        hidden: false,
        addEventListener: (name, fn) => listeners.set(name, fn),
        removeEventListener: (name, fn) => {
            if (listeners.get(name) === fn) listeners.delete(name);
        },
    };

    new Function('window', 'document', 'setInterval', 'clearInterval', 'clearTimeout', script)(
        window,
        document,
        () => {
            intervals.add(++nextInterval);
            return nextInterval;
        },
        (id) => intervals.delete(id),
        () => {},
    );

    const page = window.billingPage({ walletStatusUrl: '/billing/wallet-status', ...cfg });

    return { page, window, document, listeners, intervals };
}

test('a decimal comma is read as a decimal mark, never dropped', () => {
    const { page } = load();
    const cases = {
        '12,50': 12.5,
        '12.50': 12.5,
        '75': 75,
        '1,250.00': 1250,
        '1.250,50': 1250.5,
        '1,250,000': 1250000,
        '12,': 12,
        '1,250': 0,
        '75.5.5': 0,
        '1,2,3': 0,
        '': 0,
    };

    for (const [typed, value] of Object.entries(cases)) {
        assert.equal(page.parseAmount(typed), value, typed);
    }

    page.amount = '1,250';
    assert.equal(page.unclearAmount(), true);
});

test('a poll applies the new wallet state and announces only new top-ups', async () => {
    const state = {
        view: 'active',
        plan: 'basic',
        wallet: 100,
        trialSecs: 0,
        renewalLabel: 'Feb 1, 2027',
        daysLeft: 30,
        freeSwitch: false,
        prorationRefund: 12,
        readOnlyReason: null,
        minimumTopUp: 20,
        ledger: [ledgerRow(3, 'credit_topup', 75), ledgerRow(2, 'debit_subscription', -30), ledgerRow(1, 'credit_topup', 25)],
    };
    const { page } = load(
        { view: 'read-only', wallet: 0, ledger: [ledgerRow(1, 'credit_topup', 25)] },
        async () => ({ ok: true, data: { billing: state } }),
    );

    await page.refresh();

    assert.equal(page.wallet, 100);
    assert.equal(page.view, 'active');
    assert.equal(page.credited, 75);
    assert.equal(page.ledger.length, 3);
    assert.equal(page.stale, false);
});

test('a failed poll keeps the figures and stops calling them live', async () => {
    for (const fetch of [async () => ({ ok: false, status: 500 }), async () => { throw new Error('offline'); }]) {
        const { page } = load({ wallet: 40 }, fetch);

        await page.refresh();

        assert.equal(page.wallet, 40);
        assert.equal(page.stale, true);
    }
});

test('one poll runs at a time and nothing is applied after leaving the page', async () => {
    let calls = 0;
    let answer;
    const { page, listeners, intervals } = load({ wallet: 40 }, () => {
        calls++;
        return new Promise((resolve) => { answer = resolve; });
    });

    page.init();
    const first = page.refresh();
    await page.refresh();
    assert.equal(calls, 1);

    page.destroy();
    assert.equal(listeners.size, 0);
    assert.equal(intervals.size, 0);

    answer({ ok: true, data: { billing: { wallet: 999, ledger: [] } } });
    await first;
    assert.equal(page.wallet, 40);
});
