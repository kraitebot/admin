import './livewire-config';
import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
import { createThemeStore } from './theme';
import { installPageFade } from './page-fade';
import './pages/system-dashboard';
import './pages/system-infra';
import './pages/system-positions';
import './pages/backtesting';
import './pages/trader-dashboard';
import './pages/projections';
import './pages/billing';
import './pages/engine';
import './pages/account-positions';
import './pages/sql-workbench';

// NOTE: no separate @alpinejs/* plugin imports — Livewire's bundle already
// registers collapse, persist, morph, focus, etc. on start. Adding our own
// copies would double-register them.
window.Alpine = Alpine;

Alpine.store('theme', createThemeStore(window.localStorage));

// ---------------------------------------------------------------------------
// Rail active state — a GLOBAL Alpine store + module-level handlers, NOT
// per-component x-data. The rail is persisted across wire:navigate swaps and
// Alpine re-initializes it after each swap, stacking listeners bound to stale
// closures; instance state desyncs (the source of the vanishing-link bugs).
// A store + functions defined once here are immune to re-init counts.
// ---------------------------------------------------------------------------
Alpine.store('rail', {
    activeId: null,
    hl: null,
    drawerOpen: false,
    openSection: null,
    toggleSection(id) {
        const opening = this.openSection !== id;
        this.openSection = opening ? id : null;
        const measure = () => {
            const active = this.openSection === id
                ? railNav()?.querySelector(`a[data-id='${this.activeId}']`) || null
                : null;
            railMeasure(active);
        };

        requestAnimationFrame(() => requestAnimationFrame(measure));
        setTimeout(measure, 300);
    },
});

