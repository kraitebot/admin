<?php

declare(strict_types=1);

namespace App\Support;

/** How the positions page prints numbers, ages and times. */
final class PositionFormat
{
    public static function num(string|int|float $value): float
    {
        return (float) str_replace(',', '', (string) $value);
    }

    public static function usd0(float|int $value): string
    {
        return '$'.number_format(round($value));
    }

    /** A null result is unknown: a dash, never a zero. */
    public static function usdSigned(?float $value): string
    {
        return $value === null ? '—' : ($value >= 0 ? '+$' : '−$').number_format(abs($value), 2);
    }

    public static function pctSigned(?float $value): string
    {
        return $value === null ? '—' : ($value >= 0 ? '+' : '−').number_format(abs($value), 2).'%';
    }

    /** An unknown result is neutral, never green. */
    public static function tone(?float $value): string
    {
        return $value === null ? 'text-fg-mute' : ($value >= 0 ? 'text-pnlup' : 'text-pnldown');
    }

    /** Round first, then pick the unit, so there is no "60m" or "1d 24h". */
    public static function age(float $hours): string
    {
        $minutes = (int) round($hours * 60);

        if ($minutes < 60) {
            return $minutes.'m';
        }

        $whole = (int) round($hours);

        if ($whole < 24) {
            return $whole.'h';
        }

        $rest = $whole % 24;

        return intdiv($whole, 24).'d'.($rest ? ' '.$rest.'h' : '');
    }

    public static function time(?int $timestamp): string
    {
        return $timestamp ? gmdate('M j, H:i', $timestamp).' UTC' : '—';
    }
}
