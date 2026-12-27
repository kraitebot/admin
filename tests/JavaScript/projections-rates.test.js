import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../resources/views/projections.blade.php', import.meta.url), 'utf8');

test('a daily rate that does not exist yet is a dash, never a zero percent', () => {
    const expression = view.match(/x-text="([^"]*fPct\(m\.rates\[s\[0\]\][^"]*)"/)[1];
    const render = new Function('error', 'm', 's', 'fPct', `return ${expression};`);
    const format = (value) => `+${value.toFixed(2)}%`;

    assert.equal(render(null, { rates: { neutral: null } }, ['neutral'], format), '—');
    assert.equal(render(null, { rates: { neutral: 0.001 } }, ['neutral'], format), '+0.10%/d');
});