// ---------------------------------------------------------------------------
// Global help/explainer store. Backs the reusable `<x-ui.help-dot>` [?] dots
// and the single `<x-ui.help-modal>` rendered once in the app layout — so any
// page gets a help popup with zero per-page boilerplate. Two content modes:
//   - inline:   $store.help.showInline(title, body)   (help-dot title/body props)
//   - registry: page calls register({ key: {t,s,b} }), help-dot topic="key"
// `renderMd` is the same lightweight markdown renderer the backtesting console
// used before it was hoisted here.
// ---------------------------------------------------------------------------
Alpine.store('help', {
    open: false,
    title: '',
    body: '',
    registry: {},
    register(map) { Object.assign(this.registry, map || {}); },
    show(topic) {
        const m = this.registry[topic];
        if (!m) { return; }
        this.title = m.t || '';
        this.body = m.b || '';
        this.open = true;
    },
    showInline(title, body) {
        this.title = title || '';
        this.body = body || '';
        this.open = true;
    },
    close() { this.open = false; },
    renderMd(src) {
        if (!src) return '';
        const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        // Text inside backticks is code: set aside while the emphasis marks are
        // applied, so an underscore in a name never turns into italics.
        const inl = (t) => {
            const codes = [];

            return esc(t)
                .replace(/`([^`]+)`/g, (_, code) => '\u0000' + (codes.push(code) - 1) + '\u0000')
                .replace(/\*\*([^*]+)\*\*/g, '<strong class="font-semibold text-fg-1">$1</strong>')
                .replace(/(^|[^*])\*([^*]+)\*/g, '$1<em class="italic text-fg-2">$2</em>')
                .replace(/_([^_]+)_/g, '<em class="italic text-fg-mute">$1</em>')
                .replace(/\u0000(\d+)\u0000/g, (_, i) => '<code class="font-mono text-[11.5px] px-1 py-[1px] rounded-r2 bg-surface-3 text-accent">' + codes[i] + '</code>');
        };
        const li = (body) => {
            const m = body.match(/^\*\*([^*]+?):?\*\*\s*[—–:-]?\s*([\s\S]*)$/);
            if (m && m[2].trim()) {
                return '<li class="flex gap-2.5"><span class="font-mono text-[9px] font-bold tracking-[0.06em] uppercase text-fg-3 leading-tight mt-[3px] w-[74px] flex-shrink-0">' + esc(m[1]) + '</span><span class="text-[12.5px] text-fg-2 leading-normal min-w-0">' + inl(m[2]) + '</span></li>';
            }
            return '<li class="flex gap-2"><span class="text-accent flex-shrink-0 mt-[1px]">·</span><span class="text-[12.5px] text-fg-2 leading-normal min-w-0">' + inl(body) + '</span></li>';
        };
        const lines = src.split('\n'); const out = []; let list = null;
        const flush = () => { if (list) { out.push('<ul class="flex flex-col gap-[5px] mt-1 mb-2 pl-0.5">' + list.join('') + '</ul>'); list = null; } };
        lines.forEach((raw) => {
            const ln = raw.replace(/^[ \t]+/, '');
            if (/^(\s*[-*_]){3,}\s*$/.test(ln)) { flush(); out.push('<div class="my-3 border-t border-line-soft"></div>'); }
            else if (/^###\s+/.test(ln)) { flush(); out.push('<h5 class="font-mono text-[10px] font-bold tracking-[0.1em] uppercase text-fg-mute mt-3 mb-1">' + inl(ln.replace(/^###\s+/, '')) + '</h5>'); }
            else if (/^##\s+/.test(ln)) { flush(); out.push('<h4 class="font-sans font-bold text-[14px] text-fg-1 mt-4 first:mt-0 mb-2 pb-1 border-b border-line-soft">' + inl(ln.replace(/^##\s+/, '')) + '</h4>'); }
            else if (/^\d+\.\s+/.test(ln)) { flush(); const m = ln.match(/^(\d+)\.\s+(.*)$/); out.push('<div class="flex gap-2.5 items-baseline mt-3 first:mt-0"><span class="font-mono text-[11px] font-bold text-accent flex-shrink-0">' + m[1] + '</span><span class="text-[12.5px] font-semibold text-fg-1 leading-snug min-w-0">' + inl(m[2]) + '</span></div>'); }
            else if (/^[-*]\s+/.test(ln)) { list = list || []; list.push(li(ln.replace(/^[-*]\s+/, ''))); }
            else if (ln.trim() === '') { flush(); }
            else { flush(); out.push('<p class="text-[12.5px] text-fg-2 leading-normal my-1.5">' + inl(ln) + '</p>'); }
        });
        flush();
        return out.join('');
    },
});

const railNav = () => document.querySelector('nav[data-rail]');

const railReveal = (el) => {
    const viewport = el?.closest('[data-rail-scroll]');
    if (!viewport) {
        return;
    }

    const itemRect = el.getBoundingClientRect();
    const viewportRect = viewport.getBoundingClientRect();
    const top = itemRect.top - viewportRect.top + viewport.scrollTop;
    const bottom = top + itemRect.height;
    const visibleTop = viewport.scrollTop;
    const visibleBottom = visibleTop + viewport.clientHeight;

    if (top < visibleTop) {
        viewport.scrollTop = top;
    } else if (bottom > visibleBottom) {
        viewport.scrollTop = bottom - viewport.clientHeight;
    }
};

const railMeasure = (el) => {
    const track = el?.closest('[data-rail-track]');
    if (!el || !track) {
        Alpine.store('rail').hl = null;

        return;
    }

    railReveal(el);
    const itemRect = el.getBoundingClientRect();
    const trackRect = track.getBoundingClientRect();

    Alpine.store('rail').hl = {
        left: itemRect.left - trackRect.left,
        top: itemRect.top - trackRect.top,
        width: itemRect.width,
        height: itemRect.height,
    };
};

const railSyncFromUrl = () => {
    const nav = railNav();
    if (!nav) {
        return;
    }
    const here = location.origin + location.pathname.replace(/\/$/, '');
    const match = Array.from(nav.querySelectorAll('a[href][data-id]'))
        .find(a => a.href.replace(/\/$/, '') === here);
    const store = Alpine.store('rail');
    store.activeId = match ? match.dataset.id : null;

    if (match?.dataset.parent) {
        store.openSection = match.dataset.parent;
    }

    const matchedId = match?.dataset.id ?? null;
    const measure = () => {
        if (store.activeId !== matchedId) {
            return;
        }

        railMeasure(match || null);
    };
    requestAnimationFrame(measure);

    if (match?.dataset.parent) {
        setTimeout(measure, 300);
    }
};

window.railGo = (id, el) => {
    const store = Alpine.store('rail');
    // Navigating from the mobile drawer always closes it, even when the
    // tapped item is already active.
    store.drawerOpen = false;
    if (store.activeId === id) {
        return;
    }
    // Departing link snaps to gray INSTANTLY — easing it at the pill's
    // 420ms leaves dark-on-dark text once the pill slides away. Restore
    // the transition only after the next paint (double rAF) so the snap
    // can't animate.
    const old = store.activeId ? railNav()?.querySelector(`a[data-id='${store.activeId}']`) : null;
    store.activeId = id;
    if (old) {
        old.style.transition = 'none';
        requestAnimationFrame(() => requestAnimationFrame(() => { old.style.transition = ''; }));
    }
    railMeasure(el);
};

document.addEventListener('livewire:navigated', () => requestAnimationFrame(railSyncFromUrl));
window.addEventListener('resize', () => railMeasure(railNav()?.querySelector(`a[data-id='${Alpine.store('rail').activeId}']`) || null));
if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(railSyncFromUrl);
}

// SPA navigation fade; the mechanics live in page-fade.js. A page request
// that fails leaves the old page, so the rail is re-read from the address.
installPageFade({
    doc: document,
    navigate: (url) => Livewire.navigate(url),
    onStranded: () => railSyncFromUrl(),
});

// ---------------------------------------------------------------------------
// hubUiFetch — the admin AJAX bridge every server-driven surface calls. Wraps
// fetch with CSRF (Laravel's XSRF-TOKEN cookie -> X-XSRF-TOKEN header, read
// fresh each call so it survives wire:navigate swaps), JSON accept + encode,
// same-origin cookies, and a NON-throwing { ok, data, status } return. The
// backtesting console (Fetch / Verify / Run / Approve / AI) drives all five
// BacktrackingController endpoints through this. Hand-rolled fetch() would
// skip the CSRF header and 419 behind the web middleware group.
// ---------------------------------------------------------------------------
const readCookie = (name) => {
    const match = document.cookie.match('(^|;)\\s*' + name + '\\s*=\\s*([^;]+)');

    return match ? decodeURIComponent(match.pop()) : null;
};

window.hubUiFetch = async (url, options = {}) => {
    const { body, method, headers = {}, toastOnError = false, ...rest } = options;
    const hasBody = body !== undefined && body !== null;

    const finalHeaders = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...headers,
    };

    // Laravel decrypts the X-XSRF-TOKEN header against the session; the cookie
    // value is sent verbatim (still encrypted) and the framework unwraps it.
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) {
        finalHeaders['X-XSRF-TOKEN'] = xsrf;
    }

    let payload;
    if (hasBody) {
        if (body instanceof FormData) {
            payload = body;
        } else {
            payload = JSON.stringify(body);
            finalHeaders['Content-Type'] = 'application/json';
        }
    }

    try {
        const res = await fetch(url, {
            method: method || (hasBody ? 'POST' : 'GET'),
            headers: finalHeaders,
            credentials: 'same-origin',
            body: payload,
            ...rest,
        });

        // Read as text first so an empty body or an HTML error page doesn't
        // explode JSON.parse — callers always get a plain object back.
        let data = {};
        const text = await res.text();
        if (text) {
            try {
                data = JSON.parse(text);
            } catch (_) {
                data = { error: text };
            }
        }
        // Surface the HTTP status to callers that branch on it (e.g. 429
        // rate-limit messaging) without clobbering a real `status` field.
        if (data.status === undefined) {
            data.status = res.status;
        }
        // Framework error responses (503 maintenance, 419 session expired,
        // 429 throttle) carry `message`, not `error` — mirror it so callers'
        // `data.error || 'generic text'` fallbacks show the real reason.
        // (2026-07-09: a deploy's maintenance window 503'd four Reject
        // clicks and the toast said only "Could not save decision".)
        if (!res.ok && data.error === undefined && typeof data.message === 'string' && data.message !== '') {
            data.error = data.message;
        }

        if (!res.ok && toastOnError && typeof window.showToast === 'function') {
            window.showToast(data.error || `Request failed (${res.status})`, 'error');
        }

        return { ok: res.ok, data, status: res.status };
    } catch (e) {
        if (toastOnError && typeof window.showToast === 'function') {
            window.showToast('Network error', 'error');
        }

        return { ok: false, data: { error: e?.message || 'Network error', status: 0 }, status: 0 };
    }
};

window.acctCard = (init) => ({
    tab: ['degraded', 'critical'].includes(init.connectivityHealth.kind)
        || (init.hasCredentials && !init.cfg.canTrade)
        ? 'connectivity'
        : 'general',
    phase: init.hasCredentials ? 'idle' : 'empty',
    hasCredentials: init.hasCredentials,
    isActive: init.isActive,
    note: init.note,
    subscriptionActive: init.subscriptionActive,
    openPositionsCount: init.openPositionsCount,
    hasOpenPositions: init.openPositionsCount > 0,
    connectivityHealth: { ...init.connectivityHealth },
    creds: { key: '', secret: '', pass: '' },
    rows: init.servers.map((server) => ({ ...server, status: 'idle' })),
    cfg: { ...init.cfg },
    savedCanTrade: init.cfg.canTrade,
    resumesTradingOnSuccess: init.resumesTradingOnSuccess,
    quoteAssets: [],
    quotesState: 'idle',
    connNotice: null,
    _destroyed: false,
    cfgSaved: 'idle',
    cfgError: null,
    stopTradingOpen: false,
    tradingToggleSaving: false,
    connDone: false,
    connError: null,
    connSaving: false,
    blockUuid: null,
    testedBlockUuid: null,
    testedMode: null,
    _pollTimer: null,
    _feedbackTimer: null,
    _cfgFeedbackTimer: null,

    tested() {
        return this.phase === 'ok' || this.phase === 'fail';
    },
    testing() {
        return this.phase === 'testing';
    },
    credentialsDirty() {
        return this.creds.key.trim() !== ''
            || this.creds.secret.trim() !== ''
            || this.creds.pass.trim() !== '';
    },
    replacementCredentialsComplete() {
        return this.creds.key.trim() !== ''
            && this.creds.secret.trim() !== ''
            && (!init.needsPass || this.creds.pass.trim() !== '');
    },
    canTest() {
        if (this.testing() || this.connSaving || this.rows.length === 0) {
            return false;
        }

        return this.credentialsDirty()
            ? this.replacementCredentialsComplete()
            : this.hasCredentials;
    },
    canSave() {
        return this.tested() && !this.testing() && !this.connSaving && this.testedBlockUuid !== null;
    },
    configLocked() {
        return !this.hasCredentials;
    },
    connectionUsable() {
        return this.isActive && (
            this.phase === 'ok'
            || (this.phase === 'idle' && this.hasCredentials && this.connectivityHealth.kind === 'healthy')
        );
    },
    canChangeTrading() {
        if (this.tradingToggleSaving || !this.hasCredentials) {
            return false;
        }

        return this.cfg.canTrade || (this.subscriptionActive && this.connectionUsable());
    },
    // What the header, pill and status say follows the stored flag; the form
    // switch may hold a change that is not saved yet.
    tradingDisabled() {
        return this.hasCredentials && (!this.savedCanTrade || !this.isActive || !this.subscriptionActive);
    },
    tradingActive() {
        return this.hasCredentials
            && this.savedCanTrade
            && this.isActive
            && this.subscriptionActive
            && this.connectionUsable();
    },
    tradingHelper() {
        if (!this.subscriptionActive) {
            return 'Subscription inactive — the bot will continue managing open positions but will not open new ones.';
        }

        return this.cfg.canTrade
            ? 'Bot may open new positions and will continue managing open positions on this account.'
            : 'Bot will continue managing open positions but will not open new ones.';
    },
    quotesLocked() {
        return this.hasOpenPositions || this.cfg.canTrade;
    },
    quoteHelper(defaultText) {
        if (this.hasOpenPositions) {
            return 'Locked while this account has open positions.';
        }
        if (this.cfg.canTrade) {
            return 'Turn off Can trade to change this quote.';
        }
        if (this.quotesState === 'failed') {
            return 'Could not read the exchange’s currencies. Showing the saved choice.';
        }

        return defaultText;
    },
    quoteOptions() {
        return [...new Set([...init.quotes, ...this.quoteAssets])];
    },
    async loadQuotes() {
        if (this.quotesState !== 'idle' || !this.hasCredentials || this.quotesLocked()) {
            return;
        }

        this.quotesState = 'loading';
        const response = await window.hubUiFetch(`${init.urls.quotes}?account_id=${init.accountId}`, { method: 'GET' });
        if (this._destroyed) {
            return;
        }

        if (!response.ok || response.data.unavailable) {
            this.quotesState = 'failed';
            return;
        }

        this.quoteAssets = response.data.assets || [];
        this.quotesState = 'loaded';
    },
    async requestCanTradeToggle() {
        if (!this.canChangeTrading()) {
            return;
        }
        if (!this.cfg.canTrade) {
            this.cfg.canTrade = true;
            return;
        }
        if (this.hasOpenPositions) {
            this.stopTradingOpen = true;
            return;
        }

        await this.disableTrading();
    },
    async confirmStopTrading() {
        this.stopTradingOpen = false;
        await this.disableTrading();
    },
    async disableTrading() {
        this.tradingToggleSaving = true;
        this.cfgError = null;

        const response = await window.hubUiFetch(init.urls.disableTrading, {
            method: 'PATCH',
            body: {
                account_id: init.accountId,
            },
        });

        if (this._destroyed) {
            return;
        }
        this.tradingToggleSaving = false;

        if (!response.ok) {
            this.cfg.canTrade = true;
            this.cfgError = response.data?.error || 'Could not stop opening new positions.';
            return;
        }

        this.cfg.canTrade = response.data.account.can_trade;
        this.savedCanTrade = response.data.account.can_trade;
        // A stop by the trader is never undone by a later successful test.
        this.resumesTradingOnSuccess = false;
    },
    connectedCount() {
        return this.rows.filter((server) => server.status === 'connected').length;
    },
    status() {
        if (this.testing()) {
            return { kind: 'testing', c: 'var(--info)', t: 'Testing…', pulse: false };
        }
        if (this.connectivityStatus().kind === 'critical') {
            return { kind: 'disabled', c: 'var(--danger)', t: 'Trading stopped', pulse: true };
        }
        if (this.phase === 'fail') {
            return { kind: 'disabled', c: 'var(--warn)', t: 'Test failed', pulse: true };
        }
        if (this.connectivityStatus().kind === 'degraded') {
            return { kind: 'disabled', c: 'var(--warn)', t: 'Connectivity degraded', pulse: true };
        }
        if (!this.subscriptionActive) {
            return { kind: 'disabled', c: 'var(--warn)', t: 'Not trading', pulse: false };
        }
        if (this.phase === 'ok') {
            return this.savedCanTrade && this.isActive
                ? { kind: 'saved', c: 'var(--pnl-up-fg)', t: 'Trading enabled', pulse: false }
                : { kind: 'disabled', c: 'var(--warn)', t: 'Not trading', pulse: false };
        }
        if (this.tradingActive()) {
            return { kind: 'saved', c: 'var(--pnl-up-fg)', t: 'Trading enabled', pulse: false };
        }
        if (this.tradingDisabled()) {
            return { kind: 'disabled', c: 'var(--warn)', t: 'Not trading', pulse: false };
        }

        return { kind: 'none', c: 'var(--fg-mute)', t: 'Not connected', pulse: false };
    },
    connectivityStatus() {
        if (this.testing()) {
            return { kind: 'testing', c: 'var(--info)', t: 'Testing every server…', pulse: false };
        }
        if (this.phase === 'ok') {
            return { kind: 'healthy', c: 'var(--pnl-up-fg)', t: 'All servers passed the latest test', pulse: false };
        }
        if (this.connectivityHealth.kind === 'critical') {
            return { kind: 'critical', c: 'var(--danger)', t: this.connectivityHealth.label, pulse: true };
        }
        if (this.phase === 'fail') {
            return { kind: 'degraded', c: 'var(--warn)', t: 'Some servers failed the latest test', pulse: true };
        }
        if (this.connectivityHealth.kind === 'degraded') {
            return { kind: 'degraded', c: 'var(--warn)', t: this.connectivityHealth.label, pulse: true };
        }
        if (this.connectivityHealth.kind === 'healthy') {
            return { kind: 'healthy', c: 'var(--pnl-up-fg)', t: this.connectivityHealth.label, pulse: false };
        }

        return { kind: 'unconfigured', c: 'var(--fg-faint)', t: this.connectivityHealth.label, pulse: false };
    },
    resultColor(status) {
        if (status === 'connected') {
            return 'var(--pnl-up-fg)';
        }
        if (status === 'not_connected') {
            return 'var(--danger)';
        }
        if (status === 'testing') {
            return 'var(--info)';
        }

        return 'var(--fg-faint)';
    },
    resultLabel(status) {
        if (status === 'connected') {
            return 'Connected';
        }
        if (status === 'not_connected') {
            return 'Blocked';
        }
        if (status === 'testing') {
            return 'Testing';
        }

        return 'Not tested';
    },
    testButtonLabel() {
        if (this.credentialsDirty()) {
            return this.tested() ? 'Re-test replacement keys' : 'Test replacement keys';
        }

        return this.tested() ? 'Re-test saved connection' : 'Test saved connection';
    },
    saveButtonLabel() {
        if (this.phase === 'fail') {
            return this.testedMode === 'replacement' ? 'Save keys (trading stays off)' : 'Apply result (trading off)';
        }

        if (!this.subscriptionActive || !this.resumesTradingOnSuccess) {
            return this.testedMode === 'replacement' ? 'Save connection' : 'Apply connection result';
        }

        return this.testedMode === 'replacement' ? 'Save & enable trading' : 'Apply result & enable trading';
    },
    credentialPayload() {
        if (!this.credentialsDirty()) {
            return {};
        }

        return {
            api_key: this.creds.key,
            api_secret: this.creds.secret,
            passphrase: this.creds.pass || null,
        };
    },
    credChanged() {
        if (this.testing()) {
            return;
        }

        this.phase = this.hasCredentials ? 'idle' : 'empty';
        this.testedBlockUuid = null;
        this.testedMode = null;
        this.connDone = false;
        this.connError = null;
        this.rows = init.servers.map((server) => ({ ...server, status: 'idle' }));
    },
    destroy() {
        this._destroyed = true;
        if (this._pollTimer) {
            clearTimeout(this._pollTimer);
        }
        if (this._feedbackTimer) {
            clearTimeout(this._feedbackTimer);
        }
        if (this._cfgFeedbackTimer) {
            clearTimeout(this._cfgFeedbackTimer);
        }
    },
    async runTest() {
        if (!this.canTest()) {
            return;
        }

        if (this._pollTimer) {
            clearTimeout(this._pollTimer);
            this._pollTimer = null;
        }

        this.phase = 'testing';
        this.connError = null;
        this.connNotice = null;
        this.connDone = false;
        this.blockUuid = null;
        this.testedBlockUuid = null;
        this.testedMode = null;
        this.rows = init.servers.map((server) => ({ ...server, status: 'testing' }));

        const response = await window.hubUiFetch(init.urls.start, {
            body: {
                account_id: init.accountId,
                ...this.credentialPayload(),
            },
        });

        if (this._destroyed) {
            return;
        }
        if (!response.ok) {
            this.phase = this.hasCredentials ? 'idle' : 'empty';
            this.connError = response.data?.error || 'Could not start the connectivity test.';
            this.rows = init.servers.map((server) => ({ ...server, status: 'idle' }));
            return;
        }

        this.blockUuid = response.data.block_uuid;
        this.testedMode = response.data.credentials_mode;
        this.rows = response.data.servers || this.rows;
        await this.pollConnectivity();
    },
    async pollConnectivity() {
        if (this._pollTimer) {
            clearTimeout(this._pollTimer);
            this._pollTimer = null;
        }

        const blockUuid = this.blockUuid;
        if (!blockUuid) {
            return;
        }

        const response = await window.hubUiFetch(
            init.urls.status.replace('__UUID__', blockUuid),
            { signal: AbortSignal.timeout(8000) },
        );

        if (this._destroyed || this.blockUuid !== blockUuid) {
            return;
        }

        if (response.ok) {
            this.rows = response.data.servers || [];

            if (response.data.is_complete) {
                this.phase = response.data.all_connected ? 'ok' : 'fail';
                this.testedBlockUuid = blockUuid;
                return;
            }
        } else if (response.status >= 400 && response.status < 500 && response.status !== 429) {
            this.phase = this.hasCredentials ? 'idle' : 'empty';
            this.blockUuid = null;
            this.testedMode = null;
            this.connError = response.data?.error || 'The connectivity test is no longer available.';
            this.rows = init.servers.map((server) => ({ ...server, status: 'idle' }));
            return;
        }

        this._pollTimer = setTimeout(() => this.pollConnectivity(), 3000);
    },
    async saveConn() {
        if (!this.canSave()) {
            return;
        }

        this.connSaving = true;
        this.connError = null;

        const response = await window.hubUiFetch(init.urls.save, {
            method: 'PATCH',
            body: {
                account_id: init.accountId,
                tested_block_uuid: this.testedBlockUuid,
                ...(this.testedMode === 'replacement' ? this.credentialPayload() : {}),
            },
        });

        if (this._destroyed) {
            return;
        }
        this.connSaving = false;

        if (!response.ok) {
            this.connError = response.data?.error || 'Could not apply the connectivity result.';
            return;
        }

        this.hasCredentials = response.data.account.has_credentials;
        this.isActive = response.data.account.is_active;
        this.note = response.data.account.disabled_reason || (this.isActive ? 'Active' : 'Inactive');
        this.connectivityHealth = { ...response.data.account.connectivity_health };
        this.cfg.canTrade = response.data.account.can_trade;
        this.savedCanTrade = response.data.account.can_trade;
        this.resumesTradingOnSuccess = response.data.account.resumes_trading_on_success;
        this.connNotice = response.data.message || null;
        this.quotesState = 'idle';
        // The saved result stays what the test said; stored health can only withhold "passed".
        if (this.phase !== 'fail') {
            this.phase = this.connectivityHealth.kind === 'healthy' ? 'ok' : 'idle';
        }
        this.creds = { key: '', secret: '', pass: '' };
        this.testedBlockUuid = null;
        this.testedMode = null;
        this.connDone = true;

        if (this._feedbackTimer) {
            clearTimeout(this._feedbackTimer);
        }
        this._feedbackTimer = setTimeout(() => {
            this.connDone = false;
        }, 1900);
    },
    async saveCfg() {
        if (this.configLocked() || this.cfgSaved !== 'idle' || this.tradingToggleSaving) {
            return;
        }

        this.cfgSaved = 'saving';
        this.cfgError = null;

        const response = await window.hubUiFetch(init.urls.update, {
            method: 'PATCH',
            body: {
                account_id: init.accountId,
                name: this.cfg.cfgName,
                portfolio_quote: this.cfg.pq,
                trading_quote: this.cfg.tq,
                // Only a change the trader made is sent: a stale tab must not
                // turn trading back on.
                ...(this.subscriptionActive && this.cfg.canTrade !== this.savedCanTrade ? { can_trade: this.cfg.canTrade } : {}),
                profit_percentage: this.cfg.pt,
                stop_market_initial_percentage: this.cfg.sl,
                total_positions_long: this.cfg.sL,
                total_positions_short: this.cfg.sS,
                position_leverage_long: this.cfg.lL,
                position_leverage_short: this.cfg.lS,
                margin_percentage_long: this.cfg.mL,
                margin_percentage_short: this.cfg.mS,
            },
        });

        if (this._destroyed) {
            return;
        }
        if (!response.ok) {
            this.cfgSaved = 'idle';
            const errors = response.data?.errors;
            this.cfgError = errors
                ? Object.values(errors).flat()[0]
                : (response.data?.error || 'Could not save the account configuration.');
            return;
        }

        this.cfg.canTrade = response.data.account.can_trade;
        this.savedCanTrade = response.data.account.can_trade;
        this.cfg.pq = response.data.account.portfolio_quote;
        this.cfg.tq = response.data.account.trading_quote;
        this.subscriptionActive = response.data.account.subscription_active;
        this.openPositionsCount = response.data.account.open_positions_count;
        this.hasOpenPositions = this.openPositionsCount > 0;
        this.cfgSaved = 'done';

        if (this._cfgFeedbackTimer) {
            clearTimeout(this._cfgFeedbackTimer);
        }
        this._cfgFeedbackTimer = setTimeout(() => {
            this.cfgSaved = 'idle';
        }, 1900);
    },
});

Livewire.start();
