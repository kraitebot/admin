<?php

declare(strict_types=1);

namespace App\Support;

/** Two-letter badge shown next to an exchange. Looked up by canonical or name, either case. */
final class ExchangeMonogram
{
    private const MONOGRAMS = ['binance' => 'B', 'bybit' => 'BY', 'kucoin' => 'KU', 'bitget' => 'BG'];

    public static function for(string $exchange, ?string $name = null): string
    {
        return self::MONOGRAMS[strtolower($exchange)] ?? strtoupper(substr($name ?? $exchange, 0, 2));
    }
}
