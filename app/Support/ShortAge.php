<?php

declare(strict_types=1);

namespace App\Support;

/** Compact age label used by the sysadmin console: 42s, 7m, 3h, 2d. */
final class ShortAge
{
    public static function format(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $seconds.'s',
            $seconds < 3600 => intdiv($seconds, 60).'m',
            $seconds < 86400 => intdiv($seconds, 3600).'h',
            default => intdiv($seconds, 86400).'d',
        };
    }
}
