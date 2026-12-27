<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Support\Backtest\BinanceRestCandleFetcher;
use Kraite\Core\Support\Backtest\BinanceVisionCandleFetcher;
use Kraite\Core\Support\Backtest\CandleCoverageVerifier;
use Kraite\Core\Support\Backtest\TaapiCandlesFetcher;
use Throwable;
use App\Support\SafeErrorMessage;

/**
 * Manual three-tier candle pull (Vision, Binance REST, TAAPI) and the plain
 * text summary of what each tier did.
 *
 * @phpstan-type VisionReport array{
 *   months_downloaded?: int,
 *   months_already_covered?: int,
 *   candles_upserted?: int,
 *   earliest_candle?: string|null,
 *   latest_candle?: string|null,
 *   errors?: array<int, string>
 * }
 * @phpstan-type RestGaps array{
 *   gaps_found?: int,
 *   gaps_filled?: int,
 *   inserted?: int,
 *   skipped?: array<int, array{from: string, to: string, missing: int, reason: string}>
 * }
 * @phpstan-type RestReport array{
 *   inserted?: int,
 *   earliest?: string|null,
 *   latest?: string|null,
 *   pages?: int,
 *   skipped?: bool,
 *   reason?: string,
 *   gaps?: RestGaps
 * }
 * @phpstan-type TaapiReport array{
 *   inserted?: int,
 *   earliest?: string|null,
 *   latest?: string|null,
 *   source_url?: string,
 *   skipped?: bool,
 *   reason?: string,
 *   requested?: int
 * }
 * @phpstan-type CandleReports array{
 *   vision: VisionReport|null,
 *   rest: RestReport|null,
 *   taapi: TaapiReport|null,
 *   vision_error: string|null,
 *   rest_error: string|null,
 *   taapi_error: string|null
 * }
 * @phpstan-type FetchCandlePayload array{
 *   ok: bool,
 *   window_months: int,
 *   vision: VisionReport|null,
 *   rest: RestReport|null,
 *   taapi: TaapiReport|null,
 *   vision_error: string|null,
 *   rest_error: string|null,
 *   taapi_error: string|null,
 *   coverage: CoverageReport|null,
 *   has_holes: bool,
 *   message: string
 * }
 * @phpstan-type CoverageReport array{
 *   timeframe?: string,
 *   total_present?: int,
 *   earliest?: string|null,
 *   latest?: string|null,
 *   span_hours?: float|null,
 *   expected_if_contiguous?: int,
 *   holes_count?: int,
 *   holes_sample?: array<int, array{from: string, to: string, missing: int}>,
 *   contiguity_percent?: float,
 *   is_fresh?: bool,
 *   staleness_hours?: float|null
 * }
 * @phpstan-type ValidatedInput array<string, scalar|null>
 */
final class BacktestCandleFetchService
{
    public function __construct(private readonly BacktestWindow $window) {}

    /**
     * @param  ValidatedInput  $validated
     * @return FetchCandlePayload
     */
    public function fetch(array $validated): array
    {
        $symbol = ExchangeSymbol::findOrFail((int) $validated['exchange_symbol_id']);
        $timeframe = (string) $validated['timeframe'];
        $maxMonths = $this->window->months($timeframe, $validated);
        $reports = $this->fetchCandleReports($symbol, $timeframe, $maxMonths, $validated);
        $coverage = $this->verifyFetchCoverage($symbol, $timeframe);

        return $this->fetchCandlePayload($maxMonths, $reports, $coverage);
    }

    /**
     * @param  ValidatedInput  $validated
     * @return CandleReports
     */
    private function fetchCandleReports(
        ExchangeSymbol $symbol,
        string $timeframe,
        int $maxMonths,
        array $validated,
    ): array {
        $isBinance = mb_strtolower($symbol->apiSystem->canonical ?? '') === 'binance';
        [$vision, $visionError] = $this->fetchVisionReport($symbol, $timeframe, $maxMonths, $isBinance);
        [$rest, $restError] = $this->fetchRestReport($symbol, $timeframe, $validated, $isBinance);
        [$taapi, $taapiError] = $this->fetchTaapiReport($symbol, $timeframe, (bool) ($validated['taapi_topup'] ?? true));

        return [
            'vision' => $vision,
            'rest' => $rest,
            'taapi' => $taapi,
            'vision_error' => $visionError,
            'rest_error' => $restError,
            'taapi_error' => $taapiError,
        ];
    }

