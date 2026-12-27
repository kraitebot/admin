// Infrastructure page: one tile per server, merged from the fleet heartbeat
// (this page's own feed) and the server-rendered egress-IP allowlist
// (`egress` = { hostname: ip }), plus the platform-wide dispatcher pulse and
// slow-query strip (the health feed).
import { fleetHealth } from './fleet-health.js';
import { pollSignal, syncLabel } from './polling.js';

const DISPATCH_STATES = {
    running: { label: 'Running', color: 'var(--pnl-up-fg)' },
    paused: { label: 'Paused', color: 'var(--warn)' },
    stalled: { label: 'Stalled', color: 'var(--danger)' },
    unavailable: { label: 'Unavailable', color: 'var(--fg-mute)' },
};

export const infraPage = (dataUrl, healthUrl, egress, initial = {}) => ({
    ...fleetHealth,

    fleet: initial.fleet ?? [],
    control: initial.control ?? null,
    loaded: Array.isArray(initial.fleet),
    loadedHealth: Boolean(initial.control),
    loading: false,
    syncedAt: null,
    syncFailed: false,
    copied: null,
    copiedAll: false,
    copyFailed: null,
    _timer: null,
    _copyTimer: null,
    _copyAllTimer: null,
    _destroyed: false,

    init() {
        this.refresh();
        this._timer = setInterval(() => { if (! document.hidden) this.refresh(); }, 15000);
    },
    destroy() {
        this._destroyed = true;
        clearInterval(this._timer);
        clearTimeout(this._copyTimer);
        clearTimeout(this._copyAllTimer);
        this._timer = null;
    },
    async refresh() {
        if (this.loading) return;
        this.loading = true;
        try {
            const [data, health] = await Promise.all([this.read(dataUrl), this.read(healthUrl)]);
            const fleetRead = Array.isArray(data?.fleet);

            if (fleetRead) {
                this.fleet = data.fleet;
                this.loaded = true;
                this.syncedAt = Date.now();
            }
            if (health !== null) {
                this.control = health;
                this.loadedHealth = true;
            }
            this.syncFailed = ! fleetRead || health === null;
        } finally {
            this.loading = false;
        }
    },
    // The decoded feed, or null when it could not be read.
    async read(url) {
        // A redirect or error page comes back as { error }, never as a feed.
        const res = await window.hubUiFetch(url, { signal: pollSignal(), toastOnError: false });

        return res.ok && res.data.error === undefined ? res.data : null;
    },
    syncText() {
        return syncLabel('Auto-sync · 15s', this.syncFailed, this.syncedAt);
    },

    // ---- fleet ----
    counts() {
        const c = { online: 0, stale: 0, missing: 0 };
        this.fleet.forEach((f) => { c[f.status] = (c[f.status] || 0) + 1; });
        return c;
    },
    attention() {
        const c = this.counts();
        return c.stale + c.missing;
    },
    fleetSummary() {
        if (this.loaded) return `${this.counts().online} reachable · ${this.attention()} need attention`;

        return this.syncFailed ? 'unavailable' : 'loading…';
    },
    statusMeta(status) {
        if (status === 'online') return { label: 'REACHABLE', color: 'var(--pnl-up-fg)' };
        if (status === 'stale') return { label: 'STALE', color: 'var(--warn)' };
        return { label: 'UNREACHABLE', color: 'var(--danger)' };
    },

    // ---- platform strip ----
    dispatch() {
        if (! this.loadedHealth) return { label: '…', color: 'var(--fg-mute)' };

        return DISPATCH_STATES[this.control?.step_dispatcher?.state] ?? DISPATCH_STATES.unavailable;
    },
    tickLabel() {
        if (! this.loadedHealth) return '…';

        const age = this.control?.step_dispatcher?.last_tick_age_seconds;

        return age === null || age === undefined ? 'no tick' : `tick ${this.ageHuman(age)} ago`;
    },
    slowCount() {
        return this.control?.slow_queries?.last_hour_count ?? null;
    },

    // ---- egress allowlist (server-rendered apiable roster) ----
    isAllowlisted(node) {
        return Object.prototype.hasOwnProperty.call(egress, node.hostname);
    },
    egressCount() {
        return Object.keys(egress).length;
    },
    // True only when the clipboard really took the text.
    async writeClipboard(text) {
        if (! navigator.clipboard) return false;

        return navigator.clipboard.writeText(text).then(() => true, () => false);
    },
    async copyIp(node) {
        const done = await this.writeClipboard(node.ip_address ?? '');
        if (this._destroyed) return;

        clearTimeout(this._copyTimer);
        this.copied = done ? node.hostname : null;
        this.copyFailed = done ? null : node.hostname;
        this._copyTimer = setTimeout(() => { this.copied = null; this.copyFailed = null; }, 1400);
    },
    async copyAllEgress() {
        const done = await this.writeClipboard(Object.values(egress).join('\n'));
        if (this._destroyed) return;

        clearTimeout(this._copyAllTimer);
        this.copiedAll = done;
        this.copyFailed = done ? null : 'all';
        this._copyAllTimer = setTimeout(() => { this.copiedAll = false; this.copyFailed = null; }, 1400);
    },
});

if (typeof window !== 'undefined') window.infraPage = infraPage;
