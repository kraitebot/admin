import assert from 'node:assert/strict';
import { test } from 'node:test';

import config from '../../tailwind.config.js';

test('style classes are collected from every source file and never from the view cache', () => {
    assert.ok(config.content.includes('./resources/views/**/*.blade.php'));
    assert.ok(config.content.includes('./resources/js/**/*.js'));
    assert.ok(config.content.includes('./app/**/*.php'));
    assert.ok(config.content.every((path) => !path.startsWith('./storage/')));
});
