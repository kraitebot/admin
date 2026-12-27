<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use Carbon\Carbon;
use Kraite\Core\Enums\BacktestTimeframe;

/**
 * Turns the operator's window inputs into a fetch depth and a start moment.
 * Candle times are stored in UTC, so every date is read as UTC.
 */
final class BacktestWindow
{
    public const DEFAULT_MONTHS = 24;

    /**
     * Resolve the effective months-back window for Vision.
     *
     * Precedence: since > candles_back > explicit max_months > default 24.
     * Clamped to [1, 48] to match BinanceVisionCandleFetcher's hard cap.
     *
     * @param  array<string, mixed>  $input
     */
    public function months(string $timeframe, array $input): int
    {
        $since = $this->sinceInput($input);

        if ($since !== null) {
            $days = max(1, (int) ceil(Carbon::parse($since, 'UTC')->diffInDays(Carbon::now('UTC'), absolute: true)));

            return max(1, min(48, (int) ceil($days / 30)));
        }

        if (isset($input['candles_back'])) {
            $hours = (int) $input['candles_back'] * (BacktestTimeframe::from($timeframe)->seconds() / 3600);

            return max(1, min(48, (int) ceil($hours / (30 * 24))));
        }

        if (isset($input['max_months'])) {
            return max(1, min(48, (int) $input['max_months']));
        }

        return self::DEFAULT_MONTHS;
    }

    /**
     * Resolve the effective window start. Same inputs drive both fetch depth
     * and simulator window: `since` wins over `candles_back`; empty returns
     * null = walk everything.
     *
     * @param  array<string, mixed>  $input
     */
    public function since(string $timeframe, array $input): ?Carbon
    {
        $since = $this->sinceInput($input);

        if ($since !== null) {
            return Carbon::parse($since, 'UTC')->utc();
        }

        if (isset($input['candles_back'])) {
            $seconds = (int) $input['candles_back'] * BacktestTimeframe::from($timeframe)->seconds();

            return Carbon::now('UTC')->subSeconds($seconds);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function sinceInput(array $input): ?string
    {
        $since = $input['since'] ?? null;

        return is_string($since) && $since !== '' ? $since : null;
    }
}
