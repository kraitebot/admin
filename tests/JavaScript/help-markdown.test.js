import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const start = app.indexOf('    renderMd(src) {');
const method = app.slice(start, app.indexOf("return out.join('');", start));
const { renderMd } = new Function(`return { ${method} return out.join(''); } };`)();

test('names with underscores inside code keep their underscores', () => {
    const html = renderMd('Set `api_system_id` and _then_ save.');

    assert.match(html, />api_system_id<\/code>/);
    assert.match(html, /<em[^>]*>then<\/em>/);
});

test('emphasis around a code span still applies', () => {
    assert.match(renderMd('**`a_b_c`** wins'), /<strong[^>]*><code[^>]*>a_b_c<\/code><\/strong>/);
});
