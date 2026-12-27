// Projections page model. Past days render exchange-reported net PnL;
// future days and capital milestones compound the live wallet at an
// observed daily rate.
window.projectionsPage = (accounts, initialAccountId, dataUrl) => {
    // ---- constants ----
    const MON = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const HISTORY_MONTHS = 14;                               // calendar can page this far back
    const FUTURE_MONTHS = 72;                                // ~6 years forward

    // scenario tone — chrome only (active segment, projected totals, light cell tint)
    const TONE = {
        pess:    { label: 'Pessimistic', css: 'var(--pnl-down-fg)', activeText: '#fff' },
        neutral: { label: 'Neutral',     css: 'var(--info)',        activeText: '#fff' },
        opt:     { label: 'Optimistic',  css: 'var(--pnl-up-fg)',   activeText: '#04140d' },
    };

    // ---- formatters ----
    const fmtAbs = (a) => {
        if (!isFinite(a)) return '$∞';
        // Daily calendar cells: 2-decimal precision (Binance-style) for
        // sub-$1000 values — a day's PnL is small, so cents matter.
        if (a < 1000) return '$' + a.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        if (a >= 1e15) return '$' + a.toExponential(2).replace('e+', 'e');
        for (const [u, v] of [['T', 1e12], ['B', 1e9], ['M', 1e6], ['K', 1e3]]) if (a >= v) return '$' + (a / v).toFixed(2) + u;
        return '$' + Math.round(a).toLocaleString('en-US');
    };
    const fmtAbsFull = (a) => {
        if (!isFinite(a)) return '$∞';
        if (a < 1e7) return '$' + Math.round(a).toLocaleString('en-US');
        if (a >= 1e15) return '$' + a.toExponential(2).replace('e+', 'e');
        for (const [u, v] of [['T', 1e12], ['B', 1e9], ['M', 1e6]]) if (a >= v) return '$' + (a / v).toFixed(2) + u;
        return '$' + Math.round(a).toLocaleString('en-US');
    };
    const fmtSigned     = (n) => (n >= 0 ? '+' : '−') + fmtAbs(Math.abs(n));
    const fmtSignedFull = (n) => (n >= 0 ? '+' : '−') + fmtAbsFull(Math.abs(n));
    const fmtFull       = (n) => (n < 0 ? '−' : '') + fmtAbsFull(Math.abs(n));
    const fmtMoney      = (n) => (n < 0 ? '−' : '') + '$' + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fmtPct        = (n, d = 2) => (n >= 0 ? '+' : '−') + Math.abs(n).toFixed(d) + '%';
    const dimOf = (y, m) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate();

    // Enrich the real account list for the picker chrome (initials,
    // a per-account equity slot we fill from the live wallet on fetch).
    const ACCTS = (accounts || []).map(a => ({
        id: a.id,
        ex: a.exchange,
        tag: a.name,
        note: a.owner || '',
        mono: (a.exchange || '?').replace(/[^A-Za-z]/g, '').slice(0, 2).toUpperCase() || '?',
        equityStr: '—',
    }));

    // What `m` holds while no month of the selected account is loaded.
    const BLANK_MONTH = { type: 'current', dim: 30, cells: [], startedAt: null, realized: 0, projected: 0, endBal: 0, realizedPct: null, monthlyPct: 0, cumFromToday: 0, rate: 0, rates: { pess: 0, neutral: 0, opt: 0, n: 0 }, S0: 0, firstWeekday: 0 };

    return {
        // ---- exposed statics ----
        accts: ACCTS,
        monNames: MON,
        monShort: ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'],
        weekdays: ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],
        scens: [['pess', 'Pessimistic'], ['neutral', 'Neutral'], ['opt', 'Optimistic']],
        futureYears: Math.floor(FUTURE_MONTHS / 12),
        dataUrl,

        // ---- state ----
        acctIdx: Math.max(0, ACCTS.findIndex(a => a.id === initialAccountId)),
        accountId: initialAccountId,
        scenario: 'neutral',
        additionalInvestment: '',
        ym: { year: null, month: null },
        // server-anchored "today" — set from the first data response so
        // past/current/future never depends on the browser clock.
        curY: null, curM: null, curD: null,
        loading: false,
        acctOpen: false,
        monOpen: false,
        pYear: null,
        _reqToken: 0,
        _todayAnchored: false,
        // Safe stub so the always-rendered control row never reads a
        // null `m` during the first async fetch; replaced on response.
        m: BLANK_MONTH,
        fetched: null,
        totalsCells: [],
        error: null,
        // Account and month the figures on screen belong to.
        _shownKey: null,

        init() {
            const now = new Date();
            this.ym = { year: now.getUTCFullYear(), month: now.getUTCMonth() };
            this.pYear = this.ym.year;
            this.recompute(true);
        },

        // ---- derived helpers ----
        tone() { return TONE[this.scenario] || TONE.neutral; },
        acct() { return this.accts[this.acctIdx] || { mono: '?', ex: '—', tag: '', equityStr: '—', state: 'ok', note: '' }; },
        absYm() { return this.ym.year * 12 + this.ym.month; },
        absCur() { return this.curY === null ? this.absYm() : this.curY * 12 + this.curM; },
        absMin() { return this.absCur() - HISTORY_MONTHS; },
        absMax() { return this.absCur() + FUTURE_MONTHS; },
        minYear() { return Math.floor(this.absMin() / 12); },
        maxYear() { return Math.floor(this.absMax() / 12); },
        isCurrentMonth() { return this.absYm() === this.absCur(); },
        atMin() { return this.absYm() <= this.absMin(); },
        atMax() { return this.absYm() >= this.absMax(); },
        inRange(y, m) { const abs = y * 12 + m; return abs >= this.absMin() && abs <= this.absMax(); },
        isCurYm(y, m) { return this.curY !== null && y === this.curY && m === this.curM; },
        monthLabel() { return MON[this.ym.month] + ' ' + this.ym.year; },
        typeBadge() { return this.m.type === 'past' ? 'Realized' : this.m.type === 'future' ? 'Projected' : 'Hybrid'; },
        leadCells() { return Array.from({ length: this.m.firstWeekday }); },
        trailCells() { const t = this.m.firstWeekday + this.m.dim; return Array.from({ length: (7 - t % 7) % 7 }); },
        mix(pct, base) { return `color-mix(in srgb, ${this.tone().css} ${pct}%, ${base})`; },
        additionalAmount() {
            const amount = parseFloat(this.additionalInvestment);
            return Number.isFinite(amount) && amount > 0 ? amount : 0;
        },
        investment() {
            const assessment = (this.fetched && this.fetched.investment_basis) || {};
            const autoBasis = assessment.amount == null ? null : parseFloat(assessment.amount);
            const currentWallet = this.fetched && this.fetched.current_wallet != null
                ? parseFloat(this.fetched.current_wallet)
                : null;

            if (!Number.isFinite(autoBasis) || !Number.isFinite(currentWallet)) {
                return { available: false, autoBasis: null, additional: 0, basis: null, wallet: null, target: null, needed: null, isComplete: false, missingPnl: 0 };
            }

            const additional = this.additionalAmount();
            const basis = Math.max(0, autoBasis) + additional;
            const wallet = currentWallet + additional;
            const target = basis * 2;

            return {
                available: true,
                autoBasis,
                additional,
                basis,
                wallet,
                target,
                needed: Math.max(0, target - wallet),
                isComplete: assessment.is_complete !== false,
                missingPnl: assessment.missing_pnl_positions || 0,
            };
        },
        milestoneRows() {
            const capital = this.investment();
            const rates = this.rates();

            return this.scens.map(([key, label]) => {
                const rate = rates[key];
                const row = { key, label, rate, css: TONE[key].css, date: '—', detail: '', state: 'unavailable' };

                if (!capital.available) {
                    row.detail = 'No wallet history';
                    return row;
                }

                if (capital.basis <= 0 || capital.wallet >= capital.target) {
                    row.date = 'Milestone reached';
                    row.detail = 'Personal capital is already covered';
                    row.state = 'reached';
                    return row;
                }

                if (rates.n < 1 || rate == null || !Number.isFinite(rate)) {
                    row.date = 'Not enough data';
                    row.detail = 'No profitable trading days this month';
                    return row;
                }

                if (rate <= 0 || capital.wallet <= 0) {
                    row.date = 'Not reachable';
                    row.detail = 'At the current daily rate';
                    row.state = 'unreachable';
                    return row;
                }

                const days = Math.max(0, Math.ceil(Math.log(capital.target / capital.wallet) / Math.log1p(rate)));
                if (!Number.isFinite(days)) {
                    row.date = 'Not reachable';
                    row.detail = 'At the current daily rate';
                    row.state = 'unreachable';
                    return row;
                }

                const date = new Date(Date.UTC(this.curY, this.curM, this.curD));
                date.setUTCDate(date.getUTCDate() + days);
                row.date = date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
                row.detail = this.milestoneDuration(days);
                row.state = 'projected';

                return row;
            });
        },
        milestoneDuration(days) {
            if (days === 0) return 'Milestone reached';

            const years = Math.floor(days / 365);
            const months = Math.floor((days % 365) / 30);
            const remainingDays = days - years * 365 - months * 30;
            const parts = [];

            if (years) parts.push(`${years} ${years === 1 ? 'year' : 'years'}`);
            if (months && parts.length < 2) parts.push(`${months} ${months === 1 ? 'month' : 'months'}`);
            if (!parts.length || (remainingDays && parts.length < 2)) parts.push(`${remainingDays} ${remainingDays === 1 ? 'day' : 'days'}`);

            return 'in ' + parts.join(' and ');
        },

        // formatters (exposed)
        fSigned: fmtSigned,
        fSignedFull: fmtSignedFull,
        fFull: fmtFull,
        fMoney: fmtMoney,
        fPct: fmtPct,

        // ---- actions ----
        setAcct(i) { this.acctIdx = i; this.accountId = ACCTS[i].id; this.additionalInvestment = ''; this.acctOpen = false; this.recompute(true); },
        setScenario(k) { if (this.m && this.m.type === 'past') return; this.scenario = k; if (this.fetched) { this.m = this.buildMonth(); this.totalsCells = this.buildTotals(); } },
        pickYm(y, m) { this.ym = { year: y, month: m }; this.monOpen = false; this.recompute(true); },
        shift(n) {
            const abs = Math.min(this.absMax(), Math.max(this.absMin(), this.absYm() + n));
            this.ym = { year: Math.floor(abs / 12), month: abs % 12 };
            this.recompute(true);
        },
        goToday() { if (this.curY !== null) this.pickYm(this.curY, this.curM); },

        async recompute(shimmer) {
            if (!this.accountId) return;
            // Latest-wins: rapid month/account switches can land out
            // of order — a stale response must never render into a
            // newer month's view.
            const token = ++this._reqToken;
            const key = [this.accountId, this.ym.year, this.ym.month].join(':');
            if (shimmer) this.loading = true;
            this.error = null;
            // Figures of another account or month never stay up under
            // the new labels, not even for a scenario switch.
            if (key !== this._shownKey) this.clearFigures();
            try {
                const url = `${this.dataUrl}?account_id=${this.accountId}&year=${this.ym.year}&month=${this.ym.month + 1}`;
                // 8s cap: a hung response must never leave the
                // skeleton up and the Sync button dead forever.
                const res = await fetch(url, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(8000) });
                if (token !== this._reqToken) return;
                if (!res.ok) throw new Error('Projection request failed.');
                const data = await res.json();
                if (token !== this._reqToken) return;
                this.fetched = data;
                const [ty, tm, td] = this.fetched.today.split('-').map(Number);
                this.curY = ty; this.curM = tm - 1; this.curD = td;
                // First response: snap the view to the SERVER'S
                // current month if the browser clock opened the
                // calendar on a different one (midnight-UTC edge).
                if (!this._todayAnchored) {
                    this._todayAnchored = true;
                    if (this.ym.year !== this.curY || this.ym.month !== this.curM) {
                        this.ym = { year: this.curY, month: this.curM };
                        this.pYear = this.curY;
                        this.recompute(false);
                        return;
                    }
                }
                if (this.accts[this.acctIdx]) {
                    this.accts[this.acctIdx].equityStr = this.fetched.current_wallet != null
                        ? fmtAbsFull(parseFloat(this.fetched.current_wallet)) : '—';
                }
                this.m = this.buildMonth();
                this.totalsCells = this.buildTotals();
                this._shownKey = key;
            } catch (_) {
                if (token !== this._reqToken) return;
                this.clearFigures();
                this.error = 'Projections could not be loaded. Press Sync to try again.';
            } finally {
                if (token === this._reqToken) this.loading = false;
            }
        },
        clearFigures() {
            this.fetched = null;
            this.m = BLANK_MONTH;
            this.totalsCells = [];
            this._shownKey = null;
        },

        // ---- model (server-fed) ----
        monthType(y, m) {
            const abs = y * 12 + m, cur = this.absCur();
            return abs === cur ? 'current' : abs > cur ? 'future' : 'past';
        },
        idxOf(y, m, d) { return Math.round((Date.UTC(y, m, d) - Date.UTC(this.curY, this.curM, this.curD)) / 86400000); },
        rates() {
            const sc = (this.fetched && this.fetched.scenarios) || {};
            const num = (v) => v == null ? null : parseFloat(v);
            return { pess: num(sc.pessimistic_pct), neutral: num(sc.neutral_pct), opt: num(sc.optimistic_pct), n: sc.days_observed || 0 };
        },

        buildMonth() {
            const f = this.fetched;
            const y = this.ym.year, m = this.ym.month;
            const type = this.monthType(y, m);
            const dim = dimOf(y, m);
            const rates = this.rates();
            const rate = rates[this.scenario] || 0;
            const S0 = (f.current_wallet != null) ? parseFloat(f.current_wallet) : 0;
            const monthStart = (f.month_start_wallet != null) ? parseFloat(f.month_start_wallet) : null;
            // What the month has actually returned, straight from the
            // engine: its daily rates chained. Balance-to-balance maths
            // would fold any deposit into the month's "return".
            const realizedPct = (f.realized_roi_pct != null) ? parseFloat(f.realized_roi_pct) : null;
            const actuals = f.actuals || {};
            const key = (d) => `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
            const has = (d) => Object.prototype.hasOwnProperty.call(actuals, key(d));
            const amt = (d) => parseFloat(actuals[key(d)]);
            const realizedSum = () => Object.values(actuals).reduce((s, v) => s + parseFloat(v), 0);

            const cells = [];
            let startedAt, realized = null, projected = null, endBal, monthlyPct;

            if (type === 'past') {
                for (let d = 1; d <= dim; d++) cells.push({ day: d, kind: has(d) ? 'realized' : 'empty', amount: has(d) ? amt(d) : null });
                realized = realizedSum();
                startedAt = monthStart;
                endBal = (monthStart != null) ? monthStart + realized : null;
                monthlyPct = realizedPct || 0;
            } else if (type === 'current') {
                for (let d = 1; d <= dim; d++) {
                    if (d < this.curD) cells.push({ day: d, kind: has(d) ? 'realized' : 'empty', amount: has(d) ? amt(d) : null });
                    else if (d === this.curD) cells.push({ day: d, kind: 'today', amount: has(d) ? amt(d) : 0, todayHas: has(d) });
                    else { const k = d - this.curD; cells.push({ day: d, kind: 'projected', amount: S0 * Math.pow(1 + rate, k) - S0 * Math.pow(1 + rate, k - 1) }); }
                }
                startedAt = monthStart;
                realized = realizedSum();
                endBal = S0 * Math.pow(1 + rate, dim - this.curD);
                projected = endBal - S0;
                // Delivered so far, chained with the growth still to
                // come — never end balance over month-open balance,
                // which would count transferred money as return.
                monthlyPct = ((1 + (realizedPct || 0) / 100) * (S0 ? endBal / S0 : 1) - 1) * 100;
            } else {
                for (let d = 1; d <= dim; d++) {
                    const k = this.idxOf(y, m, d);
                    cells.push({ day: d, kind: 'projected', amount: S0 * Math.pow(1 + rate, k) - S0 * Math.pow(1 + rate, k - 1) });
                }
                startedAt = S0 * Math.pow(1 + rate, this.idxOf(y, m, 1) - 1);
                endBal = S0 * Math.pow(1 + rate, this.idxOf(y, m, dim));
                projected = endBal - startedAt;
                // Pure forward maths — no real money moves in a month
                // that has not happened yet.
                monthlyPct = startedAt ? (endBal / startedAt - 1) * 100 : 0;
            }

            return {
                type, dim, cells, startedAt, realized, projected, endBal, realizedPct,
                monthlyPct: isFinite(monthlyPct) ? monthlyPct : 0,
                cumFromToday: (endBal != null) ? endBal - S0 : 0,
                rate, rates, S0,
                firstWeekday: (new Date(Date.UTC(y, m, 1)).getUTCDay() + 6) % 7,   // Mon=0
            };
        },

        // ---- totals strip ----
        buildTotals() {
            const m = this.m, t = m.type, tone = this.tone();
            const dash = (v) => (v == null || !isFinite(v));
            const labels = t === 'past'
                ? ['Started month at', 'Realized this month', 'Projected', 'Ended at', 'Monthly return']
                : t === 'future'
                    ? ['Starts month at', 'Realized', 'Projected this month', 'Expected end balance', 'Monthly return']
                    : ['Started month at', 'Made so far', 'Projected · rest of month', 'Expected end balance', 'Monthly return'];
            const realizedCell = t === 'future'
                ? { value: '—', cls: 'text-fg-faint', sub: '' }
                : { value: fmtSignedFull(m.realized || 0), cls: (m.realized || 0) >= 0 ? 'text-pnlup' : 'text-pnldown', sub: 'REALIZED' };
            const projectedCell = t === 'past'
                ? { value: '—', cls: 'text-fg-faint', sub: '' }
                : { value: fmtSignedFull(m.projected || 0), css: tone.css, sub: tone.label.toUpperCase() + ' · PROJ' };
            const monthlyCss = t === 'past' ? (m.monthlyPct >= 0 ? 'var(--pnl-up-fg)' : 'var(--pnl-down-fg)') : tone.css;
            const realPct = m.realizedPct || 0;
            const projPct = m.S0 ? (m.endBal / m.S0 - 1) * 100 : 0;
            const monthlySub = t === 'past' ? 'REALIZED'
                : t === 'current' ? `${fmtPct(realPct, 1)} REAL · ${fmtPct(projPct, 1)} PROJ`
                : tone.label.toUpperCase() + ' · PROJ';
            return [
                { label: labels[0], value: dash(m.startedAt) ? '—' : fmtFull(m.startedAt), css: 'var(--fg-1)', cls: '', sub: 'OPENING BALANCE' },
                { label: labels[1], value: realizedCell.value, cls: realizedCell.cls || '', css: null, sub: realizedCell.sub },
                { label: labels[2], value: projectedCell.value, cls: projectedCell.cls || '', css: projectedCell.css || null, sub: projectedCell.sub },
                { label: labels[3], value: dash(m.endBal) ? '—' : fmtFull(m.endBal), css: 'var(--fg-1)', cls: '', sub: t === 'past' ? 'REALIZED' : 'EXPECTED' },
                { label: labels[4], value: fmtPct(m.monthlyPct), css: monthlyCss, cls: '', sub: monthlySub },
            ];
        },

        // ---- day-cell display helpers ----
        cellAmountSize(c) {
            const s = fmtSigned(c.amount);
            return s.length > 11 ? 14 : s.length > 8 ? 16 : (c.kind === 'projected' ? 18 : 19);
        },
    };
};
