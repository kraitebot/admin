// Backtesting console — single-token ladder backtester wired to the five
// BacktrackingController endpoints. Flow: Fetch → Verify → Run → Approve,
// with an optional AI Insights side-trip after Run. All server I/O goes
// through hubUiFetch (CSRF + JSON + { ok, data }).
window.btConsole = (config) => ({
    // ---- injected ----
    symbols: config.symbols,
    defaults: config.defaults,
    timeframes: config.timeframes,
    routes: config.routes,
    envelope: config.envelope,

    // ---- selection + form ----
    selId: null,
    // Default to the daily timeframe; fall back to the first available.
    tf: config.timeframes.includes('1d') ? '1d' : (config.timeframes[0] || '1d'),
    cfg: {},
    selOpen: false,
    cfgOpen: false,                      // Config card collapsed by default
    query: '',
    filters: { top100: false, approved: false, notConcluded: false, immediateTradeable: false },

    // ---- async results ----
    cov: null,
    fetchReport: null,
    fetchOpen: true,
    busy: null,                          // 'fetch' | 'verify' | 'run' | 'decide'
    result: null,                        // raw server result { rows, totals, regimes, meta }
    tested: null,                        // token, timeframe and values the shown result was run with
    rowsTruncated: false,                // the failure list was cut at the server cap
    pair: null,
    reviews: {},                         // id -> status override
    decisions: {},                       // id -> decision timestamp override
    ai: { loading: false, text: null, model: null },
    coverageWarning: null,               // advisory: graded on imperfect data
    coverageProgress: null,              // live "Fetching history… N/M" during the ensure-coverage block
    adjust: { loading: false, done: false, candidates: null, best: null }, // smart-adjustment search (5–10 bad band)

    // ---- SL-coverage card side filter ----
    dirFilter: 'all',

    // ---- overlays ----
    toast: null,
    _toastTimer: null,

    // ---- lifecycle ----
    _destroyed: false,                   // set when the page is left
    _aiSeq: 0,                           // an AI answer for an older run is dropped
    _pollAbort: null,

    // ================= static meta =================
    REVIEW_META: {
        approved: { label: 'Approved',     color: 'var(--pnl-up-fg)' },
        rejected: { label: 'Rejected',     color: 'var(--pnl-down-fg)' },
        null:     { label: 'Not reviewed', color: 'var(--fg-mute)' },
    },
    GRADE_COLOR: { A: 'var(--pnl-up-fg)', B: '#15b8a6', C: 'var(--warn)', D: '#ff8a3d', F: 'var(--danger)' },

    // Explainer copy for every results label. Keyed by the topic the
    // inline "[?]" dots pass to openHelp(); body is markdown rendered
    // through renderMd() in the help modal. Definitions track the
    // simulator + AI-insights semantics so the panel is self-documenting.
    HELP_META: {
        cov_earliest: { t: 'Earliest candle', s: 'Oldest stored candle for this token & timeframe.', b: "Oldest candle present for this token and timeframe. The backtest can only simulate trades from this point forward — anything before it is invisible to the engine, so a token listed mid-window simply has a later earliest." },
        cov_latest: { t: 'Latest candle', s: 'Most recent stored candle — Fetch pulls forward to now.', b: "Newest candle present. It should be the **last closed candle** (fresh). If the data is stale, the run is still graded but carries a **warning** — whether to approve on it stays your decision." },
        cov_candles: { t: 'Candles', s: 'Total candles available across the window.', b: "Total OHLCV candles in the window. Each candle is a possible simulated entry, so more candles means a statistically stronger grade. Thin history is penalised by the sample-size guard." },
        cov_contiguity: { t: 'Contiguity', s: 'Share of the window with no gaps — gaps weaken the grade.', b: "Percentage of expected candles actually present, with no gaps.\n\n- **100%** — an unbroken series\n- **Below 100%** — missing candles that could bias the result\n\nBelow **99%**, or with any gap, the run is still graded but carries a warning." },
        grade_verdict: { t: 'Grade · verdict', s: 'Letter grade and a one-line read on this config.', b: "The simulator's letter grade (**A–F**) for this exact config, plus a one-line plain-English verdict.\n\n- **A / B** — system proposes *approve*\n- **C** — borderline, review manually\n- **D / F** — proposes *reject*\n\nThe grade blends win rate, risk, ladder depth and speed into one call — **capped by the stop-loss decision rule** so it can never contradict the proposal: more than 10 stop-loss hits grades at best **D**, 5–10 at best **C**." },
        overall_score: { t: 'Overall score', s: 'Composite 0–100 score across pass rate, risk and regime stability.', b: "Composite score from **0–100** behind the grade. It blends pass rate, risk (Max MAE), average rung depth and throughput. Higher is better — the single headline number for the config." },
        risk_score: { t: 'Risk score', s: '0–100 risk score — higher means more drawdown / liquidation exposure.', b: "Risk sub-score from **0–100** — **lower is better**. Driven mainly by Max MAE and how often the ladder reaches its deepest rung, i.e. how close the config flirts with liquidation. A high pass rate with a high risk score is still a dangerous config." },
        pass_rate: { t: 'Pass rate', s: 'Resolved sims that closed in profit — TP hit or WAP rebound.', b: "Share of **resolved** simulations that closed in profit — a take-profit on the market leg, or a weighted-average-price rebound. Inconclusive sims are excluded. This is the core *does this config win?* number." },
        max_daily_amplitude: { t: 'Max daily amplitude %', s: 'Largest price range recorded inside one UTC calendar day.', b: "For every **UTC calendar day**, this takes the lowest candle low and highest candle high, then calculates **(high − low) ÷ previous daily close × 100** — matching Binance's daily range percentage.\n\nThe first available day has no prior close and is excluded. This measures market movement only — independent of trade direction, ladder settings and simulated outcomes." },
        avg_rung_depth: { t: 'Avg rung depth', s: 'Average ladder rung reached before close, out of ' + config.envelope.totalLimitOrders + '.', b: "Average ladder rung reached across all sims, out of **" + config.envelope.totalLimitOrders + "**. Higher means the strategy averaged-down deeper on average — more capital committed per trade and more exposure if price keeps running." },
        avg_to_profit: { t: 'Avg → profit', s: 'Mean candles from entry to a profitable close.', b: "Average number of candles from entry to a profitable close. Lower is better: faster closes free capital sooner and compound the small edge more often." },
        p95_to_profit: { t: 'P95 → profit', s: '95th-percentile candles to profit — the slow tail.', b: "The 95th-percentile candles-to-profit — **95% of winning trades closed within this many candles**. It exposes the slow tail the average hides: rare trades that lock capital for a long time." },
        sample_size: { t: 'Sample size', s: 'Sims behind these stats — thin samples weaken the verdict.', b: "Number of simulations behind the stats. Every start candle simulates **both LONG and SHORT**, so sims ≈ 2× start candles.\n\nThe statistical threshold is **180 start candles** (~half a year of daily data): below it the grade takes a thinness penalty and the proposal falls back to *review manually* — the verdict simply doesn't have enough evidence yet." },
        verdict_breakdown: { t: 'Verdict breakdown', s: 'How every simulation closed, split by outcome class.', b: "How every simulation ended:\n\n- **TP off market leg** — hit take-profit on the opening market leg alone, before any limit rung filled. The cleanest win.\n- **Reboundable (WAP)** — deeper rungs filled, then a weighted-average-price retrace closed it in profit. The martingale working as designed.\n- **Stopped out** — hit stop-loss after the deepest rung. A realised loss — the failure mode that matters for risk.\n- **Inconclusive** — ran out of forward data before TP or SL fired (usually very recent starts). Not actionable, excluded from pass rate.\n- **Skipped (sizing)** — the trade couldn't even be placed (order sizing rejected for this token's price/lot rules). Shown only when present: many skips mean the run tested less than it looks like." },
        sl_coverage: { t: 'Stop-loss coverage', s: 'The SL width that would have absorbed each share of the stops.', b: "For each share of this run's **stopped trades** (25% / 50% / 75% / all), the stop-loss width that would have absorbed them — shown per direction, since a token often bleeds differently up vs down.\n\nRead it as a *price tag* on rescuing stops by widening SL:\n\n- **Small deltas** — most stops were near-misses; a slightly wider SL is a cheap fix.\n- **A huge \"All\" value** — some stops were deep trend events; no reasonable SL saves them, so attack severity (fewer rungs, less leverage) instead.\n\nRemember the loss math: a wider SL on a fully-filled ladder multiplies the realised loss per stop." },
        rung_distribution: { t: 'Rung distribution', s: 'How deep into the ' + config.envelope.totalLimitOrders + '-rung ladder sims went before resolving.', b: "How many sims reached each ladder rung — i.e. filled that limit order.\n\n**Rung 1** is shallow; **Rung " + config.envelope.totalLimitOrders + "** is the deepest level of averaging-down and carries the most liquidation risk. The reach rate of the **deepest** rung is the single most important risk signal — a config that often hits its deepest rung is one bad trend away from a large loss." },
        config_echo: { t: 'Tested config', s: 'The exact ladder parameters this run used.', b: "The exact parameters this run was graded on:\n\n- **TP** — take-profit %, recomputed off WAP after each rung fill\n- **SL** — stop-loss %, arms only after the deepest rung is touched\n- **Gap L / Gap S** — % spacing between ladder rungs for long / short\n- **Lev** — leverage on notional (fixed " + config.envelope.leverage + "× for backtests; ~" + (100 / config.envelope.leverage) + "% adverse ≈ liquidation)\n- **Mult** — per-rung quantity multipliers; **[" + config.envelope.multipliers.join(',') + "]** doubles each rung, so 1+2+4+8+16 = **31×** the market leg at full fill\n- **Window** — the history span and timeframe simulated" },
    },

    // Watch the universe filters: if the chosen token drops out of the
    // filtered set, hand selection to the first token that survives
    // (full selectToken reset), or clear it when nothing matches.
    // Search typing (`query`) deliberately does NOT re-select.
    init() {
        // Publish this console's help topics to the global help store so
        // the shared x-ui.help-dot / x-ui.help-modal components can render them.
        this.$store.help.register(this.HELP_META);

        this.$watch('filters', () => {
            if (this.selId === null || this.tokenLocked) return;
            if (this.filteredSymbols.some((s) => s.id === this.selId)) return;
            const first = this.filteredSymbols[0];
            if (first) { this.selectToken(first); } else { this.selId = null; }
        });
    },

    // Leaving the page stops the coverage poll and drops late answers.
    destroy() {
        this._destroyed = true;
        this._pollAbort?.abort();
        if (this._toastTimer) clearTimeout(this._toastTimer);
    },

    // ================= derived =================
    get selected() { return this.symbols.find((s) => s.id === this.selId) || null; },
    // Token switching is locked while any server op runs against the
    // current selection — a mid-run swap would show one token's results
    // under another token's header (and applyAdjustment would push the
    // wrong config).
    get tokenLocked() { return !!this.busy || this.adjust.loading; },
    get status() {
        if (!this.selected) return null;
        return this.reviews[this.selected.id] !== undefined ? this.reviews[this.selected.id] : this.selected.status;
    },
    // Approve only ever sends what was tested, so it is offered only
    // while the form still shows the token, timeframe and values of the run.
    get configMatchesResult() {
        const sent = this.tested;
        if (!this.result || !sent || sent.selId !== this.selId || sent.tf !== this.tf) return false;
        const same = (value) => value === '' || value == null ? '' : Number(value);

        return ['tp', 'sl', 'gapL', 'gapS'].every((key) => same(this.cfg[key]) === same(sent.cfg[key]));
    },
    reviewMeta(status) { return this.REVIEW_META[status == null ? 'null' : status] || this.REVIEW_META.null; },

    // When the standing decision was taken. Reads the fresh value first
    // so a decision made in this session dates itself immediately.
    get decidedAt() {
        if (!this.selected) return null;
        const stamp = this.decisions[this.selected.id] !== undefined
            ? this.decisions[this.selected.id]
            : this.selected.decidedAt;

        if (!stamp) return null;

        const at = new Date(stamp);

        return isNaN(at.getTime()) ? null : at;
    },
    get decidedAtLabel() {
        const at = this.decidedAt;

        if (!at) return null;

        return at.toLocaleString(undefined, {
            day: '2-digit', month: 'short', year: 'numeric',
            hour: '2-digit', minute: '2-digit',
        });
    },

    // Pull the configuration the token is actually live with — the one
    // the standing decision was taken against — back into the form, so
    // a re-test starts from the approved conditions instead of the
    // account defaults selectToken() seeds.
    get hasLiveConfiguration() {
        const s = this.selected;

        return !!s && !!(s.liveTp || s.liveSl || s.gapL || s.gapS);
    },
    loadLiveConfiguration() {
        const s = this.selected;

        if (!s || this.tokenLocked || !this.hasLiveConfiguration) return;

        this.cfg = {
            ...this.cfg,
            tp: s.liveTp || this.cfg.tp,
            sl: s.liveSl || this.cfg.sl,
            gapL: s.gapL || this.cfg.gapL,
            gapS: s.gapS || this.cfg.gapS,
        };
        this.cfgOpen = true;
        this.flashToast('Loaded the configuration this token is live with', 'ok');
    },

    quoteOrder(q) { return q === 'USDT' ? 0 : q === 'USDC' ? 1 : 2; },
    // Stable per-token hue → each coin gets its own avatar without inventing brand palettes.
    tokenHue(sym) { let h = 0; for (let i = 0; i < sym.length; i++) { h = (h * 31 + sym.charCodeAt(i)) >>> 0; } return Math.round(((h * 0.6180339887) % 1) * 360); },
    get filteredSymbols() {
        const q = this.query.toLowerCase();
        return this.symbols.filter((s) => {
            // Token-universe filters (the checkboxes below the selector).
            if (this.filters.top100 && (s.rank == null || s.rank > 100)) return false;
            // Every checked filter narrows the current result set. This
            // keeps combinations such as Immediate Tradeable + Top 100
            // as a strict intersection.
            if (this.filters.approved && s.status !== 'approved') return false;
            if (this.filters.notConcluded && s.status != null) return false;
            if (this.filters.immediateTradeable && ! s.immediateTradeable) return false;
            // Search query.
            return (s.token + ' ' + s.quote).toLowerCase().includes(q);
        });
    },
    // Live universe counts — always over the FULL symbol set, so each
    // checkbox shows its total reach regardless of the others' state.
    get countTop100() { return this.symbols.filter((s) => s.rank != null && s.rank <= 100).length; },
    get countApproved() { return this.symbols.filter((s) => s.status === 'approved').length; },
    get countNotConcluded() { return this.symbols.filter((s) => s.status == null).length; },
    get countImmediateTradeable() { return this.symbols.filter((s) => s.immediateTradeable).length; },
    get quoteGroups() {
        const quotes = [...new Set(this.filteredSymbols.map((s) => s.quote))]
            .sort((a, b) => this.quoteOrder(a) - this.quoteOrder(b) || a.localeCompare(b));
        return quotes.map((q) => ({ quote: q, items: this.filteredSymbols.filter((s) => s.quote === q) }));
    },

    // ================= selection =================
    selectToken(s) {
        if (this.tokenLocked) return;
        this.selId = s.id;
        this.selOpen = false;
        this.query = '';
        this.cfg = {
            tp: this.defaults.tp_percent, sl: this.defaults.sl_percent,
            gapL: s.gapL, gapS: s.gapS,
        };
        this.cov = null; this.fetchReport = null; this.result = null;
        this.tested = null; this.rowsTruncated = false; this._aiSeq++;
        this.ai = { loading: false, text: null, model: null };
        this.coverageWarning = null;
        this.adjust = { loading: false, done: false, candidates: null, best: null };
        this.dirFilter = 'all';
    },

    // Coverage and the fetch report belong to one timeframe.
    selectTimeframe(t) {
        if (this.tokenLocked || t === this.tf) return;
        this.tf = t;
        this.cov = null;
        this.fetchReport = null;
    },

    // ================= AJAX ops =================
    mapCov(c) {
        return {
            earliest: c.earliest || '—',
            latest: c.latest || '—',
            candles: c.total_present || 0,
            holes: c.holes_count || 0,
            contiguity: c.contiguity_percent != null ? c.contiguity_percent : 100,
            is_fresh: !!c.is_fresh,
            staleness_hours: c.staleness_hours != null ? c.staleness_hours : null,
        };
    },
    coverageWindowCovered(c) {
        if (!c || !c.earliest || c.earliest === '—') return false;
        const earliest = new Date(c.earliest.replace(' ', 'T') + 'Z');
        const requiredSince = new Date();
        requiredSince.setUTCHours(0, 0, 0, 0);
        requiredSince.setUTCDate(1);
        requiredSince.setUTCMonth(requiredSince.getUTCMonth() - 24);
        return earliest <= requiredSince;
    },
    coverageHealthy(c) {
        return !!c && c.is_fresh && c.holes === 0 && this.coverageWindowCovered(c);
    },
    coverageLabel(c) {
        if (!c.is_fresh) return `Stale — ${c.staleness_hours != null ? Math.round(c.staleness_hours) + 'h behind' : 'not current'}`;
        if (c.holes > 0) return `${c.holes} gap${c.holes > 1 ? 's' : ''} · ${c.contiguity}% contiguity`;
        if (!this.coverageWindowCovered(c)) return `Thin history — ${c.candles} candles`;
        return 'Complete & live';
    },

    async doFetch() {
        if (!this.selected || this.busy) return false;
        this.busy = 'fetch';
        const { ok, data } = await hubUiFetch(this.routes.fetch, { body: {
            exchange_symbol_id: this.selected.id,
            timeframe: this.tf,
        } });
        if (this._destroyed) return false;
        this.busy = null;
        if (!ok) { this.flashToast(data.error || data.message || 'Fetch failed', 'error'); return false; }

        // One source answering is not the same as all of them working.
        const problems = !!(data.vision_error || data.rest_error || data.taapi_error)
            || !!data.vision?.errors?.length
            || !!data.rest?.gaps?.skipped?.length
            || !!data.has_holes
            || !data.coverage;

        this.fetchReport = {
            warn: problems,
            message: data.message,
            vision: data.vision
                ? { text: `${data.vision.months_downloaded || 0} new + ${data.vision.months_already_covered || 0} months covered`, sub: `+${(data.vision.candles_upserted || 0).toLocaleString()} candles` }
                : (data.vision_error ? { text: 'skipped — ' + data.vision_error, sub: '', err: true } : null),
            rest: data.rest
                ? { text: `${data.rest.inserted || 0} forward · ${(data.rest.gaps && data.rest.gaps.inserted) || 0} gap-fill across ${(data.rest.gaps && data.rest.gaps.gaps_found) || 0} gap(s)`, sub: data.rest.skipped ? 'already current' : 'caught up to head' }
                : (data.rest_error ? { text: 'skipped — ' + data.rest_error, sub: '', err: true } : null),
            taapi: data.taapi
                ? (data.taapi.skipped
                    ? { text: 'already current', sub: 'latest ' + (data.taapi.latest || '—') }
                    : { text: `${data.taapi.inserted || 0} candles topped up`, sub: 'latest ' + (data.taapi.latest || '—') })
                : (data.taapi_error ? { text: 'skipped — ' + data.taapi_error, sub: '', err: true } : null),
        };
        this.fetchOpen = true;
        if (data.coverage) this.cov = this.mapCov(data.coverage);
        this.flashToast(problems ? 'Fetched with problems — see the fetch report' : 'History fetched', problems ? 'warn' : 'ok');

        return true;
    },

    async doVerify() {
        if (!this.selected || this.busy) return;
        this.busy = 'verify';
        const { ok, data } = await hubUiFetch(this.routes.verify, { body: {
            exchange_symbol_id: this.selected.id,
            timeframe: this.tf,
        } });
        if (this._destroyed) return;
        this.busy = null;
        if (!ok) { this.flashToast(data.error || data.message || 'Verify failed', 'error'); return; }
        this.cov = this.mapCov(data.coverage);
    },

    // Best-effort coverage fetch. Kicks off the ensure-coverage step
    // block (detect period → Vision → REST/fillGaps → TAAPI → verify) on
    // the worker fleet and polls it to completion, topping the candles up
    // as far as the sources allow. It does NOT block the grade or the
    // decision: if the data is still stale or gappy afterwards it leaves
    // a warning up and the run grades on what's present (the server
    // attaches the same warning).
    async ensureCoverage(exchangeSymbolId, timeframe) {
        this.coverageProgress = 'Checking coverage…';
        const { ok, data } = await hubUiFetch(this.routes.ensure, { body: {
            exchange_symbol_id: exchangeSymbolId,
            timeframe: timeframe,
        } });
        if (this._destroyed) return false;
        if (!ok || !data.block_uuid) {
            this.coverageProgress = null;
            this.flashToast(data.error || data.message || 'Could not start coverage fetch', 'error');
            return false;
        }
        return await this.pollCoverage(data.block_uuid);
    },

    // Poll the coverage block until it lands. Updates the live progress
    // label + the coverage snapshot. ~5min hard timeout (worker fleet may
    // be down), after which the run grades on what is stored.
    async pollCoverage(blockUuid) {
        const POLL_MS = 3000, TIMEOUT_MS = 300000, REQUEST_MS = 20000, started = Date.now();
        const labels = {
            queued: 'Queued for coverage fetch…',
            checking: 'Checking coverage…',
            daemon_slow: 'Waiting for worker fleet…',
            fetching: 'Fetching history…',
            done: 'Coverage verified',
            failed: 'Coverage fetch failed',
        };
        while (!this._destroyed) {
            if (Date.now() - started > TIMEOUT_MS) {
                this.coverageProgress = null;
                this.flashToast('Coverage timed out — worker fleet may be down. Try again, or use manual Fetch.', 'error');
                return false;
            }
            // A request that never answers must not hold the loop past its bound.
            this._pollAbort = new AbortController();
            const giveUp = setTimeout(((controller) => () => controller.abort())(this._pollAbort), REQUEST_MS);
            const { ok, data } = await hubUiFetch(this.routes.status + '?block_uuid=' + encodeURIComponent(blockUuid), { method: 'GET', signal: this._pollAbort.signal });
            clearTimeout(giveUp);
            if (this._destroyed) break;
            if (ok && data) {
                let label = labels[data.state] || 'Fetching…';
                if (data.state === 'fetching' && data.steps_total) label += ` ${data.steps_done}/${data.steps_total}`;
                this.coverageProgress = label;
                if (data.coverage) this.cov = this.mapCov(data.coverage);

                if (data.state === 'done') {
                    this.coverageProgress = null;
                    if (data.ready) return true;
                    this.coverageWarning = 'Coverage warning: ' + (data.reason || 'data incomplete') + ' — graded on the available candles. Fetch more or pick a token with fuller history for a clean read.';
                    this.flashToast('Graded on imperfect data — ' + (data.reason || 'incomplete'), 'warn');
                    return false;
                }
                if (data.state === 'failed') {
                    this.coverageProgress = null;
                    this.flashToast(data.error || 'Coverage fetch failed', 'error');
                    return false;
                }
            }
            await new Promise((r) => setTimeout(r, POLL_MS));
        }

        return false;
    },

    async doRun() {
        if (!this.selected || this.tokenLocked) return;
        this.busy = 'run';
        this.result = null;
        this.tested = null;
        this.rowsTruncated = false;
        this._aiSeq++;
        this.ai = { loading: false, text: null, model: null };
        this.coverageWarning = null;
        this.coverageProgress = null;
        this.adjust = { loading: false, done: false, candidates: null, best: null };

        const sent = {
            selId: this.selected.id,
            tf: this.tf,
            cfg: { tp: this.cfg.tp, sl: this.cfg.sl, gapL: this.cfg.gapL, gapS: this.cfg.gapS },
            approved: false,
        };

        // Best-effort: pull fresh candles / fill gaps via the dispatcher
        // fleet first — but DON'T block the grade. If the data is still
        // imperfect (stale or a gap) ensureCoverage leaves a warning up
        // and we grade on what's present anyway; the alert is loud.
        await this.ensureCoverage(sent.selId, sent.tf);
        if (this._destroyed) return;
        this.coverageProgress = null;

        const { ok, data } = await hubUiFetch(this.routes.run, { body: {
            exchange_symbol_id: sent.selId,
            timeframe: sent.tf,
            tp_percent: Number(sent.cfg.tp),
            sl_percent: Number(sent.cfg.sl),
            gap_long_percent: sent.cfg.gapL ? Number(sent.cfg.gapL) : null,
            gap_short_percent: sent.cfg.gapS ? Number(sent.cfg.gapS) : null,
        } });
        if (this._destroyed) return;
        this.busy = null;
        if (!ok) { this.flashToast(data.error || data.message || 'Backtest failed', 'error'); return; }
        this.tested = sent;
        this.result = data.result;
        this.rowsTruncated = !!data.rows_truncated;
        if (data.coverage) this.cov = this.mapCov(data.coverage);
        // The run is the authority on the data it graded.
        this.coverageWarning = data.coverage_warning || null;
        this.pair = data.pair;
    },

    async doAI() {
        if (!this.result || !this.tested || this.ai.loading) return;
        const seq = ++this._aiSeq;
        const sent = this.tested;
        this.ai = { loading: true, text: null, model: null };
        const failures = (this.result.rows || []).filter((r) => r.status === 'stopped_out' || r.status === 'inconclusive');
        const { ok, data } = await hubUiFetch(this.routes.ai, { body: {
            exchange_symbol_id: sent.selId,
            timeframe: sent.tf,
            totals: this.result.totals,
            regimes: this.result.regimes,
            meta: this.result.meta,
            config: {
                tp_percent: sent.cfg.tp, sl_percent: sent.cfg.sl,
                gap_long_percent: sent.cfg.gapL, gap_short_percent: sent.cfg.gapS,
                total_limit_orders: this.envelope.totalLimitOrders, multipliers: this.envelope.multipliers.join(','),
                leverage: this.envelope.leverage, margin: this.envelope.margin,
            },
            rows: failures,
        } });
        if (this._destroyed || seq !== this._aiSeq) return;
        if (!ok) {
            this.ai = { loading: false, text: null, model: null };
            this.flashToast(data.error || data.errors?.config?.[0] || (data.status === 429 ? 'Rate limited — wait a moment' : 'AI insights failed'), 'error');
            return;
        }
        this.ai = { loading: false, text: data.insights, model: data.model };
    },

    // ================= smart adjustment (5–10 bad band) =================
    // Tries small gap / SL bumps (+0.5 / +1.0 / +1.5%) server-side and
    // reports which, if any, drops the token under the approve threshold.
    async suggestAdjustment() {
        if (!this.selected || this.tokenLocked) return;
        this.adjust = { loading: true, done: false, candidates: null, best: null };
        const { ok, data } = await hubUiFetch(this.routes.adjust, { body: {
            exchange_symbol_id: this.selected.id,
            timeframe: this.tf,
            tp_percent: Number(this.cfg.tp),
            sl_percent: Number(this.cfg.sl),
            // Empty means the token's stored gap, as in a run.
            gap_long_percent: this.cfg.gapL ? Number(this.cfg.gapL) : null,
            gap_short_percent: this.cfg.gapS ? Number(this.cfg.gapS) : null,
        } });
        if (this._destroyed) return;
        if (!ok) {
            this.adjust = { loading: false, done: false, candidates: null, best: null };
            this.flashToast(data.error || data.message || 'Adjustment search failed', 'error');
            return;
        }
        this.adjust = { loading: false, done: true, candidates: data.candidates, best: data.best };
    },
    adjustLabel(c) {
        return c.lever === 'gap'
            ? `Wider gap +${c.delta}% → ${c.gap_long} / ${c.gap_short}`
            : `Wider SL +${c.delta}% → ${c.sl}%`;
    },
    // Apply the winning config AND immediately re-run the backtest, so
    // the operator confirms the fix in one click.
    async applyAdjustment(c) {
        if (this.tokenLocked) return;
        if (c.lever === 'gap') { this.cfg.gapL = String(c.gap_long); this.cfg.gapS = String(c.gap_short); }
        else { this.cfg.sl = String(c.sl); }
        if (!this.cfgOpen) this.cfgOpen = true;
        await this.doRun();
    },
    // Approve / reject fire immediately — no confirm step. Approve pushes
    // the tested config live; reject just flags the token.
    async submitDecision(approve) {
        if (!this.selected || this.tokenLocked) return;
        if (approve && !this.configMatchesResult) return;

        // The token and values are fixed now; the page stays locked until
        // the server answers, so a double click or a switch cannot cross over.
        const target = this.selected;
        const sent = this.tested;
        this.busy = 'decide';
        const { ok, data } = await hubUiFetch(this.routes.toggle, { body: {
            exchange_symbol_id: target.id,
            approve: approve,
            timeframe: sent ? sent.tf : this.tf,
            gap_long_percent: approve && sent.cfg.gapL ? Number(sent.cfg.gapL) : null,
            gap_short_percent: approve && sent.cfg.gapS ? Number(sent.cfg.gapS) : null,
            tp_percent: approve && sent.cfg.tp ? Number(sent.cfg.tp) : null,
            sl_percent: approve && sent.cfg.sl ? Number(sent.cfg.sl) : null,
        } });
        if (this._destroyed) return;
        this.busy = null;
        if (!ok) { this.flashToast(data.error || data.message || 'Could not save decision', 'error'); return; }
        if (sent) sent.approved = approve;
        // The server fans the decision out to every listing of the same
        // token (other quotes, other exchanges — ExchangeSymbolObserver,
        // linked by canonical symbol_id). Mirror that client-side so the
        // dropdown dots and filter counts of sibling quote rows update
        // without a reload: dropdown rows + counts read `s.status`,
        // the Decision chip reads the `reviews` override.
        this.symbols.forEach((s) => {
            if (s.symbolId !== target.symbolId) return;
            s.status = data.backtesting_review_status;
            s.decidedAt = data.backtesting_reviewed_at;
            if (approve) {
                s.immediateTradeable = false;
                s.liveTp = sent.cfg.tp ? String(sent.cfg.tp) : s.liveTp;
                s.liveSl = sent.cfg.sl ? String(sent.cfg.sl) : s.liveSl;
                s.gapL = sent.cfg.gapL ? String(sent.cfg.gapL) : s.gapL;
                s.gapS = sent.cfg.gapS ? String(sent.cfg.gapS) : s.gapS;
            }
            this.reviews[s.id] = data.backtesting_review_status;
            this.decisions[s.id] = data.backtesting_reviewed_at;
        });
        this.flashToast(approve ? 'Approved — config live' : 'Rejected — no config pushed', approve ? 'ok' : 'reject');
        // The decision buttons live at the bottom — jump the viewport
        // back up on EVERY decision (not only when auto-advance moves).
        // Instant, not smooth: Safari aborts a smooth animation when
        // the results grid collapses for the next run, stranding the
        // viewport mid-page. `.content` is the app layout's scroll
        // container (the window never scrolls).
        (this.$root.closest('.content') || window).scrollTo({ top: 0 });
        // Advance landed on a fresh token (config already reset by
        // selectToken) → fire its backtest immediately, so the review
        // loop is decide → results appear → decide, hands-free.
        if (this.advanceToNextToken(target.symbolId)) {
            await this.doRun();
        }
    },

    // After a decision, hand selection to the next token in the
    // dropdown's VISUAL order (quote groups flattened), wrapping past
    // the end back to the items before the current one. Every quote
    // variant of the just-decided token is skipped — the decision
    // already concluded them all. Nothing left to review → keep the
    // decided token selected so its badge stays on screen. Returns
    // whether the selection actually moved.
    advanceToNextToken(decidedSymbolId) {
        const order = this.quoteGroups.flatMap((g) => g.items);
        const idx = order.findIndex((s) => s.id === this.selId);
        const rotated = idx === -1 ? order : [...order.slice(idx + 1), ...order.slice(0, idx)];
        const next = rotated.find((s) => s.symbolId !== decidedSymbolId);
        if (! next) return false;
        this.selectToken(next);
        // selectToken silently refuses while tokenLocked — report the
        // ACTUAL selection change, or the caller would re-run the
        // just-decided token.
        return this.selId === next.id;
    },

    // ================= toast =================
    flashToast(text, kind) {
        this.toast = { text, kind };
        if (this._toastTimer) clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toast = null; }, 2600);
    },

    // ================= result helpers =================
    get totals() { return this.result ? this.result.totals : {}; },
    get sampleSize() {
        const t = this.totals;
        return (t.tp_market_only || 0) + (t.reboundable || 0) + (t.stops || 0) + (t.inconclusive || 0);
    },
    get resolvedSims() {
        const t = this.totals;
        return (t.tp_market_only || 0) + (t.reboundable || 0) + (t.stops || 0);
    },
    get passRate() {
        const t = this.totals;
        const r = this.resolvedSims;
        return r > 0 ? ((t.tp_market_only || 0) + (t.reboundable || 0)) / r * 100 : 0;
    },
    // System's own decision proposal. Stop-loss-hit driven (< 5 approve ·
    // 5–10 adjust · > 10 reject) — but a recommendation needs evidence
    // first: a run with zero resolved sims (no candles, every sim
    // sizing-skipped, or all inconclusive) also has zero stops and must
    // never read as "approve". Reachable for thin-history tokens since
    // the dropdown opened to all Binance symbols (v0.12.0). Below the
    // simulator's own statistical threshold (180 start candles — the
    // same line its grade penalty ramps on) the proposal falls back to
    // "review manually" instead of recommending. Reason text rides on
    // the same object so banner + reason can never disagree.
    get proposal() {
        if (! this.result) return null;
        const resolved = this.resolvedSims;
        if (resolved === 0) {
            const skipped = this.totals.skipped || 0;
            const inconclusive = this.totals.inconclusive || 0;
            const parts = [];
            if (skipped) parts.push(`${skipped} skipped (sizing rejected)`);
            if (inconclusive) parts.push(`${inconclusive} inconclusive`);
            return {
                action: 'none', verb: 'Cannot recommend — nothing simulated', color: 'var(--fg-mute)',
                reason: parts.length ? parts.join(' · ') + ' · 0 resolved' : 'No candles simulated',
            };
        }
        const starts = this.totals.candles || 0;
        const threshold = this.totals.sample_size_threshold || 180;
        if (starts < threshold) return { action: 'review', verb: 'Thin sample — review manually', color: 'var(--warn)', reason: `${starts} start candles · statistical threshold is ${threshold}` };
        const stops = this.totals.stops ?? 0;
        const stopsReason = stops === 0 ? 'No stop-loss hits across the backtest' : `${stops} stop-loss ${stops === 1 ? 'hit' : 'hits'} · approve under ${config.envelope.approveStopsBelow}`;
        if (stops < config.envelope.approveStopsBelow) return { action: 'approve', verb: 'Recommend approve', color: 'var(--pnl-up-fg)', reason: stopsReason };
        if (stops <= config.envelope.rejectStopsAbove) return { action: 'adjust', verb: 'Adjust configuration', color: 'var(--warn)', reason: stopsReason };
        return { action: 'reject', verb: 'Recommend reject', color: 'var(--pnl-down-fg)', reason: stopsReason };
    },
    get proposalReason() { return this.proposal ? this.proposal.reason : ''; },
    get verdictBars() {
        const t = this.totals;
        const bars = [
            { key: 'tp_market_only', label: 'TP off market leg', n: t.tp_market_only || 0, color: 'var(--pnl-up-fg)' },
            { key: 'reboundable',    label: 'Reboundable (WAP)', n: t.reboundable || 0,    color: '#15b8a6' },
            { key: 'stopped_out',    label: 'Stopped out',       n: t.stops || 0,          color: 'var(--pnl-down-fg)' },
            { key: 'inconclusive',   label: 'Inconclusive',      n: t.inconclusive || 0,   color: 'var(--fg-mute)', striped: true },
        ];
        // Sizing rejections — only shown when present so a run where
        // sims silently skipped is visible instead of vanishing.
        if (t.skipped) bars.push({ key: 'skipped', label: 'Skipped (sizing)', n: t.skipped, color: 'var(--fg-faint)', striped: true });
        return bars;
    },
    verdictTotal() { return this.verdictBars.reduce((a, v) => a + v.n, 0) || 1; },
    get rungBars() {
        const dist = this.totals.rung_distribution || {};
        return Object.keys(dist)
            .map((k) => ({ rung: parseInt(k, 10), n: dist[k] }))
            .filter((r) => r.rung >= 1)
            .sort((a, b) => a.rung - b.rung);
    },
    rungMax() { return Math.max(1, ...this.rungBars.map((r) => r.n)); },
    rungColor(rung) {
        const depth = this.rungBars.length;
        return rung === depth ? 'var(--pnl-down-fg)' : rung === depth - 1 ? 'var(--warn)' : 'var(--accent)';
    },
    // SL coverage tiers — per direction, the SL width that would have
    // absorbed 25/50/75/100% of the stopped trades. Only directions
    // that actually stopped are shown; null when no stops at all.
    SL_TIERS: [['p25', '25%'], ['p50', '50%'], ['p75', '75%'], ['p100', 'All']],
    get slCoverage() {
        const sc = this.totals.sl_coverage;
        if (!sc) return null;
        const dirs = ['LONG', 'SHORT']
            .map((d) => ({ dir: d, ...(sc[d] || {}) }))
            .filter((d) => (d.count || 0) > 0);
        return dirs.length ? dirs : null;
    },
    // Direction panels the card actually renders — the Side chips
    // (Both / Long / Short) narrow the coverage view.
    get slCoverageView() {
        const dirs = (this.slCoverage || []).filter((d) => this.dirFilter === 'all' || d.dir === this.dirFilter);
        return dirs.length ? dirs : null;
    },
    relativeAge(value) {
        if (!value) return '—';

        const stoppedAt = new Date(value);
        if (Number.isNaN(stoppedAt.getTime())) return '—';

        let seconds = Math.max(0, Math.floor((Date.now() - stoppedAt.getTime()) / 1000));
        if (seconds < 60) return 'just now';

        const units = [
            ['year', 31557600],
            ['month', 2629800],
            ['day', 86400],
            ['hour', 3600],
            ['minute', 60],
        ];
        const parts = [];

        for (const [unit, size] of units) {
            const amount = Math.floor(seconds / size);
            if (amount === 0) continue;

            parts.push(`${amount} ${unit}${amount === 1 ? '' : 's'}`);
            seconds -= amount * size;
            if (parts.length === 2) break;
        }

        return `${parts.join(' and ')} ago`;
    },

    // ---- config echo (meta from the run) ----
    get configEcho() {
        const m = this.result ? this.result.meta : {};
        const mult = Array.isArray(m.multipliers) ? m.multipliers.join(',') : (m.multipliers || '');
        return [
            ['TP', (m.tp_percent ?? '—') + '%'],
            ['SL', (m.sl_percent ?? '—') + '%'],
            ['Gap L', (m.gap_long_percent ?? '—') + '%'],
            ['Gap S', (m.gap_short_percent ?? '—') + '%'],
            ['Lev', (m.leverage ?? '—') + '×'],
            ['Mult', '[' + mult + ']'],
            ['Window', (m.window_since || 'all history') + ' · ' + (m.timeframe || this.tf)],
        ];
    },

    fmtNum(v) { return v == null ? '—' : Number(v).toLocaleString(); },
    fmtFixed(v, d = 1) { return v == null ? '—' : Number(v).toFixed(d); },

});
