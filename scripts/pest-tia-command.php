<?php

declare(strict_types=1);

/**
 * The command for an incremental test run, with the extra environment it needs.
 * Null when no coverage driver is available.
 *
 * @param  list<string>  $arguments
 * @return array{list<string>, array<string, string>}|null
 */
function pestTiaCommand(bool $ci, bool $herdCoverage, bool $coverageDriver, array $arguments, bool $windows = false): ?array
{
    if ($ci) {
        return [[PHP_BINARY, './vendor/bin/pest', '--no-tia', ...$arguments], []];
    }

    $pest = ['./vendor/bin/pest', '--tia', '--locally', ...$arguments];

    if ($herdCoverage) {
        $herd = $windows ? ['cmd', '/c', 'herd'] : ['herd'];

        return [[...$herd, 'coverage', '-d', 'memory_limit=512M', ...$pest], []];
    }

    if ($coverageDriver) {
        return [[PHP_BINARY, '-d', 'memory_limit=512M', ...$pest], ['XDEBUG_MODE' => 'coverage']];
    }

    return null;
}
