import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../resources/views/components/form/select.blade.php', import.meta.url), 'utf8');
const source = view.slice(view.indexOf('move(step) {'), view.indexOf('     }"'));

// The dropdown with three options, the second one chosen.
const dropdown = (focused) => {
    const moves = [];
    const options = [0, 1, 2].map((index) => ({
        getAttribute: () => String(index === 1),
        focus: () => moves.push(index),
    }));
    globalThis.document = { activeElement: focused === null ? null : options[focused] };
    const component = new Function(`return { ${source} };`)();
    component.$refs = { list: { querySelectorAll: () => options } };
    component.$nextTick = (run) => run();

    return { component, moves };
};

test('an arrow opens the dropdown on the chosen option', () => {
    const { component, moves } = dropdown(null);
    component.move(1);

    assert.equal(component.open, true);
    assert.deepEqual(moves, [1]);
});

test('arrows walk the options and wrap around at both ends', () => {
    const down = dropdown(2);
    down.component.move(1);
    const up = dropdown(0);
    up.component.move(-1);

    assert.deepEqual([down.moves, up.moves], [[0], [2]]);
});
