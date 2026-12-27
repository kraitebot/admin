window.dashPage = (initial, accounts, initialAccountId, dataUrl, connUrls) => ({
    d: initial,
    accounts: accounts,
    accountId: initialAccountId,
    loading: false,
    syncedAt: Date.now(),
    nowTick: Date.now(),
    filter: 'ALL',
    page: 0,
    acctOpen: false,
    activeOnly: false,
    _timers: [],

    cols: 3,
    _onResize: null,
    init() {
        this._timers.push(setInterval(() => { this.nowTick = Date.now(); }, 1000));
        this._timers.push(setInterval(() => this.refresh(), 10000));
        this._onResize = () => {
            const w = window.innerWidth;
            this.cols = w <= 640 ? 1 : w <= 1080 ? 2 : 3;
            this.page = Math.min(this.page, this.pageCount() - 1);
            this.syncDot();
        };
        this._onResize();
        window.addEventListener('resize', this._onResize);
        this.hydrateConn();
    },
    // wire:navigate swaps the body but JS timers outlive the DOM —
    // without this, every dashboard visit leaves a zombie 10s poller
    // fetching /dashboard/data from whatever page comes next.
    destroy() {
        this._destroyed = true;
        this._timers.forEach(clearInterval);
        this._timers = [];
        if (this._settleTimer) { clearTimeout(this._settleTimer); this._settleTimer = null; }
        if (this._connTimer) { clearTimeout(this._connTimer); this._connTimer = null; }
        if (this._onResize) window.removeEventListener('resize', this._onResize);
    },
    // Page size follows the viewport: two grid rows per page on
    // multi-column layouts (3×2=6, 2×2=4); the single-column mobile
    // layout stacks six before paging.
    perPage() { return this.cols === 3 ? 6 : this.cols === 2 ? 4 : 6; },

    // ---- trading day basis suggestion ----
    // The dialog closes only once the answer is saved.
    basisHintAnswered: false,
    basisHintSaving: false,
    basisHintError: null,
    async answerBasisHint(accept) {
        const hint = this.d?.day_basis_hint;
        if (!hint || this.basisHintSaving) return;
        this.basisHintSaving = true;
        this.basisHintError = null;
        const res = await hubUiFetch(connUrls.dayBasisHint, {
            body: {
                country_code: hint.country_code,
                accept: accept,
                utc_offset_minutes: hint.suggested_offset_minutes,
            },
            signal: AbortSignal.timeout(8000),
        });
        this.basisHintSaving = false;
        if (!res.ok) {
            this.basisHintError = 'Your answer was not saved. Please try again.';
            return;
        }
        this.basisHintAnswered = true;
        // Switching re-slices every figure on the page, so reload
        // rather than leave the old day's numbers on screen.
        if (accept) window.location.reload();
    },

    // ---- data ----
    spinning: false,
    // Only the newest request may paint: a reply that was overtaken
    // (account switch, later poll) is dropped.
    _refreshSeq: 0,
    _loadingFor: null,
    _destroyed: false,
    // The last poll failed: what is on screen is older than it looks.
    stale: false,
    async refresh() {
        const forAccount = this.accountId;
        // Skip while the tab is hidden — no polling/re-render churn in a
        // backgrounded dashboard (same guard as the positions page).
        if (!forAccount || this._loadingFor === forAccount || document.hidden) return;
        const token = ++this._refreshSeq;
        const current = () => !this._destroyed && token === this._refreshSeq && forAccount === this.accountId;
        this._loadingFor = forAccount;
        this.spinning = true;
        const started = Date.now();
        try {
            // 8s cap: a single stalled response must never wedge
            // the loading flag and silently kill every future poll.
            const res = await fetch(`${dataUrl}?account_id=${forAccount}`, {
                headers: { 'Accept': 'application/json' },
                signal: AbortSignal.timeout(8000),
            });
            const payload = res.ok ? await res.json() : null;
            if (current()) this.stale = !payload;
            if (payload && current()) {
                const shown = this.account();
                if (shown && payload.account?.is_trading !== undefined) shown.is_trading = payload.account.is_trading;
                this.d = payload;
                this.syncedAt = Date.now();
                this.page = Math.min(this.page, this.pageCount() - 1);
                this.syncDot();
            }
        } catch (_) {
            // timeout / network blip — keep the last payload, next tick retries
            if (current()) this.stale = true;
        } finally {
            if (token === this._refreshSeq) {
                this._loadingFor = null;
                // Hold the spin for at least 1s — a sub-100ms local fetch
                // makes the animation read as a glitch instead of a sync.
                setTimeout(() => { this.spinning = false; }, Math.max(0, 1000 - (Date.now() - started)));
            }
        }
    },
    setAccount(id) {
        this.acctOpen = false;
        if (id === this.accountId) return;
        this.accountId = id;
        this.filter = 'ALL';
        this.page = 0;
        this.stale = false;
        this.clearAccountFigures();
        this.syncDot();
        this.refresh();
        this.hydrateConn();
    },
    // The previous account's figures must never sit under the new
    // name, not even while its first reply is still on the way.
    clearAccountFigures() {
        if (!this.d) return;
        this.d = {
            ...this.d,
            pending: true,
            account: null,
            metrics: null,
            kpis: {},
            positions: [],
            activity: [],
            last_position_closed_at: null,
            bscs: this.d.bscs ? { ...this.d.bscs, position_cap: null } : null,
        };
    },
    // The header only claims the engine is at work when it is.
    engineActive() {
        return Boolean(this.account()?.is_trading) && !(this.d?.bscs?.paused ?? this.d?.bscs?.blocked);
    },
    engineLabel() {
        if (this.d?.bscs?.paused ?? this.d?.bscs?.blocked) return 'New openings paused';
        return this.account()?.is_trading ? 'Engine running autonomously' : 'Trading is off on this account';
    },
    account() { return this.accounts.find(a => a.id === this.accountId) || null; },
    syncAgo() {
        const s = Math.max(0, Math.round((this.nowTick - this.syncedAt) / 1000));
        return s < 60 ? `${s}s` : `${Math.floor(s / 60)}m`;
    },

    // ---- formatters ----
    usd(v) { return v === null || v === undefined ? '—' : '$' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
    usdSigned(v) {
        if (v === null || v === undefined) return '—';
        const n = Number(v);
        return (n >= 0 ? '+$' : '−$') + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    usdLoss(v) {
        return v === null || v === undefined
            ? '—'
            : '−$' + Math.abs(Number(v)).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    pct(v, dp = 2) { return v === null || v === undefined ? null : (Number(v) >= 0 ? '+' : '−') + Math.abs(Number(v)).toFixed(dp) + '%'; },
    percentage(v, dp = 2) { return v === null || v === undefined ? '—' : Number(v).toFixed(dp) + '%'; },

    // sparkline → svg paths (line + area), 84×28 viewBox
    spark(series) {
        if (!series || series.length < 2) return null;
        const w = 84, h = 28;
        const min = Math.min(...series), max = Math.max(...series);
        const rng = (max - min) || 1;
        const pts = series.map((v, i) => [
            (i / (series.length - 1)) * w,
            h - 3 - ((v - min) / rng) * (h - 6),
        ]);
        const line = pts.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
        const tone = series.at(-1) >= series[0] ? 'var(--pnl-up-fg)' : 'var(--pnl-down-fg)';
        return { line, area: line + ` L${w} ${h} L0 ${h} Z`, tone };
    },

    // ---- BSCS regime ----
    bandMeta() {
        const map = {
            calm:     { label: 'CALM',     color: 'var(--bsi-calm)' },
            elevated: { label: 'ELEVATED', color: 'var(--bsi-elevated)' },
            fragile:  { label: 'FRAGILE',  color: 'var(--bsi-cascade)' },
            critical: { label: 'CRITICAL', color: 'var(--bsi-blackswan)' },
        };
        return map[this.d?.bscs?.band] || { label: '—', color: 'var(--fg-mute)' };
    },
    scoreDisplay() {
        const s = this.d?.bscs?.score;
        return s === null || s === undefined ? '—' : (s / 100).toFixed(2);
    },
    regimePulse() { return ['fragile', 'critical'].includes(this.d?.bscs?.band); },

    // ---- positions: filter + chunk + carousel ----
    filtered() {
        const all = this.d?.positions || [];
        if (this.filter === 'ALL') return all;
        return all.filter(p => p.direction === this.filter);
    },
    chunks() {
        const per = this.perPage(), out = [];
        const list = this.filtered();
        for (let i = 0; i < list.length; i += per) out.push(list.slice(i, i + per));
        return out.length ? out : [[]];
    },
    pageCount() { return Math.max(1, this.chunks().length); },
    safePage() { return Math.min(this.page, this.pageCount() - 1); },
    setFilter(f) { this.filter = f; this.page = 0; this.syncDot(); },

    // Pager-dot thumb — the green "bubble" that stretches across to
    // the destination dot, then settles on it. Dots render on an
    // absolute strip (left = i * dotStep) so the thumb's math uses
    // the same formula and can't drift relative to the dots.
    dotW: 7,
    dotStep: 14,
    dotLeft: 0,
    dotWidth: 7,
    _settleTimer: null,
    syncDot() { this.dotLeft = this.safePage() * this.dotStep; this.dotWidth = this.dotW; },
    animateDot(next) {
        if (this._settleTimer) { clearTimeout(this._settleTimer); this._settleTimer = null; }
        const cur = this.safePage();
        const lo = Math.min(cur, next);
        const hi = Math.max(cur, next);
        if (lo !== hi) {
            // Stage 1: stretch — thumb spans from the leftmost dot
            // (lo) to the rightmost (hi), inclusive of the dot's width.
            this.dotLeft = lo * this.dotStep;
            this.dotWidth = (hi - lo) * this.dotStep + this.dotW;
        }
        this.page = next;
        // Stage 2: settle on the target dot after the stretch peaks.
        this._settleTimer = setTimeout(() => {
            this.syncDot();
            this._settleTimer = null;
        }, lo !== hi ? 190 : 0);
    },

    // Pointer-drag swipe between pages — the track follows the
    // finger/cursor live, rubber-bands past the ends, and snaps to
    // the next/previous page when the drag passes 18% of the width.
    drag: { active: false, startX: 0, base: 0, w: 0, moved: 0, pointerId: null },
    onDown(e) {
        if (this.pageCount() <= 1 || e.button === 1 || e.button === 2) return;
        const v = this.$refs.view, t = this.$refs.track;
        if (!v || !t) return;
        const w = v.offsetWidth;
        this.drag = { active: true, startX: e.clientX, base: -this.safePage() * w, w, moved: 0, pointerId: e.pointerId };
        t.style.transition = 'none';
        v.setPointerCapture?.(e.pointerId);
    },
    onMove(e) {
        if (!this.drag.active) return;
        const dx = e.clientX - this.drag.startX;
        this.drag.moved = dx;
        let pos = this.drag.base + dx;
        const min = -(this.pageCount() - 1) * this.drag.w;
        if (pos > 0) pos = pos * 0.35;
        if (pos < min) pos = min + (pos - min) * 0.35;
        this.$refs.track.style.transform = 'translateX(' + pos + 'px)';
    },
    onUp(e) {
        if (!this.drag.active) return;
        const moved = this.drag.moved, w = this.drag.w;
        this.drag.active = false;
        this.$refs.view?.releasePointerCapture?.(this.drag.pointerId);
        let next = this.safePage();
        if (moved < -w * 0.18) next = Math.min(this.pageCount() - 1, this.safePage() + 1);
        else if (moved > w * 0.18) next = Math.max(0, this.safePage() - 1);
        this.$refs.track.style.transition = '';
        this.$refs.track.style.transform = '';
        this.animateDot(next);
    },
    // How long ago the account's most recent position was closed,
    // in plain words. Recomputed off nowTick so it ages live.
    lastClosedAgo() {
        const closedAt = this.d?.last_position_closed_at;
        if (! closedAt) return null;
        const seconds = Math.max(0, Math.round((this.nowTick - new Date(closedAt).getTime()) / 1000));
        if (seconds < 60) return 'moments ago';
        const plural = (value, unit) => `${value} ${unit}${value === 1 ? '' : 's'} ago`;
        const minutes = Math.floor(seconds / 60);
        if (minutes < 60) return plural(minutes, 'minute');
        const hours = Math.floor(minutes / 60);
        if (hours < 24) return plural(hours, 'hour');
        return plural(Math.floor(hours / 24), 'day');
    },
    rangeLabel() {
        if (this.d?.pending) return 'Loading this account…';
        const total = this.filtered().length;
        const closed = this.lastClosedAgo();
        const closedSuffix = closed ? ` · Last closed ${closed}` : '';
        if ((this.d?.positions || []).length === 0) return `No positions open right now · engine standing by${closedSuffix}`;
        if (total === 0) return `no ${this.filter.toLowerCase()} positions on this account${closedSuffix}`;
        return `${total} active position${total === 1 ? '' : 's'}${closedSuffix}`;
    },
    engineEmpty() { return (this.d?.positions || []).length === 0; },
    dotColor(dir) { return dir === 'up' ? 'var(--pnl-up-fg)' : dir === 'down' ? 'var(--pnl-down-fg)' : 'var(--border-strong)'; },

    // Activity feed, optionally filtered to events whose SOURCE
    // position is still active. Keyed on position id (server-set
    // `e.active`), never token — the same symbol can have a closed
    // position in history we must not surface as active.
    activityRows() {
        const all = this.d?.activity || [];
        return this.activeOnly ? all.filter(e => e.active) : all;
    },

    // ---- server connectivity (on-demand engine check) ----
    // Fires the engine's existing connectivity workflow: one test of
    // THIS account's saved key from every API-calling server, so a
    // forgotten IP whitelist shows up as a red row naming the IP.
    // Last result is remembered per account (localStorage block id)
    // and re-hydrated on page load.
    conn: { rows: null, block: null, testing: false, checkedAt: null, error: null, startedHere: false },
    _connTimer: null,
    connKey(accountId = this.accountId) { return `kraite.connCheck.${accountId}`; },
    connRows() {
        // Live/last results when we have them; otherwise the idle
        // roster (grey rows) from the payload.
        if (this.conn.rows) return this.conn.rows;
        return (this.d?.connectivity_servers || []).map(s => ({ ...s, status: 'idle' }));
    },
    connMeta(status) {
        if (status === 'connected') return { label: 'CONNECTED', color: 'var(--pnl-up-fg)' };
        if (status === 'not_connected') return { label: 'BLOCKED', color: 'var(--danger)' };
        if (status === 'testing') return { label: 'TESTING', color: 'var(--warn)' };
        return { label: 'NOT CHECKED', color: 'var(--fg-mute)' };
    },
    connBlockedCount() { return (this.conn.rows || []).filter(r => r.status === 'not_connected').length; },
    async runConnCheck() {
        if (this.conn.testing || !this.accountId) return;
        this.conn.error = null;
        this.conn.testing = true;
        this.conn.startedHere = true;
        const forAccount = this.accountId;
        const res = await hubUiFetch(connUrls.start, { body: { account_id: forAccount } });
        if (this._destroyed || this.accountId !== forAccount) {
            // Switched away mid-start: keep the check under the account
            // that asked for it, and leave this account's card alone.
            if (res.ok) {
                try { localStorage.setItem(this.connKey(forAccount), res.data.block_uuid); } catch (_) {}
            }
            return;
        }
        if (!res.ok) {
            this.conn.testing = false;
            this.conn.error = res.status === 429 ? 'Too many checks — wait a minute and retry.' : (res.data?.error || 'Could not start the check.');
            return;
        }
        this.conn.block = res.data.block_uuid;
        this.conn.rows = res.data.servers;
        try { localStorage.setItem(this.connKey(), this.conn.block); } catch (_) {}
        this.pollConn();
    },
    async pollConn() {
        if (this._connTimer) { clearTimeout(this._connTimer); this._connTimer = null; }
        const block = this.conn.block, forAccount = this.accountId;
        if (!block) return;
        const res = await hubUiFetch(connUrls.status.replace('__UUID__', block), { signal: AbortSignal.timeout(8000) });
        // Account switched mid-poll — drop this loop, the new account rehydrates its own.
        if (this._destroyed || this.accountId !== forAccount || this.conn.block !== block) return;
        if (res.ok) {
            this.conn.rows = res.data.servers;
            if (res.data.is_complete) {
                this.conn.testing = false;
                // "Checked Xs ago" only for a check run in THIS session —
                // a rehydrated historical result shows "Last result".
                if (this.conn.startedHere) this.conn.checkedAt = Date.now();
                return;
            }
            this.conn.testing = true;
        } else if (res.status >= 400 && res.status < 500 && res.status !== 429) {
            // Terminal: the saved workflow is gone / not ours / session
            // expired. Forget it — never poll a dead block forever.
            try { localStorage.removeItem(this.connKey()); } catch (_) {}
            this.conn = { rows: null, block: null, testing: false, checkedAt: null, error: null, startedHere: false };
            return;
        }
        this._connTimer = setTimeout(() => this.pollConn(), 3000);
    },
    hydrateConn() {
        this.conn = { rows: null, block: null, testing: false, checkedAt: null, error: null, startedHere: false };
        if (this._connTimer) { clearTimeout(this._connTimer); this._connTimer = null; }
        let block = null;
        try { block = localStorage.getItem(this.connKey()); } catch (_) {}
        if (block) { this.conn.block = block; this.pollConn(); }
    },
});
