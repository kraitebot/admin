<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Services\Positions\PositionFigures;
use Carbon\CarbonImmutable;

/**
 * Shared null-safe number checks and display formatting for the dashboard payload.
 */
class Format
{
    /** @phpstan-assert-if-true numeric-string $value */
    public static function isNumericPrice(?string $value): bool
    {
        return $value !== null && is_numeric($value);
    }

    /** @phpstan-assert-if-true numeric-string $value */
    public static function isPositivePrice(?string $value): bool
    {
        return self::isNumericPrice($value) && bccomp($value, '0', 16) > 0;
    }

    /**
     * @param  numeric-string  $entry
     * @param  numeric-string  $exit
     * @param  numeric-string  $quantity
     */
    public static function priceMoveResult(string $direction, string $entry, string $exit, string $quantity): string
    {
        return number_format((float) PositionFigures::grossResult($direction, $entry, $exit, $quantity, 18), 2, '.', '');
    }

    /** @return numeric-string|null */
    public static function numericString(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = (string) $value;

        return self::isNumericPrice($normalized) ? $normalized : null;
    }

    public static function isPositiveNumber(int|float|string|null $value): bool
    {
        return $value !== null && is_numeric($value) && (float) $value > 0;
    }

    public static function nullableString(int|float|string|null $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** USDT amounts keep cents; token price precision applies to prices only. */
    public static function formatMoney(?string $amount): ?string
    {
        return $amount === null ? null : number_format((float) $amount, 2, '.', '');
    }

    /**
     * @param  numeric-string  $first
     * @param  numeric-string  $second
     */
    public static function pricesEqual(string $first, string $second): bool
    {
        return bccomp($first, $second, 16) === 0;
    }

    /**
     * "Xm ago" for a DB timestamp. The connection is pinned to UTC and all
     * engine timestamps are true UTC, so no skew correction is needed. A
     * genuinely future stamp renders as "X from now" — surfaced, not masked —
     * so a clock/timezone regression can't silently read "just now" again.
     */
    public static function humanAgo(mixed $ts): ?string
    {
        if ($ts === null) {
            return null;
        }

        return CarbonImmutable::parse($ts)->diffForHumans(['short' => true]);
    }
}
