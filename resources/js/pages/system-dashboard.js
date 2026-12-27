// Fleet-overview state: seeded server-side with the same payload the poll
// returns, so there is no loading flash and every panel swaps wholesale on
// each tick. A section the server could not read arrives as null.
import { fleetHealth } from './fleet-health.js';
import { pollSignal, syncLabel } from './polling.js';

export const systemDash = (dataUrl, initial) => ({
    ...fleetHealth,

    ov: initial,
    loading: false,
    syncedAt: null,
    syncFailed: false,
    _timer: null,
    _settle: null,

    init() {
        this.syncedAt = Date.now();
        this._timer = setInterval(() => { if (! document.hidden) this.refresh(); }, 10000);
    },
    destroy() {
        clearInterval(this._timer);
        clearTimeout(this._settle);
        this._timer = null;
    },
    async refresh() {
        if (this.loading) return;
        this.loading = true;
        try {
            const res = await window.hubUiFetch(dataUrl, { signal: pollSignal() });
            if (res.ok) {
                this.ov = res.data;
                this.syncedAt = Date.now();
            }
            this.syncFailed = ! res.ok;
        } finally {
            // Grace so the header spin registers on fast responses.
            clearTimeout(this._settle);
            this._settle = setTimeout(() => { this.loading = false; }, 450);
        }
    },
    syncText() {
        return syncLabel('Auto-sync · 10s', this.syncFailed, this.syncedAt);
    },

    // ---------- formatting ----------
    fmtInt(v) {
        return (v === null || v === undefined) ? '—' : Number(v).toLocaleString('en-US');
    },
    fmtMoney(v) {
        if (v === null || v === undefined) return '—';
        const n = Number(v);
        const abs = Math.abs(n);
        if (abs >= 1e6) return '$' + (n / 1e6).toFixed(2) + 'M';
        if (abs >= 1e4) return '$' + (n / 1e3).toFixed(1) + 'k';
        return '$' + n.toLocaleString('en-US', { maximumFractionDigits: 2 });
    },
    fmtDelta(v) {
        return (v >= 0 ? '+' : '−') + Math.abs(v).toFixed(1) + '%';
    },
    throughputPct(f) {
        if (!f) return 0;
        const total = f.processing + f.pending;
        return total > 0 ? Math.round((f.processing / total) * 100) : 0;
    },
    sparkPath(data, w, h) {
        if (!Array.isArray(data) || data.length < 2) return '';
        const min = Math.min(...data);
        const max = Math.max(...data);
        const range = (max - min) || 1;
        return 'M ' + data.map((v, i) =>
            `${((i / (data.length - 1)) * w).toFixed(2)},${(h - ((v - min) / range) * h).toFixed(2)}`
        ).join(' L ');
    },

    // ---------- headline counts ----------
    signupsLabel() {
        const n = this.ov.kpis.traders.signups_24h;
        return n === null ? '24H · SIGNUPS —' : `24H · +${n} SIGNUPS`;
    },
    accountsLabel() {
        const n = this.ov.kpis.capital.accounts;
        return n === null ? 'AUM · ACCOUNTS —' : `AUM · ${n} ACCOUNT${n === 1 ? '' : 'S'}`;
    },
    paymentsLabel() {
        const n = this.ov.revenue.topups_count;
        return n === null ? '—' : `${n} payment${n === 1 ? '' : 's'}`;
    },

    // ---------- market regime ----------
    regimeBands: ['calm', 'elevated', 'fragile', 'critical'],
    regimeMeta(band) {
        const map = {
            calm:     { label: 'CALM',     color: 'var(--bsi-calm)' },
            elevated: { label: 'ELEVATED', color: 'var(--bsi-watch)' },
            fragile:  { label: 'FRAGILE',  color: 'var(--bsi-elevated)' },
            critical: { label: 'CRITICAL', color: 'var(--bsi-blackswan)' },
        };
        return map[band] ?? { label: 'NO SIGNAL', color: 'var(--fg-mute)' };
    },
    regimeIdx() {
        return this.regimeBands.indexOf(this.ov.regime?.band);
    },
    regimeStale() {
        const regime = this.ov.regime;
        return Boolean(regime && ! regime.unavailable && regime.score !== null && regime.is_stale);
    },
    regimePosture() {
        return this.ov.regime?.unavailable ? 'Regime reading unavailable' : this.ov.regime?.posture;
    },

    // ---------- fleet ----------
    fleetCounts() {
        const c = { online: 0, stale: 0, missing: 0 };
        (this.ov.fleet || []).forEach((f) => { c[f.status] = (c[f.status] || 0) + 1; });
        return c;
    },
    fleetSummary() {
        if (this.ov.fleet === null) return 'unavailable';
        const c = this.fleetCounts();
        return `${c.online} online · ${c.stale} stale · ${c.missing} missing`;
    },
    statusMeta(status) {
        if (status === 'online') return { label: 'ONLINE', color: 'var(--pnl-up-fg)' };
        if (status === 'stale') return { label: 'STALE', color: 'var(--warn)' };
        return { label: 'MISSING', color: 'var(--danger)' };
    },

    // ---------- deploy ----------
    deployPct() {
        const d = this.ov.deploy;
        return d && d.reporting > 0 ? Math.round((d.on_latest / d.reporting) * 100) : 0;
    },
    laggingLabel() {
        const rows = this.ov.deploy?.lagging || [];
        if (!rows.length) return '';
        return rows.map((r) => `${r.hostname} on ${r.version}`).join(' · ');
    },

    // ---------- venues ----------
    venueMeta(status) {
        const map = {
            operational: { label: 'Operational', color: 'var(--pnl-up-fg)', pulse: false },
            degraded:    { label: 'Degraded',    color: 'var(--warn)',      pulse: true },
            down:        { label: 'Down',        color: 'var(--danger)',    pulse: true },
            idle:        { label: 'Idle',        color: 'var(--fg-mute)',   pulse: false },
        };
        return map[status] ?? map.idle;
    },
    degradedCount() {
        return (this.ov.venues || []).filter((v) => v.status === 'degraded' || v.status === 'down').length;
    },
    venueSummary() {
        return this.ov.venues === null ? 'unavailable' : `${this.ov.venues.length} venues · ${this.degradedCount()} degraded`;
    },

    // ---------- incidents ----------
    sevColor(sev) {
        return {
            warn: 'var(--warn)',
            good: 'var(--pnl-up-fg)',
            bad: 'var(--danger)',
            mute: 'var(--fg-mute)',
        }[sev] ?? 'var(--fg-mute)';
    },
});

if (typeof window !== 'undefined') window.systemDash = systemDash;
