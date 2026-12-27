// Shared controller for the sortable / filterable / pageable position
// tables. Rows are server-rendered <tbody data-row> blocks (main row +
// expandable detail row); sorting reorders them in the DOM, filtering
// and pagination toggle their visibility.
window.posTable = (cfg) => ({
    // Per-section UI state (which row is expanded, sort, filter, page)
    // is persisted in a global store keyed by cfg.key, so it survives
    // the 10s content swap — an expanded row stays open, the chosen
    // sort/filter/page stick.
    key: cfg.key || cfg.sortKey,
    filter: 'ALL',
    query: '',
    sortKey: cfg.sortKey,
    sortDir: 'desc',
    per: cfg.per || 0,
    page: 0,
    pageCount: 1,
    count: 0,
    open: null,
    _store() {
        if (! window.Alpine.store('posUi')) window.Alpine.store('posUi', {});
        return window.Alpine.store('posUi');
    },
    init() {
        const s = this._store()[this.key] || {};
        this.filter = s.filter ?? 'ALL';
        this.query = s.query ?? '';
        this.sortKey = s.sortKey ?? cfg.sortKey;
        this.sortDir = s.sortDir ?? 'desc';
        this.page = s.page ?? 0;
        this.open = s.open ?? null;
        // Typing in the search box is the same event as pressing a
        // filter: back to page one, collapse any open row, re-filter.
        this.$watch('query', () => { this.page = 0; this.open = null; this.persist(); this.update(); });
        this.update();
    },
    persist() {
        this._store()[this.key] = {
            filter: this.filter, query: this.query, sortKey: this.sortKey, sortDir: this.sortDir,
            page: this.page, open: this.open,
        };
    },
    setFilter(f) { this.filter = f; this.page = 0; this.open = null; this.persist(); this.update(); },
    clearQuery() { this.query = ''; },

    /**
     * Does this row answer the search box? Markets are stored by token
     * (TOSHI), while a trader naturally types the pair (TOSHIUSDT), so
     * a query that is the token plus a quote currency still matches.
     * Side and close reason are searchable too — "short", "stop".
     */
    matchesQuery(row) {
        const q = this.query.trim().toLowerCase().replace(/[^a-z0-9]/g, '');

        if (q === '') return true;

        const sym = (row.dataset.sSym || '').toLowerCase().replace(/[^a-z0-9]/g, '');
        const quotes = ['usdt', 'usdc', 'usd', 'busd', 'perp'];

        if (sym !== '' && (sym.includes(q) || quotes.some((quote) => q === sym + quote))) return true;

        return [row.dataset.side, row.dataset.sReason]
            .filter(Boolean)
            .some((field) => field.toLowerCase().replace(/[^a-z0-9]/g, '').includes(q));
    },
    setSort(key) {
        this.sortDir = this.sortKey === key ? (this.sortDir === 'asc' ? 'desc' : 'asc') : 'desc';
        this.sortKey = key;
        this.persist();
        this.update();
    },
    setPage(p) { this.page = p; this.open = null; this.persist(); this.update(); },
    toggle(id) { this.open = this.open === id ? null : id; this.persist(); },
    update() {
        const table = this.$refs.table;
        const rows = Array.from(table.querySelectorAll('tbody[data-row]'));
        const val = (r) => {
            const raw = r.getAttribute('data-s-' + this.sortKey) ?? '';
            if (raw === '') return null;
            const n = parseFloat(raw);
            return isNaN(n) ? raw : n;
        };
        rows.sort((a, b) => {
            const va = val(a), vb = val(b);
            // Unknown values go last whichever way the column is sorted.
            if (va === null || vb === null) return (va === null ? 1 : 0) - (vb === null ? 1 : 0);
            const c = (typeof va === 'string' || typeof vb === 'string')
                ? String(va).localeCompare(String(vb))
                : va - vb;
            return this.sortDir === 'asc' ? c : -c;
        });
        rows.forEach((r) => table.appendChild(r));
        const visible = rows.filter((r) => (this.filter === 'ALL' || r.dataset.side === this.filter) && this.matchesQuery(r));
        this.count = visible.length;
        if (this.per) {
            this.pageCount = Math.max(1, Math.ceil(visible.length / this.per));
            if (this.page > this.pageCount - 1) this.page = this.pageCount - 1;
        }
        const from = this.per ? this.page * this.per : 0;
        const to = this.per ? from + this.per : visible.length;
        rows.forEach((r) => { r.style.display = 'none'; });
        visible.forEach((r, i) => { if (i >= from && i < to) r.style.display = ''; });
    },
});

