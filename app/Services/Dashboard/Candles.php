<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Kraite;

/**
 * Candle-derived market data: direction dots, four-hour trends and the last close.
 */
class Candles
{
    /**
     * Approx-duration table used to sort the engine's active timeframes
     * longest-first, regardless of the order Kraite::timeframes() returns
     * them in.
     *
     * @var array<string, int>
     */
    private const TIMEFRAME_SECONDS = [
        '1m' => 60, '3m' => 180, '5m' => 300, '15m' => 900, '30m' => 1800,
        '1h' => 3600, '2h' => 7200, '4h' => 14400, '6h' => 21600, '8h' => 28800, '12h' => 43200,
        '1d' => 86400, '3d' => 259200, '1w' => 604800, '1M' => 2592000,
    ];

    /** @var array<int, string>|null */
    private ?array $dotTimeframes = null;

    /**
     * Engine-active timeframes for the direction-dot strip, sorted longest-
     * first so dots read macro→micro on the tile (1d, 4h, 1h…). Source of
     * truth is the `Kraite::timeframes()` singleton — same list ingestion
     * uses to schedule indicator + candle work, so the dashboard never
     * shows a timeframe the engine isn't tracking.
     *
     * @return array<int, string>
     */
    public function dotTimeframes(): array
    {
        return $this->dotTimeframes ??= collect(Kraite::timeframes())
            ->filter(fn ($tf) => isset(self::TIMEFRAME_SECONDS[$tf]))
            ->unique()
            ->sortByDesc(fn ($tf) => self::TIMEFRAME_SECONDS[$tf])
            ->values()
            ->all();
    }

    /**
     * Pull the OPEN of the most recent candle per (exchange_symbol_id,
     * timeframe). The open of the running bucket equals the close of the
     * previous closed bucket — same boundary price, so comparing mark
     * against this value answers "where does the live price sit relative
     * to the start of the current candle?" without needing to know
     * whether ingestion has flipped the row to a new bucket yet.
     *
     * Avoids the prior pitfall where the top row's `close` was being
     * live-updated by ingestion (close ≈ mark), which made every dot
     * collapse toward flat/up.
     *
     * @param  array<int, int>  $exchangeSymbolIds
     * @return array<int, array<string, string>>
     */
    public function loadCandleOpens(array $exchangeSymbolIds): array
    {
        if ($exchangeSymbolIds === []) {
            return [];
        }

        return $this->indexCandleOpens($this->candleOpenRows($exchangeSymbolIds));
    }

    /**
     * @param  array<int, int>  $exchangeSymbolIds
     * @return Collection<int, \stdClass>
     */
    private function candleOpenRows(array $exchangeSymbolIds): Collection
    {
        $newest = DB::table('candles')
            ->select('exchange_symbol_id', 'timeframe')
            ->selectRaw('MAX(timestamp) AS newest')
            ->whereIn('exchange_symbol_id', $exchangeSymbolIds)
            ->whereIn('timeframe', $this->dotTimeframes())
            ->groupBy('exchange_symbol_id', 'timeframe');

        return DB::table('candles')
            ->joinSub($newest, 'newest_candles', fn (JoinClause $join) => $join
                ->on('candles.exchange_symbol_id', '=', 'newest_candles.exchange_symbol_id')
                ->on('candles.timeframe', '=', 'newest_candles.timeframe')
                ->on('candles.timestamp', '=', 'newest_candles.newest'))
            ->get(['candles.exchange_symbol_id', 'candles.timeframe', 'candles.open']);
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array<int, array<string, string>>
     */
    private function indexCandleOpens(Collection $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[$row->exchange_symbol_id][$row->timeframe] = (string) $row->open;
        }

        return $result;
    }

