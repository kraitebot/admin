// Fleet positions: collapsed account rows poll globally every 10s; each
// EXPANDED account additionally refreshes its own longs/shorts. Alpha-path
// triage bands: green <= 50, yellow 50-85, red >= 85. A failed read never
// replaces what is on screen and is never shown as an empty book.
import { pollSignal, syncLabel } from './polling.js';

export const positionsPage = (urls, initial) => ({
    accounts: initial.accounts ?? [],
    accountsLoaded: initial.accounts !== null,
    expanded: {},                       // account id -> { tab, data, loading, failed, seq }
    loading: false,
    syncedAt: null,
    syncFailed: initial.accounts === null,
    _sequence: 0,
    _timer: null,
    _settle: null,

    init() {
        if (this.accountsLoaded) this.syncedAt = Date.now();
        this._timer = setInterval(() => { if (! document.hidden) this.tick(); }, 10000);
    },
    destroy() {
        clearInterval(this._timer);
        clearTimeout(this._settle);
        this._timer = null;
    },
    async tick() {
        if (this.loading) return;
        this.loading = true;
        try {
            const jobs = [this.loadAccounts()];
            for (const id of Object.keys(this.expanded)) {
                jobs.push(this.loadAccount(id));
            }
            await Promise.all(jobs);
        } finally {
            clearTimeout(this._settle);
            this._settle = setTimeout(() => { this.loading = false; }, 450);
        }
    },
    async loadAccounts() {
        const res = await window.hubUiFetch(urls.data, { signal: pollSignal() });
        const read = res.ok && Array.isArray(res.data.accounts);

        if (read) {
            this.accounts = res.data.accounts;
            this.accountsLoaded = true;
            this.syncedAt = Date.now();
        }
        this.syncFailed = ! read;
    },

    toggle(acc) {
        if (this.expanded[acc.id]) {
            delete this.expanded[acc.id];
            return;
        }
        this.expanded[acc.id] = { tab: 'shorts', data: null, loading: true, failed: false, seq: 0 };
        this.loadAccount(acc.id);
    },
    async loadAccount(id) {
        const slot = this.expanded[id];
        if (!slot) return;
        const seq = ++this._sequence;
        slot.seq = seq;

        const res = await window.hubUiFetch(urls.account.replace('__ID__', id), { signal: pollSignal() });

        // Closed, reopened, or overtaken by a newer request: drop this answer.
        const current = this.expanded[id];
        if (!current || current.seq !== seq) return;

        if (res.ok) current.data = res.data;
        current.failed = ! res.ok;
        current.loading = false;
    },
    retry(id) {
        if (!this.expanded[id]) return;
        this.expanded[id].failed = false;
        this.expanded[id].loading = this.expanded[id].data === null;
        this.loadAccount(id);
    },
    syncText() {
        return syncLabel('Auto-sync · 10s', this.syncFailed, this.syncedAt);
    },

    // ---------- formatting ----------
    fmtMoney(v) {
        if (v === null || v === undefined) return '—';
        const n = Number(v);
        const sign = n < 0 ? '−' : '';
        return `${sign}$${Math.abs(n).toLocaleString('en-US', { maximumFractionDigits: 2, minimumFractionDigits: 2 })}`;
    },
    // PnL comes from the last stored balance snapshot, so it carries its age.
    pnlLabel(acc) {
        const s = acc.pnl_age_seconds;
        if (acc.pnl === null || s === null || s === undefined) return 'current pnl';
        const age = s < 60 ? s + 's' : (s < 3600 ? Math.floor(s / 60) + 'm' : (s < 86400 ? Math.floor(s / 3600) + 'h' : Math.floor(s / 86400) + 'd'));

        return `pnl · ${age} ago`;
    },
    bandColor(band) {
        return { green: 'var(--pnl-up-fg)', yellow: 'var(--warn)', red: 'var(--danger)' }[band] ?? 'var(--fg-mute)';
    },
    // Compact price labels for the ladder ticks: sensible digits per
    // magnitude, no trailing-zero noise.
    fmtPrice(v) {
        const n = Number(v);
        if (!isFinite(n)) return '';
        const digits = n >= 1000 ? 1 : (n >= 10 ? 2 : (n >= 0.1 ? 4 : 6));
        return String(parseFloat(n.toFixed(digits)));
    },
    marginColor(ratio) {
        if (ratio === null || ratio === undefined) return 'var(--fg-mute)';
        return ratio >= 50 ? 'var(--danger)' : (ratio >= 20 ? 'var(--warn)' : 'var(--fg-1)');
    },
    pnlColor(v) {
        if (v === null || v === undefined) return 'var(--fg-mute)';
        return v < 0 ? 'var(--pnl-down-fg)' : 'var(--pnl-up-fg)';
    },
    tabRows(id) {
        const slot = this.expanded[id];
        if (!slot?.data) return [];
        return slot.tab === 'shorts' ? slot.data.shorts : slot.data.longs;
    },
});

if (typeof window !== 'undefined') window.positionsPage = positionsPage;
