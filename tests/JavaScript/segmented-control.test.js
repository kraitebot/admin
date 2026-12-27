import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../resources/views/partials/segmented.blade.php', import.meta.url), 'utf8');
const data = view.slice(view.indexOf('x-data="') + 'x-data="'.length, view.indexOf('"\n     class="relative'));

test('the sliding pill releases its observer with the element and registers no window listener', () => {
    let observed = 0;
    let listeners = 0;
    class ResizeObserver {
        observe() { observed++; }
        disconnect() { observed--; }
    }
    const window = { addEventListener: () => listeners++ };
    const component = new Function('ResizeObserver', 'window', 'document', `return (${data});`)(ResizeObserver, window, {});
    Object.assign(component, { $root: { querySelector: () => null }, $nextTick: (run) => run(), $watch: () => {} });

    component.init();
    assert.equal(observed, 1);
    component.destroy();
    assert.equal(observed, 0);
    assert.equal(listeners, 0);
});