// Page-level auto-refresh + reconcile. Two independent cadences,
// both only while the user is on this page:
//   • 10s — re-fetch the page, swap the #posContent fragment, re-init
//     the Alpine inside (posTable, x-collapse). Cheap DB read.
//   • 5min — reconcile DB vs exchange via the live data() endpoint
//     (one call per account). Drift lands in the global `reconcile`
//     store keyed by position id, so a drifting row auto-expands and
//     shows a warning icon — and survives the 10s content swaps.
window.positionsRefresh = (url, dataUrl, accountIds) => ({
    url,
    dataUrl,
    accountIds: accountIds || [],
    spinning: false,
    // The last refresh failed, so what is on screen is older than it looks.
    stale: false,
    _timer: null,
    _recTimer: null,
    _destroyed: false,
    init() {
        if (! window.Alpine.store('reconcile')) {
            window.Alpine.store('reconcile', { drift: {}, orderDrift: {}, orphans: 0, checking: false, lastAt: null, asOfSeconds: null, failed: 0, missing: 0, total: 0, byAccount: {} });
        }
        // Which order comparisons the user has opened; kept here so
        // the content swap does not close them.
        if (! window.Alpine.store('posSync')) {
            window.Alpine.store('posSync', {});
        }
        // An account with nothing to show yet still polls, so its
        // first position appears without a reload.
        if (this.accountIds.length) {
            this._timer = setInterval(() => this.refresh(), 10000);
        }
        if (this.$refs.content) {
            this.reconcile();                                       // initial check on landing
            this._recTimer = setInterval(() => this.reconcile(), 300000);  // every 5 min
        }
    },
    // wire:navigate swaps the body but the intervals outlive the DOM
    destroy() {
        this._destroyed = true;
        if (this._timer) clearInterval(this._timer);
        if (this._recTimer) clearInterval(this._recTimer);
        this._timer = this._recTimer = null;
    },
    async refresh() {
        // Skip while the tab is hidden. This refresh re-fetches and
        // rebuilds the whole view (DOMParser + innerHTML swap + Alpine
        // re-init); doing that every 10s in a backgrounded tab churns
        // memory for hours — what tripped Safari's "significant memory"
        // reload. The next visible tick picks the data back up.
        if (this.spinning || document.hidden) {
            return;
        }
        const started = Date.now();
        this.spinning = true;
        try {
            const res = await fetch(this.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const doc = res.ok ? new DOMParser().parseFromString(await res.text(), 'text/html') : null;
            if (this._destroyed) {
                return;
            }
            // A sign-in or error page is not a positions page.
            if (! doc || ! doc.querySelector('[data-positions-page]')) {
                this.stale = true;
                return;
            }
            const el = this.$refs.content;
            const fresh = doc.getElementById('posContent');
            if (! el) {
                if (fresh) window.location.reload();
                this.stale = false;
                return;
            }
            if (! fresh) {
                this.stale = true;
                return;
            }
            this.swapContent(el, fresh.innerHTML);
            this.stale = false;
        } catch (error) {
            this.stale = true;
        } finally {
            // Hold the spin ≥1s so a fast local fetch still reads as a sync.
            setTimeout(() => { this.spinning = false; }, Math.max(0, 1000 - (Date.now() - started)));
        }
    },
    // Replace the live region, then give back the search box focus,
    // its caret and each table's horizontal scroll.
    swapContent(el, html) {
        const active = document.activeElement;
        const label = active && el.contains(active) && active.tagName === 'INPUT' ? active.getAttribute('aria-label') : null;
        const caret = label ? [active.selectionStart, active.selectionEnd] : null;
        const scrolls = Array.from(el.querySelectorAll('.overflow-x-auto'), (box) => box.scrollLeft);

        if (window.Alpine?.destroyTree) window.Alpine.destroyTree(el);
        el.innerHTML = html;
        if (window.Alpine?.initTree) window.Alpine.initTree(el);

        const restore = () => {
            el.querySelectorAll('.overflow-x-auto').forEach((box, i) => { box.scrollLeft = scrolls[i] ?? 0; });
            const input = label ? el.querySelector(`input[aria-label="${label}"]`) : null;
            if (input) {
                input.focus({ preventScroll: true });
                input.setSelectionRange(caret[0], caret[1]);
            }
        };
        if (window.Alpine?.nextTick) window.Alpine.nextTick(restore);
        else restore();
    },
    // Live DB-vs-exchange reconcile across every account on the page.
    async reconcile() {
        const store = window.Alpine.store('reconcile');
        // Same hidden-tab guard as refresh() — no exchange re-check work
        // while the page isn't being looked at.
        if (store.checking || document.hidden) {
            return;
        }
        store.checking = true;
        let failed = 0;
        try {
            for (const id of this.accountIds) {
                try {
                    const res = await fetch(`${this.dataUrl}?account_id=${id}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                    if (! res.ok) {
                        throw new Error('reconcile request refused');
                    }
                    // A failed account keeps what was last proven about it.
                    store.byAccount[id] = this.accountResult(await res.json());
                } catch (error) {
                    failed++;
                }
            }
            const results = this.accountIds.map((id) => store.byAccount[id]).filter(Boolean);
            const ages = results.map((result) => result.asOfSeconds).filter((age) => age !== null);
            store.drift = Object.assign({}, ...results.map((result) => result.drift));
            store.orderDrift = Object.assign({}, ...results.map((result) => result.orderDrift));
            store.orphans = results.reduce((sum, result) => sum + result.orphans, 0);
            store.asOfSeconds = ages.length ? Math.max(...ages) : null;
            store.missing = results.filter((result) => result.snapshotsMissing).length;
            store.failed = failed;
            store.total = this.accountIds.length;
            store.lastAt = Date.now();
        } finally {
            store.checking = false;
        }
    },
    accountResult(json) {
        if (! Array.isArray(json?.pairs)) {
            throw new Error('not a reconcile answer');
        }
        // Only PROVEN mismatches count. 'transient' (mid-flight) and
        // 'unverified' (no snapshot source to check against) are
        // explicitly not drift — the old catch-all `!== 'synced'`
        // is how an unreachable exchange read as "12 out of sync".
        const bad = ['drift', 'db_only', 'exchange_only'];
        const drift = {};
        const orderDrift = {};
        json.pairs.forEach((pair) => {
            const posFields = pair.position_drift_fields || [];
            const driftingOrders = (pair.orders || []).filter((o) => bad.includes(o.status));
            const misaligned = bad.includes(pair.status) || posFields.length > 0 || driftingOrders.length > 0;
            // Position-level drift, keyed by DB position id (lines up with rowId).
            if (misaligned && pair.db && pair.db.id) {
                drift[pair.db.id] = { status: pair.status, posFields, orderDrift: driftingOrders.length };
            }
            // Per-order drift, keyed by DB order id, so the exact
            // order is marked and its exchange values are shown.
            driftingOrders.forEach((o) => {
                if (o.db && o.db.id) {
                    orderDrift[o.db.id] = { status: o.status, fields: o.drift_fields || [], exchange: o.exchange };
                }
            });
        });

        return {
            drift,
            orderDrift,
            orphans: (json.orphan_orders || []).length,
            asOfSeconds: json.exchange_as_of_seconds ?? null,
            snapshotsMissing: !! json.exchange_snapshots_missing,
        };
    },
    // "In sync" only when every account was really checked.
    reconcileStatus(store) {
        const mismatches = Object.keys(store?.drift || {}).length + (store?.orphans || 0);
        const failed = store?.failed || 0;
        const missing = store?.missing || 0;
        const total = store?.total || 0;
        const of = (count) => total > 1 ? ` ${count} of ${total} accounts` : '';

        if (! mismatches && ! failed && total && missing === total) {
            return { tone: 'mute', text: 'No exchange picture yet — nothing to compare against' };
        }
        const parts = [];
        if (mismatches) parts.push(`${mismatches} out of sync`);
        if (failed) parts.push(`Could not check${of(failed)}`);
        if (missing) parts.push(`No exchange picture${total > 1 ? ` for${of(missing)}` : ''}`);

        return parts.length
            ? { tone: mismatches || failed ? 'warn' : 'mute', text: parts.join(' · ') }
            : { tone: 'ok', text: 'In sync with exchange' };
    },
});
