// Billing page state machine — prepaid USDT wallet, monthly debits.
// Views: no-plan · trial-ready · trial · complimentary · read-only · active.
window.billingPage = (cfg) => {
    const RATES = cfg.rates || {};
    const NAMES = cfg.names || {};
    const PLAN_IDS = cfg.planIds || {};
    const MAX_ACCOUNTS = cfg.maxAccounts || {};
    const TRIAL_DAYS = cfg.trialDays || {};
    const ACCOUNT_IDS = cfg.accountIds || [];
    const POLL_MS = 15000;

    const fmt = (n, dp = 4) => Number(n).toLocaleString('en-US', { minimumFractionDigits: dp, maximumFractionDigits: dp });
    const defaultAmount = (cfg.plan && RATES[cfg.plan]) ? RATES[cfg.plan] : 20;

    return {
        view: cfg.view,
        plan: cfg.plan,
        wallet: Number(cfg.wallet) || 0,
        switchTo: null,
        keepAcct: cfg.activeAccountId || null,
        credited: null,
        trialSecs: Number(cfg.trialSecs) || 0,
        amount: String(defaultAmount),
        busy: false,
        renewalLabel: cfg.renewalLabel,
        daysLeft: cfg.daysLeft,
        freeSwitch: !!cfg.freeSwitch,
        refund: Number(cfg.prorationRefund) || 0,
        readOnlyReason: cfg.readOnlyReason || null,
        minimumTopUp: Number(cfg.minimumTopUp) || 0,
        ledger: cfg.ledger || [],
        syncedAt: Date.now(),
        now: Date.now(),
        stale: false,
        _timers: [],
        _polling: false,
        _destroyed: false,
        _onVisible: null,

        init() {
            // trial countdown tick (display only)
            this._timers.push(setInterval(() => {
                if (this.view === 'trial' && this.trialSecs > 0) this.trialSecs--;
                this.now = Date.now();
            }, 1000));
            this._timers.push(setInterval(() => this.refresh(), POLL_MS));
            // coming back from the gateway tab
            this._onVisible = () => this.refresh();
            document.addEventListener('visibilitychange', this._onVisible);
        },
        // wire:navigate swaps the body but timers outlive the DOM
        destroy() {
            this._destroyed = true;
            if (this._onVisible) document.removeEventListener('visibilitychange', this._onVisible);
            this._timers.forEach(t => { clearTimeout(t); clearInterval(t); });
            this._timers = [];
        },

        // ---- live wallet ----
        async refresh() {
            if (this._polling || this._destroyed || document.hidden || !cfg.walletStatusUrl) return;
            this._polling = true;
            try {
                const response = await window.hubUiFetch(cfg.walletStatusUrl, { signal: AbortSignal.timeout(8000) });
                if (this._destroyed) return;
                const state = response?.ok ? response.data?.billing : null;
                if (!state) { this.stale = true; return; }
                this.apply(state);
            } catch (error) {
                this.stale = true;
            } finally {
                this._polling = false;
            }
        },
        apply(state) {
            const seen = new Set(this.ledger.map(m => m.id));
            const credited = (state.ledger || [])
                .filter(m => !seen.has(m.id) && m.type === 'credit_topup')
                .reduce((sum, m) => sum + m.amount, 0);

            this.view = state.view;
            this.plan = state.plan;
            this.wallet = Number(state.wallet) || 0;
            this.trialSecs = Number(state.trialSecs) || 0;
            this.renewalLabel = state.renewalLabel;
            this.daysLeft = state.daysLeft;
            this.freeSwitch = !!state.freeSwitch;
            this.refund = Number(state.prorationRefund) || 0;
            this.readOnlyReason = state.readOnlyReason || null;
            this.minimumTopUp = Number(state.minimumTopUp) || 0;
            this.ledger = state.ledger || [];
            if (credited > 0) this.credited = credited;
            this.syncedAt = this.now = Date.now();
            this.stale = false;
        },
        syncedLabel() {
            const secs = Math.max(0, Math.floor((this.now - this.syncedAt) / 1000));
            if (secs < 5) return 'just now';
            return secs < 60 ? `${secs}s ago` : `${Math.floor(secs / 60)}m ago`;
        },

        // ---- formatters ----
        usdt: fmt,
        usdt2: (n) => fmt(n, 2),
        usdtSigned: (n, dp = 4) => (n >= 0 ? '+' : '−') + fmt(Math.abs(n), dp),
        countdown(secs) {
            if (secs <= 0) return 'now';
            const d = Math.floor(secs / 86400), h = Math.floor((secs % 86400) / 3600), m = Math.floor((secs % 3600) / 60), s = Math.floor(secs % 60);
            if (d > 0) return `${d}d ${h}h ${m}m`;
            if (h > 0) return `${h}h ${String(m).padStart(2, '0')}m ${String(s).padStart(2, '0')}s`;
            return `${m}m ${String(s).padStart(2, '0')}s`;
        },

        // ---- derived ----
        planName() { return this.plan ? NAMES[this.plan] : null; },
        rate() { return this.plan ? RATES[this.plan] : 0; },
        rateOf(id) { return RATES[id]; },
        nameOf(id) { return NAMES[id]; },
        trialDays() { return this.plan ? Number(TRIAL_DAYS[this.plan]) || 0 : 0; },
        planDatabaseId() { return this.switchTo ? PLAN_IDS[this.switchTo] : ''; },
        covered() { return this.wallet >= this.rate(); },
        shortfall() { return Math.max(0, this.rate() - this.wallet); },
        surplus() { return Math.max(0, this.wallet - this.rate()); },
        walletWhole() { return fmt(this.wallet, 4).split('.')[0]; },
        walletFrac() { return fmt(this.wallet, 4).split('.')[1]; },
        isPaused() { return this.readOnlyReason === 'paused'; },
        readOnlyTitle() {
            if (this.isPaused()) return 'Read-only mode — subscription paused';
            if (this.readOnlyReason === 'pending') return 'Read-only mode — renewal pending';
            return `Read-only mode — renewal failed, ${fmt(this.shortfall(), 2)} USDT short`;
        },
        readOnlyText() {
            const tail = 'The bot has stopped opening new positions — existing positions still close at their take-profit or stop-loss.';
            if (this.isPaused()) return `${tail} A paused subscription is not renewed or debited.`;
            if (this.readOnlyReason === 'pending') return `The wallet covers the ${this.planName()} renewal, which has not run yet. ${tail}`;
            return `The wallet couldn't cover the ${this.planName()} renewal. ${tail} Top up to clear the shortfall and the renewal retries immediately.`;
        },

        // proration preview for the pending switch
        prorationRefund() {
            return this.switchTo && this.plan ? this.refund : 0;
        },
        prorationDebit() { return this.switchTo ? RATES[this.switchTo] : 0; },
        walletAfter() { return +(this.wallet + this.prorationRefund() - this.prorationDebit()).toFixed(4); },
        switchShort() { return this.view !== 'no-plan' && !this.freeSwitch && this.walletAfter() < 0; },
        requiresAccountSelection() { return !!(this.switchTo && Number(MAX_ACCOUNTS[this.switchTo]) === 1 && ACCOUNT_IDS.length > 1); },
        downgradeAccts() { return this.requiresAccountSelection(); },

        // top-up
        effMin() { return this.minimumTopUp; },
        // A comma is a decimal mark ("12,50") unless the digits are
        // grouped ("1,250.00"). Text that could mean either is refused.
        parseAmount(raw) {
            const text = String(raw).trim();
            let plain = null;
            if (/^(\d+(\.\d*)?|\.\d+)$/.test(text)) plain = text;
            else if (/^\d{1,3}(,\d{3})+\.\d*$/.test(text) || /^\d{1,3}(,\d{3}){2,}$/.test(text)) plain = text.replace(/,/g, '');
            else if (/^\d{1,3}(\.\d{3})+,\d*$/.test(text)) plain = text.replace(/\./g, '').replace(',', '.');
            else if (/^\d*,\d{1,2}$/.test(text) || /^\d+,$/.test(text) || /^\d*,\d{4,}$/.test(text)) plain = text.replace(',', '.');
            return plain === null ? 0 : (parseFloat(plain) || 0);
        },
        amtNum() { return this.parseAmount(this.amount); },
        unclearAmount() { return this.amtNum() === 0 && /[1-9]/.test(this.amount); },
        belowMin() { return this.amtNum() < this.effMin() - 1e-9; },
        presets() {
            const r = this.rate();
            return [...new Set([this.effMin(), r > 0 ? r : 0, r > 0 ? r * 2 : 50, 100].filter(v => v >= this.effMin() - 1e-9))]
                .sort((a, b) => a - b).slice(0, 4);
        },

        // ledger with running balance (top row = balance now)
        ledgerRows() {
            // Real transactions carry their own balance_after snapshot;
            // prefer it, fall back to a client running balance if absent.
            let bal = this.wallet;
            return this.ledger.map(m => {
                const balance = (m.balance !== null && m.balance !== undefined) ? m.balance : bal;
                bal = bal - m.amount;
                return { ...m, balance };
            });
        },
        emptyLedger() { return this.ledger.length === 0; },

        // ---- actions ----
        startSwitch(id) {
            if (id === this.plan) return;
            this.switchTo = id;
            if (Number(MAX_ACCOUNTS[id]) === 1) {
                this.keepAcct = cfg.activeAccountId || ACCOUNT_IDS[0] || null;
            }
        },
        cancelSwitch() { this.switchTo = null; },
        confirmSwitch() {
            if (!this.switchTo || (this.requiresAccountSelection() && !this.keepAcct)) return;
            this.submitForm('subscriptionForm');
        },
        choosePlan(id) { this.startSwitch(id); },
        startTrial() { this.submitForm('startTrialForm'); },
        topUpGo() {
            const form = this.$refs.topUpForm;
            if (!form || this.busy || this.belowMin() || this.amtNum() <= 0) return;
            this.busy = true;
            form.requestSubmit();
            this._timers.push(setTimeout(() => { this.busy = false; }, 1000));
        },
        submitForm(ref) {
            if (this.busy) return;
            this.busy = true;
            this.$nextTick(() => this.$refs[ref]?.requestSubmit());
        },
        focusTopUp() {
            this.switchTo = null;
            this.$nextTick(() => this.$refs.topup?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        },
        focusPlans() {
            this.$nextTick(() => this.$refs.plans?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        },
    };
};
