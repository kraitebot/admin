// Server-health helpers shared by the fleet overview and the infrastructure page.
export const fleetHealth = {
    barColor(pct) {
        return pct >= 90 ? 'var(--danger)' : (pct >= 75 ? 'var(--warn)' : 'var(--pnl-up-fg)');
    },
    ageHuman(s) {
        if (s === null || s === undefined) return '—';
        if (s < 60) return s + 's';
        if (s < 3600) return Math.floor(s / 60) + 'm';
        return Math.floor(s / 3600) + 'h';
    },
    uptimeHuman(s) {
        if (s === null || s === undefined) return '—';
        if (s < 3600) return Math.floor(s / 60) + 'm';
        if (s < 86400) return Math.floor(s / 3600) + 'h';
        return Math.floor(s / 86400) + 'd';
    },
    unitList(units) {
        return Object.entries(units || {}).map(([name, state]) => ({ name, state }));
    },
    unitOk(state) {
        return state === 'RUNNING';
    },
    serverIssues(node) {
        const issues = [];

        if (node.status === 'missing') {
            issues.push({
                key: 'heartbeat-missing',
                message: 'Fleet heartbeat is missing',
                color: 'var(--danger)',
            });
        } else if (node.status === 'stale') {
            issues.push({
                key: 'heartbeat-stale',
                message: 'Fleet heartbeat is stale',
                color: 'var(--warn)',
            });
        }

        this.unitList(node.units)
            .filter((unit) => ! this.unitOk(unit.state))
            .forEach((unit) => issues.push({
                key: `service-${unit.name}`,
                message: `Service ${unit.name} is ${unit.state}`,
                color: 'var(--danger)',
            }));

        return issues;
    },
};
