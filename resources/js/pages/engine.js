// Engine page state. Gauges seed server-side and re-poll every 15s;
// fleet pivots come from the existing per-prefix steps feed and only
// the ACTIVE tab polls; the failures tab refreshes on activation and
// after every triage action.
window.enginePage = (urls, initial) => ({
    gauges: initial.gauges,
    failures: initial.failures ?? [],
    failuresError: initial.failures === null,   // the list could not be read
    gaugesError: false,                // the last gauge refresh failed
    gaugesAt: Date.now(),              // when the gauges on screen were read
    tab: 'default',                    // 'default' | 'trading' | 'failures'
    fleet: { default: null, trading: null },
    fleetLoading: { default: false, trading: false },
    fleetError: { default: false, trading: false },
    failuresLoading: false,
    failuresSeq: 0,                    // bumped by every triage action; older list reads are dropped
    resolving: [],                     // classes with a resolve in flight
    resolvingAll: false,
    _verdictOpener: null,
    busyClass: null,                   // class currently being AI-triaged
    verdictFor: null,                  // failure row shown in the verdict popup
    onlyProcessing: false,             // fleet tabs: show only classes with running work
    resolveAllArmed: false,            // master resolve needs a second tap
    syncing: false,                    // header indicator spins while a refresh is in flight
    toast: null,
    _timer: null,
    _toastTimer: null,
    _armTimer: null,

    STATES: ['Pending', 'Throttled', 'Dispatched', 'Running', 'Completed', 'Skipped', 'NotRunnable', 'Failed', 'Cancelled', 'Stopped'],

    init() {
        this.loadFleet(this.tab);
        this._timer = setInterval(() => { if (! document.hidden) this.tick(); }, 10000);
    },
    destroy() {
        if (this._timer) { clearInterval(this._timer); this._timer = null; }
        clearTimeout(this._toastTimer);
        clearTimeout(this._armTimer);
    },
    async tick() {
        if (this.syncing) return;
        this.syncing = true;
        try {
            await Promise.all([
                hubUiFetch(urls.data, { signal: AbortSignal.timeout(8000) }).then((res) => {
                    this.gaugesError = !res.ok;
                    if (res.ok) {
                        this.gauges = res.data.gauges;
                        this.gaugesAt = Date.now();
                    }
                }),
                this.tab === 'failures' ? this.loadFailures() : this.loadFleet(this.tab),
            ]);
        } finally {
            // Grace so the spin registers even on a fast response —
            // a 60ms flicker reads as broken, not as activity.
            setTimeout(() => { this.syncing = false; }, 450);
        }
    },

    switchTab(tab) {
        this.tab = tab;
        if (tab === 'failures') this.loadFailures();
        else this.loadFleet(tab);
    },
    async loadFleet(prefix) {
        if (this.fleetLoading[prefix]) return;
        this.fleetLoading[prefix] = true;
        try {
            const res = await hubUiFetch(urls.fleet[prefix], { signal: AbortSignal.timeout(8000) });
            this.fleetError[prefix] = !res.ok;
            if (res.ok) this.fleet[prefix] = res.data;
        } finally {
            this.fleetLoading[prefix] = false;
        }
    },
    async loadFailures() {
        if (this.failuresLoading) return;
        this.failuresLoading = true;
        const seq = this.failuresSeq;
        try {
            const res = await hubUiFetch(urls.failures, { signal: AbortSignal.timeout(8000) });
            if (seq !== this.failuresSeq) return;
            this.failuresError = !res.ok || !Array.isArray(res.data.failures);
            if (!this.failuresError) this.failures = res.data.failures;
        } finally {
            this.failuresLoading = false;
        }
    },

    // ---------- triage actions ----------
    async troubleshoot(row) {
        if (this.busyClass) return;
        this.busyClass = row.class;
        try {
            const res = await hubUiFetch(urls.troubleshoot, { body: { class: row.class } });
            if (res.ok) {
                this.failuresSeq++;
                row.verdict = res.data.verdict;
                this.openVerdict(row);
            } else {
                this.flash(res.data.error || 'Troubleshoot failed', 'error');
            }
        } finally {
            this.busyClass = null;
        }
    },
    openVerdict(row) {
        this._verdictOpener = document.activeElement;
        this.verdictFor = row;
        this.$nextTick(() => this.$refs.verdictClose?.focus());
    },
    closeVerdict() {
        if (!this.verdictFor) return;
        this.verdictFor = null;
        this._verdictOpener?.focus?.();
        this._verdictOpener = null;
    },
    // Tab stays inside the open verdict dialog.
    trapVerdictFocus(event) {
        const buttons = [...this.$refs.verdictDialog.querySelectorAll('button:not([disabled])')];
        if (buttons.length === 0) return;
        const edge = event.shiftKey ? buttons[0] : buttons[buttons.length - 1];
        if (document.activeElement !== edge) return;
        event.preventDefault();
        (event.shiftKey ? buttons[buttons.length - 1] : buttons[0]).focus();
    },
    async resolve(row) {
        if (this.resolvingAll || this.resolving.includes(row.class)) return;
        this.resolving.push(row.class);
        try {
            const res = await hubUiFetch(urls.resolve, { body: { class: row.class } });
            if (res.ok) {
                this.failuresSeq++;
                this.failures = this.failures.filter((f) => f.class !== row.class);
                if (this.verdictFor && this.verdictFor.class === row.class) this.closeVerdict();
                this.flash(`Resolved ${res.data.resolved} occurrence${res.data.resolved === 1 ? '' : 's'}`, 'ok');
            } else {
                this.flash(res.data.error || 'Resolve failed', 'error');
            }
        } finally {
            this.resolving = this.resolving.filter((c) => c !== row.class);
        }
    },
    // Master resolve: first tap arms (3s), second tap sweeps every
    // unresolved failure across all tables.
    async resolveAll() {
        if (this.resolvingAll) return;
        if (!this.resolveAllArmed) {
            this.resolveAllArmed = true;
            if (this._armTimer) clearTimeout(this._armTimer);
            this._armTimer = setTimeout(() => { this.resolveAllArmed = false; }, 3000);
            return;
        }
        this.resolveAllArmed = false;
        if (this._armTimer) clearTimeout(this._armTimer);
        this.resolvingAll = true;
        try {
            const res = await hubUiFetch(urls.resolveAll, { body: {} });
            if (res.ok) {
                this.failuresSeq++;
                this.failures = [];
                this.closeVerdict();
                this.flash(`Resolved ${res.data.resolved} occurrence${res.data.resolved === 1 ? '' : 's'} — slate clean`, 'ok');
                this.tick();
            } else {
                this.flash(res.data.error || 'Resolve-all failed', 'error');
            }
        } finally {
            this.resolvingAll = false;
        }
    },
    fleetRows(prefix) {
        const rows = this.fleet[prefix]?.rows || [];
        if (!this.onlyProcessing) return rows;
        return rows.filter((r) => (r.states.Running ?? 0) > 0);
    },
    flash(text, kind) {
        this.toast = { text, kind };
        if (this._toastTimer) clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toast = null; }, 2600);
    },

    // ---------- formatting ----------
    fmt(v) {
        return (v === null || v === undefined) ? '—' : Number(v).toLocaleString('en-US');
    },
    trendMeta() {
        const d = this.gauges.combined?.flow_delta_10m;
        if (d === null || d === undefined) return { label: 'NO DATA', color: 'var(--fg-mute)' };
        if (d > 0) return { label: `GROWING +${this.fmt(d)} / 10M`, color: 'var(--danger)' };
        if (d < 0) return { label: `DRAINING ${this.fmt(d)} / 10M`, color: 'var(--pnl-up-fg)' };
        return { label: 'FLAT / 10M', color: 'var(--fg-mute)' };
    },
    fleetSub(key) {
        const f = this.gauges.fleets || {};
        return `CALC ${this.fmt(f.default?.[key])} · TRADING ${this.fmt(f.trading?.[key])}`;
    },
    stateCount(row, state) {
        return row.states[state] ?? 0;
    },
    rowTotal(row) {
        return Object.values(row.states).reduce((a, b) => a + b, 0);
    },
});
