import assert from 'node:assert/strict';
import { test } from 'node:test';

import { installPageFade } from '../../resources/js/page-fade.js';
import { CONTENT_THEME_KEY, createThemeStore } from '../../resources/js/theme.js';

const memoryStorage = (initial = {}) => {
    const values = { ...initial };

    return {
        values,
        getItem: (key) => values[key] ?? null,
        setItem: (key, value) => {
            values[key] = value;
        },
    };
};

test('the content theme starts dark and remembers each switch', () => {
    const storage = memoryStorage();
    const store = createThemeStore(storage);

    assert.equal(store.contentDark, true);
    store.toggle();
    assert.equal(store.contentDark, false);
    assert.equal(storage.values[CONTENT_THEME_KEY], 'light');
    store.toggle();
    assert.equal(storage.values[CONTENT_THEME_KEY], 'dark');
    assert.equal(createThemeStore(memoryStorage({ [CONTENT_THEME_KEY]: 'light' })).contentDark, false);
});

const fadeHarness = () => {
    const listeners = {};
    const timers = new Map();
    const content = { style: { opacity: '', transition: '' } };
    const visited = [];
    let next = 0;
    let stranded = 0;

    const emit = (name, detail = {}) => {
        const event = { detail, prevented: false, preventDefault() { this.prevented = true; } };
        listeners[name](event);

        return event;
    };
    const click = (href, history = false) => emit('livewire:navigate', { url: { href }, history });

    installPageFade({
        doc: {
            addEventListener: (name, listener) => {
                listeners[name] = listener;
            },
            querySelector: () => content,
        },
        navigate: (href) => {
            const event = click(href);
            if (!event.prevented) {
                visited.push(href);
            }
        },
        onStranded: () => {
            stranded += 1;
        },
        later: (callback, ms) => {
            timers.set(++next, { callback, ms });

            return next;
        },
        cancel: (handle) => timers.delete(handle),
        nextFrame: (callback) => callback(),
    });

    const runTimers = (ms) => {
        for (const [id, timer] of [...timers]) {
            if (timer.ms === ms) {
                timers.delete(id);
                timer.callback();
            }
        }
    };

    return { content, visited, emit, click, runTimers, stranded: () => stranded };
};

test('a page change fades out, swaps and fades back in', () => {
    const page = fadeHarness();

    assert.equal(page.click('/billing').prevented, true);
    assert.equal(page.content.style.opacity, '0');
    page.runTimers(160);
    assert.deepEqual(page.visited, ['/billing']);

    page.emit('livewire:navigating', { onSwap: (callback) => callback() });
    page.emit('livewire:navigated');
    assert.equal(page.content.style.opacity, '');

    page.runTimers(5000);
    assert.equal(page.stranded(), 0);
});

test('a page request that never answers gives the content back', () => {
    const page = fadeHarness();

    page.click('/billing');
    page.runTimers(160);
    page.runTimers(5000);

    assert.equal(page.content.style.opacity, '');
    assert.equal(page.stranded(), 1);
    assert.equal(page.click('/profile').prevented, true, 'the next click fades again');
});

test('a second choice during the fade replaces the first', () => {
    const page = fadeHarness();

    page.click('/billing');
    page.click('/profile');
    page.runTimers(160);

    assert.deepEqual(page.visited, ['/profile']);
});

test('back and forward swap at once and drop a pending click', () => {
    const page = fadeHarness();

    page.click('/billing');
    assert.equal(page.click('/dashboard', true).prevented, false);
    page.runTimers(160);

    assert.deepEqual(page.visited, []);
});
