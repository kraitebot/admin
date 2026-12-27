import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const script = fileURLToPath(new URL('../../scripts/prepare-e2e.sh', import.meta.url)).replaceAll('\\', '/');

// Runs the preparation script with stand-ins for php and npm that only record
// what they were asked to do. Nothing real is migrated or built.
const run = (database) => {
    const folder = mkdtempSync(join(tmpdir(), 'kraite-e2e-'));
    const bin = join(folder, 'bin');
    const ingestion = join(folder, 'ingestion');
    const calls = join(folder, 'calls.log');
    mkdirSync(bin);
    mkdirSync(ingestion);
    writeFileSync(join(bin, 'php'), [
        '#!/usr/bin/env bash',
        'printf \'%s\\n\' "$*" >> "$CALLS"',
        'case "$*" in',
        '  *database.default*) echo "$FAKE_DATABASE" ;;',
        '  *fixtures*) echo "fixture ready" ;;',
        'esac',
        '',
    ].join('\n'));
    writeFileSync(join(bin, 'npm'), '#!/usr/bin/env bash\nexit 0\n');
    chmodSync(join(bin, 'php'), 0o755);
    chmodSync(join(bin, 'npm'), 0o755);

    const pathKey = Object.keys(process.env).find((key) => key.toUpperCase() === 'PATH');
    const result = spawnSync('bash', [script], {
        encoding: 'utf8',
        env: {
            ...process.env,
            [pathKey]: bin + delimiter + process.env[pathKey],
            CALLS: calls.replaceAll('\\', '/'),
            FAKE_DATABASE: database,
            KRAITE_INGESTION_DIR: ingestion.replaceAll('\\', '/'),
        },
    });
    const log = existsSync(calls) ? readFileSync(calls, 'utf8') : '';
    rmSync(folder, { recursive: true, force: true });

    return { status: result.status, stderr: result.stderr, log };
};

test('stops before dropping anything when the database is not a test database', () => {
    const result = run('kraite');

    assert.equal(result.status, 1, result.stderr);
    assert.match(result.stderr, /not named as a test database/);
    assert.doesNotMatch(result.log, /migrate:fresh/);
});

test('rebuilds a test database and loads both fixtures', () => {
    const result = run('kraite_tests');

    assert.equal(result.status, 0, result.stderr);
    assert.match(result.log, /migrate:fresh --seed --env=testing --force/);
    assert.match(result.log, /registration-user[\s\S]*rail-user/);
});

test('looks for ingestion beside this project when no folder is given', () => {
    assert.match(readFileSync(script, 'utf8'), /\$ROOT_DIR\/\.\.\/ingestion\.kraite\.test/);
});
