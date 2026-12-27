<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use App\Services\BacktestStopLossRecency;
use Carbon\Carbon;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Support\Backtest\BacktestSimulator;
use Kraite\Core\Support\Backtest\CandleCoverageVerifier;
use RuntimeException;

/**
 * A single backtest run and the single-lever adjustment search.
 *
 * @phpstan-type ValidatedInput array<string, scalar|null>
 * @phpstan-type StructuredValue scalar|array<array-key, scalar|array<array-key, scalar|array<array-key, scalar|array<array-key, scalar|null>|null>|null>|null>
 * @phpstan-type BacktestResult array{
 *   rows: array<int, array<string, StructuredValue>>,
 *   totals: array<string, StructuredValue>,
 *   ...
 * }
 * @phpstan-type SimulationArguments array{
 *   symbol: ExchangeSymbol,
 *   timeframe: string,
 *   margin: string,
 *   leverage: int,
 *   totalLimitOrders: int,
 *   multipliers: array<int, string>|null,
 *   tpPercent: string,
 *   gapLongPercent: string|null,
 *   gapShortPercent: string|null,
 *   slPercent: string,
 *   skipStopLoss: bool,
 *   daysToIgnore: int,
 *   limitHit: int|null,
 *   specificCandle: Carbon|null,
 *   since: Carbon|null
 * }
 * @phpstan-type AdjustmentCandidate array{
 *   lever: string,
 *   delta: float,
 *   gap_long?: float,
 *   gap_short?: float,
 *   sl?: float,
 *   stops: int,
 *   acceptable: bool
 * }
 */
final class BacktestSimulationService
{
    public function __construct(
        private readonly BacktestWindow $window,
        private readonly BacktestCoverageService $coverage,
        private readonly BacktestStopLossRecency $stopLossRecency,
    ) {}

    /**
     * @param  ValidatedInput  $validated
     * @return array<string, mixed>
     */
    public function run(array $validated): array
    {
        $symbol = ExchangeSymbol::findOrFail((int) $validated['exchange_symbol_id']);
        $timeframe = (string) $validated['timeframe'];
        $coverage = (new CandleCoverageVerifier)->verify($symbol, $timeframe);
        $result = (new BacktestSimulator)->simulate(...$this->backtestSimulationArguments(
            $symbol,
            $timeframe,
            $validated,
            $this->window->since($timeframe, $validated),
        ));
        $this->addStopLossRecency($result);
        [$result, $truncated] = $this->truncateBacktestRows($result, (int) ($validated['max_rows'] ?? 500));

        return [
            'ok' => true,
            'pair' => $symbol->parsed_trading_pair,
            'pair_name' => $symbol->symbol?->name,
            'result' => $result,
            'rows_truncated' => $truncated,
            'coverage' => $coverage,
            'coverage_warning' => $this->coverage->warning($coverage, $timeframe, $validated),
        ];
    }

    /**
     * Tries a wider limit gap or a wider stop-loss in small steps and reports
     * which brings the stop-loss count under the approve threshold.
     *
     * @param  ValidatedInput  $validated
     * @return array<string, mixed>
     */
    public function suggestAdjustment(array $validated): array
    {
        $symbol = ExchangeSymbol::findOrFail((int) $validated['exchange_symbol_id']);
        $timeframe = (string) $validated['timeframe'];
        $gapLong = $validated['gap_long_percent'] ?? $symbol->percentage_gap_long;
        $gapShort = $validated['gap_short_percent'] ?? $symbol->percentage_gap_short;

        if ($gapLong === null || $gapShort === null) {
            throw new RuntimeException('This token has no stored limit gap. Fill in Gap long and Gap short, then try again.');
        }

        $base = [
            ...$validated,
            'gap_long_percent' => (float) $gapLong,
            'gap_short_percent' => (float) $gapShort,
            'sl_percent' => (float) $validated['sl_percent'],
        ];
        $since = $this->window->since($timeframe, $validated);
        $candidates = $this->adjustmentCandidates($symbol, $timeframe, $base, $since);

        return [
            'ok' => true,
            'acceptable_max' => BacktestEnvelope::APPROVE_STOPS_BELOW,
            'candidates' => $candidates,
            'best' => $this->bestAdjustment($candidates),
        ];
    }

    /**
     * @param  ValidatedInput  $base
     * @return array<int, AdjustmentCandidate>
     */
    private function adjustmentCandidates(ExchangeSymbol $symbol, string $timeframe, array $base, ?Carbon $since): array
    {
        $candidates = [];
        foreach ([0.5, 1.0, 1.5] as $delta) {
            $gapLong = $base['gap_long_percent'] + $delta;
            $gapShort = $base['gap_short_percent'] + $delta;
            $sl = $base['sl_percent'] + $delta;

            $candidates[] = [
                'lever' => 'gap',
                'delta' => $delta,
                'gap_long' => round($gapLong, 2),
                'gap_short' => round($gapShort, 2),
                ...$this->adjustmentOutcome($symbol, $timeframe, [...$base, 'gap_long_percent' => $gapLong, 'gap_short_percent' => $gapShort], $since),
            ];
            $candidates[] = [
                'lever' => 'sl',
                'delta' => $delta,
                'sl' => round($sl, 2),
                ...$this->adjustmentOutcome($symbol, $timeframe, [...$base, 'sl_percent' => $sl], $since),
            ];
        }

        return $candidates;
    }

