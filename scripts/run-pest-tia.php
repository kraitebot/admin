<?php

declare(strict_types=1);

require_once __DIR__.'/pest-tia-command.php';

chdir(dirname(__DIR__));

$ci = in_array(getenv('CI'), ['1', 'true'], true);

/**
 * Skill folders may be links to shared folders. Pest reads the changed files
 * from git, so their tracked paths are hidden in a private copy of the index;
 * the real index is never touched.
 */
function preparePestTiaIndex(): void
{
    $indexFile = null;

    foreach (['.agents/skills/laravel-best-practices', '.claude/skills/laravel-best-practices'] as $skillRoot) {
        if (! is_link($skillRoot)) {
            continue;
        }

        $tracked = trim((string) shell_exec('git ls-files -- '.escapeshellarg($skillRoot.'/')));
        if ($tracked === '') {
            continue;
        }

        if ($indexFile === null) {
            $realIndex = trim((string) shell_exec('git rev-parse --git-path index'));
            $indexFile = tempnam(sys_get_temp_dir(), 'kraite-tia-index');

            if ($indexFile === false || ! copy($realIndex, $indexFile)) {
                throw new RuntimeException('Could not prepare a private git index.');
            }

            putenv('GIT_INDEX_FILE='.$indexFile);
            register_shutdown_function(static function () use ($indexFile): void {
                if (is_file($indexFile)) {
                    unlink($indexFile);
                }
            });
        }

        $update = proc_open(['git', 'update-index', '--skip-worktree', '--stdin'], [0 => ['pipe', 'r']], $pipes);
        fwrite($pipes[0], $tracked.PHP_EOL);
        fclose($pipes[0]);

        if (proc_close($update) !== 0) {
            throw new RuntimeException('Could not hide the linked skill files from git.');
        }
    }
}

$herdCoverage = false;

if (! $ci) {
    preparePestTiaIndex();
    $herdList = (string) shell_exec('herd list --raw 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    $herdCoverage = preg_match('/^coverage /m', $herdList) === 1;

    // Herd on macOS keeps one php.ini per version outside the default scan folder.
    $herdIni = getenv('HOME').'/Library/Application Support/Herd/config/php/'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.'/php.ini';
    if ($herdCoverage && is_file($herdIni)) {
        putenv('PHP_INI_SCAN_DIR='.dirname($herdIni));
    }
}

$command = pestTiaCommand(
    ci: $ci,
    herdCoverage: $herdCoverage,
    coverageDriver: extension_loaded('pcov') || extension_loaded('xdebug'),
    arguments: array_values(array_slice($argv, 1)),
    windows: PHP_OS_FAMILY === 'Windows',
);

if ($command === null) {
    fwrite(STDERR, "Pest TIA requires PCOV or Xdebug coverage. Install a coverage driver or run through Laravel Herd.\n");
    exit(1);
}

[$arguments, $environment] = $command;

foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
}

$process = proc_open($arguments, [STDIN, STDOUT, STDERR], $pipes);

exit(is_resource($process) ? proc_close($process) : 1);