    /**
     * Build a position's per-timeframe dot list by comparing the live mark
     * price against the last closed candle's close on each timeframe. Up =
     * mark > last_close, down = mark < last_close, flat = exactly equal,
     * none = either side missing.
     *
     * @param  array<string, string>  $candleOpensByTimeframe  [tf => current candle's open price]
     * @return array<int, array{timeframe: string, direction: string}>
     */
    public function buildTimeframeDots(?string $currentPrice, array $candleOpensByTimeframe): array
    {
        $dots = [];
        foreach ($this->dotTimeframes() as $tf) {
            $candleOpen = $candleOpensByTimeframe[$tf] ?? null;
            $direction = $this->directionFromLive($currentPrice, $candleOpen);

            // Drop timeframes with no candle data — no value in showing a
            // permanently-grey placeholder. Only render dots we can colour.
            if ($direction === 'none') {
                continue;
            }

            $dots[] = [
                'timeframe' => $tf,
                'direction' => $direction,
            ];
        }

        return $dots;
    }

    private function directionFromLive(?string $current, ?string $lastClose): string
    {
        if ($current === null || $lastClose === null
            || ! is_numeric($current) || ! is_numeric($lastClose)) {
            return 'none';
        }

        $cmp = bccomp($current, $lastClose, 16);

        return match (true) {
            $cmp > 0 => 'up',
            $cmp < 0 => 'down',
            default => 'flat',
        };
    }

    /**
     * Prefer the dedicated 15-minute visual series: 17 closes cover exactly
     * four hours from first to last point. Fall back per symbol to the finest
     * engine-active timeframe with a complete four-hour span while ingestion
     * warms the denser series.
     *
     * @param  array<int, int>  $exchangeSymbolIds
     * @return array<int, array<int, float>>
     */
    public function loadFourHourSparks(array $exchangeSymbolIds): array
    {
        if ($exchangeSymbolIds === []) {
            return [];
        }

        $timeframes = $this->fourHourTimeframes();
        if ($timeframes->isEmpty()) {
            return [];
        }

        $pointLimits = $this->fourHourPointLimits($timeframes);
        $series = $this->fetchFourHourSeries(
            $exchangeSymbolIds,
            $timeframes,
            (int) $pointLimits->max(),
        );

        return $this->selectFourHourSparks($exchangeSymbolIds, $timeframes, $pointLimits, $series);
    }

    /** @return Collection<int, string> */
    private function fourHourTimeframes(): Collection
    {
        return collect(['15m'])
            ->merge(Kraite::timeframes())
            ->filter(fn (string $timeframe): bool => $this->isFourHourTimeframe($timeframe))
            ->sortBy(fn (string $timeframe): int => self::TIMEFRAME_SECONDS[$timeframe])
            ->unique()
            ->values();
    }

    private function isFourHourTimeframe(string $timeframe): bool
    {
        return isset(self::TIMEFRAME_SECONDS[$timeframe])
            && self::TIMEFRAME_SECONDS[$timeframe] <= 14_400;
    }

    /**
     * @param  Collection<int, string>  $timeframes
     * @return Collection<string, int>
     */
    private function fourHourPointLimits(Collection $timeframes): Collection
    {
        return $timeframes->mapWithKeys(fn (string $timeframe): array => [
            $timeframe => intdiv(14_400, self::TIMEFRAME_SECONDS[$timeframe]) + 1,
        ]);
    }

    /**
     * @param  array<int, int>  $exchangeSymbolIds
     * @param  Collection<int, string>  $timeframes
     * @return array<int, array<string, array<int, float>>>
     */
    private function fetchFourHourSeries(array $exchangeSymbolIds, Collection $timeframes, int $maxPointLimit): array
    {
        $rows = $this->fourHourCandleRows($exchangeSymbolIds, $timeframes, $maxPointLimit);
        $series = [];
        foreach ($rows as $row) {
            if (is_numeric($row->close)) {
                $series[(int) $row->exchange_symbol_id][$row->timeframe][] = (float) $row->close;
            }
        }

        return $series;
    }