    /**
     * @return array{0: VisionReport|null, 1: string|null}
     */
    private function fetchVisionReport(ExchangeSymbol $symbol, string $timeframe, int $maxMonths, bool $isBinance): array
    {
        if (! $isBinance) {
            return [null, null];
        }

        try {
            return [(new BinanceVisionCandleFetcher)->fetch($symbol, $timeframe, $maxMonths), null];
        } catch (Throwable $e) {
            report($e);

            return [null, SafeErrorMessage::from($e)];
        }
    }

    /**
     * @param  ValidatedInput  $validated
     * @return array{0: RestReport|null, 1: string|null}
     */
    private function fetchRestReport(ExchangeSymbol $symbol, string $timeframe, array $validated, bool $isBinance): array
    {
        if (! $isBinance) {
            return [null, null];
        }

        try {
            $rest = new BinanceRestCandleFetcher;
            $forward = $rest->fetch($symbol, $timeframe);
            $gapLookbackTs = $this->window->since($timeframe, $validated)?->getTimestamp();

            return [array_merge($forward, ['gaps' => $rest->fillGaps($symbol, $timeframe, $gapLookbackTs)]), null];
        } catch (Throwable $e) {
            report($e);

            return [null, SafeErrorMessage::from($e)];
        }
    }

    /**
     * @return array{0: TaapiReport|null, 1: string|null}
     */
    private function fetchTaapiReport(ExchangeSymbol $symbol, string $timeframe, bool $useTopup): array
    {
        if (! $useTopup) {
            return [null, null];
        }

        try {
            return [(new TaapiCandlesFetcher)->fetch($symbol, $timeframe, 200, 0), null];
        } catch (Throwable $e) {
            report($e);

            return [null, SafeErrorMessage::from($e)];
        }
    }

