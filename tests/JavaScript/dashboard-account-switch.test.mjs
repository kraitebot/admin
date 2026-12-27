import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

// While the newly chosen account is still loading, nothing may read as zero or empty.
const view = readFileSync(new URL('../../resources/views/dashboard.blade.php', import.meta.url), 'utf8');
const attribute = (name, pattern) => {
    const line = view.split('\n').find((candidate) => pattern.test(candidate));

    return line.match(new RegExp(`${name}="([^"]+)"`))[1];
};
const evaluate = (expression, d) => new Function('d', 'activityRows', `return (${expression});`)(d, () => d.activity);

const pending = { pending: true, kpis: {}, activity: [] };
const idle = { kpis: { open_count: 0 }, activity: [] };

test('the open positions tile shows no count while an account loads', () => {
    const count = attribute('x-text', /leading-none" x-text="[^"]*open_count/);
    const idleBadge = attribute('x-show', /Engine idle/);

    assert.equal(evaluate(count, pending), '—');
    assert.equal(evaluate(count, idle), 0);
    assert.equal(evaluate(idleBadge, pending), false);
    assert.equal(evaluate(idleBadge, idle), true);
});

test('the activity card does not claim there is no activity while an account loads', () => {
    const empty = attribute('x-show', /activityRows\(\)\.length === 0/);

    assert.equal(evaluate(empty, pending), false);
    assert.equal(evaluate(empty, idle), true);
});