    /**
     * The newest points of each symbol and timeframe. Every branch is read
     * through the (symbol, timeframe, timestamp) index and stops at its limit,
     * so the cost does not grow with the stored history.
     *
     * @param  array<int, int>  $exchangeSymbolIds
     * @param  Collection<int, string>  $timeframes
     * @return Collection<int, \stdClass>
     */
    private function fourHourCandleRows(array $exchangeSymbolIds, Collection $timeframes, int $maxPointLimit): Collection
    {
        $newest = null;

        foreach ($exchangeSymbolIds as $exchangeSymbolId) {
            foreach ($timeframes as $timeframe) {
                $branch = DB::table('candles')
                    ->select('exchange_symbol_id', 'timeframe', 'close', 'timestamp')
                    ->where('exchange_symbol_id', $exchangeSymbolId)
                    ->where('timeframe', $timeframe)
                    ->whereNotNull('close')
                    ->orderByDesc('timestamp')
                    ->limit($maxPointLimit);

                $newest = $newest === null ? $branch : $newest->unionAll($branch);
            }
        }

        if ($newest === null) {
            return collect();
        }

        return $newest->get()->sortBy('timestamp')->values();
    }

    /**
     * @param  array<int, int>  $exchangeSymbolIds
     * @param  Collection<int, string>  $timeframes
     * @param  Collection<string, int>  $pointLimits
     * @param  array<int, array<string, array<int, float>>>  $series
     * @return array<int, array<int, float>>
     */
    private function selectFourHourSparks(array $exchangeSymbolIds, Collection $timeframes, Collection $pointLimits, array $series): array
    {
        $sparks = [];
        foreach ($exchangeSymbolIds as $exchangeSymbolId) {
            foreach ($timeframes as $timeframe) {
                $pointLimit = (int) $pointLimits->get($timeframe);
                $candidate = $series[(int) $exchangeSymbolId][$timeframe] ?? [];

                if (count($candidate) >= $pointLimit) {
                    $sparks[(int) $exchangeSymbolId] = array_slice($candidate, -$pointLimit);

                    break;
                }
            }
        }

        return $sparks;
    }

    /**
     * Live mark price with a candle-close fallback. The mark feed only runs
     * where ingestion's WS streams are active (production); on environments
     * without it, the latest close on the shortest engine timeframe is the
     * freshest price on record — same semantic class, slightly staler.
     */
    public function markOrLastClose(int $exchangeSymbolId, ?string $mark): ?string
    {
        if ($mark !== null && is_numeric($mark)) {
            return $mark;
        }

        return $this->lastCloses([$exchangeSymbolId])[$exchangeSymbolId] ?? null;
    }

    /**
     * Latest recorded close per symbol, in one query. Candles of several
     * timeframes can start at the same moment; the shortest one holds the
     * freshest close.
     *
     * @param  array<int, int>  $exchangeSymbolIds
     * @return array<int, ?string> Every requested id, null without candles.
     */
    public function lastCloses(array $exchangeSymbolIds): array
    {
        if ($exchangeSymbolIds === []) {
            return [];
        }

        $newest = DB::table('candles')
            ->select('exchange_symbol_id')
            ->selectRaw('MAX(timestamp) AS newest')
            ->whereIn('exchange_symbol_id', $exchangeSymbolIds)
            ->groupBy('exchange_symbol_id');

        $candles = DB::table('candles')
            ->joinSub($newest, 'newest_candles', fn (JoinClause $join) => $join
                ->on('candles.exchange_symbol_id', '=', 'newest_candles.exchange_symbol_id')
                ->on('candles.timestamp', '=', 'newest_candles.newest'))
            ->get(['candles.exchange_symbol_id', 'candles.timeframe', 'candles.close'])
            ->sortBy(fn (\stdClass $candle): int => self::TIMEFRAME_SECONDS[$candle->timeframe] ?? PHP_INT_MAX);

        $closes = array_fill_keys($exchangeSymbolIds, null);

        foreach ($candles as $candle) {
            $closes[$candle->exchange_symbol_id] ??= $candle->close === null ? null : (string) $candle->close;
        }

        return $closes;
    }
}
