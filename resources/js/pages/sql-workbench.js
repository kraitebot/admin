window.sqlWorkbench = (urls, initialTables) => ({
    tables: initialTables,
    tableSearch: '',
    query: '',
    executedQuery: '',      // the statement the rows on screen came from
    running: false,         // a fresh Run is in flight
    shownPage: 1,
    shownPerPage: 10,
    results: [],
    columns: [],
    filters: {},
    page: 1,
    perPage: 10,
    lastPage: 1,
    total: 0,
    duration: null,
    loading: false,
    hasRun: false,
    error: '',
    requestId: 0,

    init() {
        this.$nextTick(() => this.$refs.tableSearch.focus());
    },

    get filteredTables() {
        const needle = this.tableSearch.trim().toLowerCase();

        if (needle === '') {
            return this.tables;
        }

        return this.tables.filter((table) => table.toLowerCase().includes(needle));
    },

    runOnlyTable() {
        if (this.filteredTables.length === 1) {
            this.selectTable(this.filteredTables[0]);
        }
    },

    selectTable(table) {
        const escapedTable = table.replaceAll('`', '``');
        this.query = `SELECT * FROM \`${escapedTable}\` LIMIT 10`;
        this.execute(true);
    },

    async execute(resetFilters = true) {
        // A late filter or paging call must not replace a Run still loading.
        if (! resetFilters && this.running) return;

        const query = resetFilters ? this.query : this.executedQuery;

        if (query.trim() === '') {
            this.error = 'Write a SELECT statement first.';
            this.$refs.editor.focus();

            return;
        }

        if (resetFilters) {
            this.filters = {};
            this.page = 1;
            this.columns = [];
        }

        const activeRequest = ++this.requestId;
        this.running = resetFilters;
        this.loading = true;
        this.error = '';

        const response = await hubUiFetch(urls.execute, {
            body: {
                query,
                page: this.page,
                per_page: this.perPage,
                filters: this.filters,
            },
        });

        if (activeRequest !== this.requestId) {
            return;
        }

        this.loading = false;
        this.running = false;
        this.hasRun = true;

        if (! response.ok) {
            // The pager keeps describing the rows that are still shown.
            this.page = this.shownPage;
            this.perPage = this.shownPerPage;
            this.error = response.data?.error
                || response.data?.message
                || 'The query could not be executed.';

            return;
        }

        const previousColumns = this.columns;
        this.results = response.data.results;
        this.columns = response.data.columns.length > 0
            ? response.data.columns
            : (resetFilters ? [] : previousColumns);
        this.page = response.data.page;
        this.perPage = response.data.per_page;
        this.shownPage = this.page;
        this.shownPerPage = this.perPage;
        this.executedQuery = query;
        this.lastPage = response.data.last_page;
        this.total = response.data.total;
        this.duration = response.data.duration;

        const nextFilters = {};
        for (const column of this.columns) {
            nextFilters[column] = this.filters[column] ?? '';
        }
        this.filters = nextFilters;
    },

    applyFilters() {
        this.page = 1;
        this.execute(false);
    },

    clearFilters() {
        this.filters = Object.fromEntries(this.columns.map((column) => [column, '']));
        this.page = 1;
        this.execute(false);
    },

    goTo(page) {
        if (this.loading || page < 1 || page > this.lastPage || page === this.page) {
            return;
        }

        this.page = page;
        this.execute(false);
    },

    changePageSize() {
        this.page = 1;
        this.execute(false);
    },

    displayValue(value) {
        if (value === null) {
            return 'NULL';
        }

        if (typeof value === 'object') {
            return JSON.stringify(value);
        }

        return String(value);
    },
});