    /**
     * @return CoverageReport|null
     */
    private function verifyFetchCoverage(ExchangeSymbol $symbol, string $timeframe): ?array
    {
        try {
            return (new CandleCoverageVerifier)->verify($symbol, $timeframe);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  CandleReports  $reports
     * @param  CoverageReport|null  $coverage
     * @return FetchCandlePayload
     */
    private function fetchCandlePayload(int $maxMonths, array $reports, ?array $coverage): array
    {
        $ok = $reports['vision'] !== null || $reports['rest'] !== null || $reports['taapi'] !== null;
        $payload = [
            'ok' => $ok,
            'window_months' => $maxMonths,
            'vision' => $reports['vision'],
            'rest' => $reports['rest'],
            'taapi' => $reports['taapi'],
            'vision_error' => $reports['vision_error'],
            'rest_error' => $reports['rest_error'],
            'taapi_error' => $reports['taapi_error'],
            'coverage' => $coverage,
            'has_holes' => $coverage !== null && (($coverage['holes_count'] ?? 0) > 0),
        ];
        $payload['message'] = $this->fetchCandleMessage($maxMonths, $reports, $coverage);

        return $payload;
    }

    /**
     * @param  CandleReports  $reports
     * @param  CoverageReport|null  $coverage
     */
    private function fetchCandleMessage(int $maxMonths, array $reports, ?array $coverage): string
    {
        return $this->formatFetchSummary(
            $maxMonths,
            $reports['vision'],
            $reports['rest'],
            $reports['taapi'],
            $reports['vision_error'],
            $reports['rest_error'],
            $reports['taapi_error'],
            $coverage,
        );
    }

    /**
     * @param  VisionReport|null  $vision
     * @param  RestReport|null  $rest
     * @param  TaapiReport|null  $taapi
     * @param  CoverageReport|null  $coverage
     */
    private function formatFetchSummary(
        int $windowMonths,
        ?array $vision,
        ?array $rest,
        ?array $taapi,
        ?string $visionError,
        ?string $restError,
        ?string $taapiError,
        ?array $coverage,
    ): string {
        $parts = array_filter([
            sprintf('Window: %d months', $windowMonths),
            $this->formatVisionSummary($vision, $visionError),
            $this->formatRestSummary($rest, $restError),
            $this->formatTaapiSummary($taapi, $taapiError),
            $this->formatCoverageSummary($coverage),
        ], static fn (?string $part): bool => $part !== null);

        return empty($parts) ? 'No fetch performed.' : implode(' · ', $parts);
    }

    /**
     * @param  VisionReport|null  $vision
     */
    private function formatVisionSummary(?array $vision, ?string $error): ?string
    {
        if ($vision !== null) {
            $errors = $vision['errors'] ?? [];

            return sprintf(
                'Vision: %d new + %d already-covered months → %d candles%s',
                $this->defaultCount($vision['months_downloaded'] ?? null),
                $this->defaultCount($vision['months_already_covered'] ?? null),
                $this->defaultCount($vision['candles_upserted'] ?? null),
                $errors === [] ? '' : ' ('.count($errors).' errors)',
            );
        }

        return $error === null ? null : 'Vision skipped: '.$error;
    }

    /**
     * @param  RestReport|null  $rest
     */
    private function formatRestSummary(?array $rest, ?string $error): ?string
    {
        if ($rest === null) {
            return $error === null ? null : 'Binance REST skipped: '.$error;
        }

        $gaps = $rest['gaps'] ?? null;
        $summary = $this->formatRestCounts($rest, $gaps);
        $skipped = $this->formatSkippedGaps($gaps);

        return implode(' · ', array_filter([$summary, $skipped], static fn (?string $part): bool => $part !== null));
    }

    /**
     * @param  RestReport  $rest
     * @param  RestGaps|null  $gaps
     */
    private function formatRestCounts(array $rest, ?array $gaps): string
    {
        $forwardInserted = $this->defaultCount($rest['inserted'] ?? null);
        $gapsInserted = $this->defaultCount($gaps['inserted'] ?? null);
        $totalInserted = $forwardInserted + $gapsInserted;

        if ($this->restIsCurrent($rest, $gaps)) {
            return 'Binance REST: already current';
        }

        return sprintf(
            'Binance REST: %d candles (%d forward, %d gap-fill across %d gap(s))',
            $totalInserted,
            $forwardInserted,
            $gapsInserted,
            $this->defaultCount($gaps['gaps_found'] ?? null),
        );
    }

    private function defaultCount(?int $value): int
    {
        return $value ?? 0;
    }

    /**
     * @param  RestReport  $rest
     * @param  RestGaps|null  $gaps
     */
    private function restIsCurrent(array $rest, ?array $gaps): bool
    {
        return ($rest['skipped'] ?? false) === true
            && $this->defaultCount($gaps['gaps_filled'] ?? null) === 0
            && $this->defaultCount($gaps['gaps_found'] ?? null) === 0;
    }

    /**
     * @param  RestGaps|null  $gaps
     */
    private function formatSkippedGaps(?array $gaps): ?string
    {
        if (($gaps['skipped'] ?? []) === []) {
            return null;
        }

        return sprintf('⚠ %d gap(s) still unfilled after Binance REST', count($gaps['skipped']));
    }

    /**
     * @param  TaapiReport|null  $taapi
     */
    private function formatTaapiSummary(?array $taapi, ?string $error): ?string
    {
        if ($taapi === null) {
            return $error === null ? null : 'TAAPI skipped: '.$error;
        }

        if (($taapi['skipped'] ?? false) === true) {
            return sprintf('TAAPI: already current (latest %s)', $taapi['latest'] ?? 'n/a');
        }

        return sprintf(
            'TAAPI: %d candles (latest %s)',
            $taapi['inserted'] ?? 0,
            $taapi['latest'] ?? 'n/a',
        );
    }

    /**
     * @param  CoverageReport|null  $coverage
     */
    private function formatCoverageSummary(?array $coverage): ?string
    {
        if ($coverage === null) {
            return null;
        }

        $holes = $this->defaultCount($coverage['holes_count'] ?? null);
        if ($holes > 0) {
            return sprintf(
                '⚠ %d hole(s) remain — %s%% contiguity, earliest %s, latest %s',
                $holes,
                $this->coverageText($coverage['contiguity_percent'] ?? null),
                $this->coverageText($coverage['earliest'] ?? null),
                $this->coverageText($coverage['latest'] ?? null),
            );
        }

        return sprintf(
            'Coverage: contiguous (%d candles, earliest %s, latest %s)',
            $this->defaultCount($coverage['total_present'] ?? null),
            $this->coverageText($coverage['earliest'] ?? null),
            $this->coverageText($coverage['latest'] ?? null),
        );
    }

    private function coverageText(string|float|int|null $value): string
    {
        return $value === null ? 'n/a' : (string) $value;
    }
}
