<?php

declare(strict_types=1);

namespace App\Support;

/** Up to two initials for an avatar, or "?" when there is no name. */
final class Initials
{
    public static function of(?string $name): string
    {
        return collect(explode(' ', trim((string) $name)))
            ->filter()
            ->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))
            ->take(2)
            ->implode('') ?: '?';
    }
}