    /**
     * A run that resolved no simulation has no stops either, and is never
     * acceptable: nothing was tested.
     *
     * @param  ValidatedInput  $config
     * @return array{stops: int, acceptable: bool}
     */
    private function adjustmentOutcome(ExchangeSymbol $symbol, string $timeframe, array $config, ?Carbon $since): array
    {
        $totals = (new BacktestSimulator)->simulate(...$this->backtestSimulationArguments($symbol, $timeframe, $config, $since))['totals'];
        $stops = (int) ($totals['stops'] ?? 0);
        $resolved = $stops + (int) ($totals['tp_market_only'] ?? 0) + (int) ($totals['reboundable'] ?? 0);

        return [
            'stops' => $stops,
            'acceptable' => $resolved > 0 && $stops < BacktestEnvelope::APPROVE_STOPS_BELOW,
        ];
    }

    /**
     * @param  ValidatedInput  $validated
     * @return SimulationArguments
     */
    private function backtestSimulationArguments(
        ExchangeSymbol $symbol,
        string $timeframe,
        array $validated,
        ?Carbon $windowSince,
    ): array {
        return [
            'symbol' => $symbol,
            'timeframe' => $timeframe,
            'margin' => BacktestEnvelope::MARGIN,
            'leverage' => BacktestEnvelope::LEVERAGE,
            'totalLimitOrders' => BacktestEnvelope::TOTAL_LIMIT_ORDERS,
            'multipliers' => BacktestEnvelope::MULTIPLIERS,
            'tpPercent' => (string) $validated['tp_percent'],
            'gapLongPercent' => isset($validated['gap_long_percent']) ? (string) $validated['gap_long_percent'] : null,
            'gapShortPercent' => isset($validated['gap_short_percent']) ? (string) $validated['gap_short_percent'] : null,
            'slPercent' => (string) $validated['sl_percent'],
            'skipStopLoss' => false,
            'daysToIgnore' => 0,
            'limitHit' => isset($validated['limit_hit']) ? (int) $validated['limit_hit'] : null,
            'specificCandle' => null,
            'since' => $windowSince,
        ];
    }

    /**
     * @param  BacktestResult  $result
     */
    private function addStopLossRecency(array &$result): void
    {
        $coverage = $result['totals']['sl_coverage'] ?? [];
        if (! is_array($coverage)) {
            return;
        }

        foreach ($this->stopLossRecency->latestByDirection($result['rows']) as $direction => $stoppedAt) {
            if (! isset($coverage[$direction]) || ! is_array($coverage[$direction])) {
                $coverage[$direction] = [];
            }

            $coverage[$direction]['latest_stop_at'] = $stoppedAt;
        }

        $result['totals']['sl_coverage'] = $coverage;
    }

    /**
     * Over the cap, stopped rows are kept ahead of inconclusive ones: they are
     * the rows worth analysing.
     *
     * @param  BacktestResult  $result
     * @return array{0: BacktestResult, 1: bool}
     */
    private function truncateBacktestRows(array $result, int $maxRows): array
    {
        if (count($result['rows']) <= $maxRows) {
            return [$result, false];
        }

        $result['rows'] = array_slice(StoppedFirst::sort($result['rows']), 0, $maxRows);

        return [$result, true];
    }

    /**
     * @param  array<int, AdjustmentCandidate>  $candidates
     * @return AdjustmentCandidate|null
     */
    private function bestAdjustment(array $candidates): ?array
    {
        $best = null;
        foreach ($candidates as $candidate) {
            if ($this->isBetterAdjustment($candidate, $best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * @param  AdjustmentCandidate  $candidate
     * @param  AdjustmentCandidate|null  $best
     */
    private function isBetterAdjustment(array $candidate, ?array $best): bool
    {
        if (! $candidate['acceptable']) {
            return false;
        }

        if ($best === null || $candidate['delta'] < $best['delta']) {
            return true;
        }

        return $this->isPreferredAdjustmentTie($candidate, $best);
    }

    /**
     * @param  AdjustmentCandidate  $candidate
     * @param  AdjustmentCandidate  $best
     */
    private function isPreferredAdjustmentTie(array $candidate, array $best): bool
    {
        return $candidate['delta'] === $best['delta']
            && $candidate['lever'] === 'gap'
            && $best['lever'] === 'sl';
    }
}
