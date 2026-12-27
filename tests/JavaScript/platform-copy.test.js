import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

// The two server list screens keep their scripts inline, so their copy buttons
// are checked in the source: nothing may claim a copy before the clipboard did.
test('copy buttons report a copy only after the clipboard accepted it', () => {
    // The infrastructure page's copy buttons are run for real in system-pages.test.mjs.
    for (const path of ['resources/views/accounts/edit.blade.php']) {
        const calls = source(path).split('navigator.clipboard?.writeText(').slice(1);

        assert.ok(calls.length >= 2, path);
        for (const call of calls) {
            assert.match(call.slice(0, 200), /\)\.then\(\(\) => \{/, path);
        }
    }
});
