<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Kraite\Core\Jobs\Backtest\EnsureBacktestCandleCoverageStep;
use Kraite\Core\Jobs\Backtest\VerifyCoverageResultStep;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Support\Backtest\CandleCoverageVerifier;
use Kraite\Core\Support\Backtest\CoverageGate;
use StepDispatcher\Models\Step;

/**
 * Candle coverage: the audit, the advisory warning, and the worker-fleet block
 * that tops the candles up.
 *
 * @phpstan-type ValidatedInput array<string, scalar|null>
 */
final class BacktestCoverageService
{
    private const FAILED_STATES = ['Failed', 'Stopped', 'Cancelled'];

    public function __construct(private readonly BacktestWindow $window) {}

    /**
     * @return array{ok: true, coverage: array<string, mixed>, pair: string|null}
     */
    public function verify(int $exchangeSymbolId, string $timeframe): array
    {
        $symbol = ExchangeSymbol::findOrFail($exchangeSymbolId);

        return [
            'ok' => true,
            'coverage' => (new CandleCoverageVerifier)->verify($symbol, $timeframe),
            'pair' => $symbol->parsed_trading_pair,
        ];
    }

    /**
     * The advisory line shown with a run graded on imperfect candles. The
     * window is the one the run used, so a short history is reported.
     *
     * @param  array<string, mixed>  $coverage
     * @param  ValidatedInput  $input
     */
    public function warning(array $coverage, string $timeframe, array $input): ?string
    {
        $gate = CoverageGate::evaluate(
            $coverage,
            $timeframe,
            $this->window->months($timeframe, $input),
            $this->window->since($timeframe, $input)?->getTimestamp(),
        );

        return $gate['ready'] ? null : 'Graded on imperfect data: '.$gate['reason'];
    }

    /**
     * Start the coverage block, or join one already in flight that reaches at
     * least as far back. Locked so two requests cannot both create one.
     *
     * @param  ValidatedInput  $validated
     * @return array{ok: true, block_uuid: string, reused: bool}
     */
    public function ensure(array $validated): array
    {
        $symbolId = (int) $validated['exchange_symbol_id'];
        $timeframe = (string) $validated['timeframe'];
        $maxMonths = $this->window->months($timeframe, $validated);
        $gapLookbackTs = $this->window->since($timeframe, $validated)?->getTimestamp();

        return Cache::lock("backtest-coverage:{$symbolId}:{$timeframe}", 10)->block(5, function () use ($symbolId, $timeframe, $maxMonths, $gapLookbackTs): array {
            $existing = $this->findActiveCoverageStep($symbolId, $timeframe, $maxMonths, $gapLookbackTs);

            if ($existing !== null) {
                return ['ok' => true, 'block_uuid' => $existing->block_uuid, 'reused' => true];
            }

            $blockUuid = (string) Str::uuid();

            Step::create($this->coverageStepAttributes($symbolId, $timeframe, $maxMonths, $gapLookbackTs, $blockUuid));

            return ['ok' => true, 'block_uuid' => $blockUuid, 'reused' => false];
        });
    }

    /**
     * Block progress plus the readiness verdict, or null for an unknown block.
     *
     * @return array<string, mixed>|null
     */
    public function status(string $blockUuid): ?array
    {
        $orchestrator = $this->findCoverageOrchestrator($blockUuid);

        if ($orchestrator === null) {
            return null;
        }

        $children = $orchestrator->child_block_uuid === null
            ? collect()
            : Step::where('block_uuid', $orchestrator->child_block_uuid)->get();

        $state = $this->coverageState($orchestrator, class_basename($orchestrator->state), $children);

        return $this->coverageStatusPayload($state, $this->coverageProgress($orchestrator, $children));
    }

    private function findActiveCoverageStep(int $symbolId, string $timeframe, int $maxMonths, ?int $gapLookbackTs): ?Step
    {
        return Step::query()
            ->where('class', EnsureBacktestCandleCoverageStep::class)
            ->whereJsonContains('arguments->exchangeSymbolId', $symbolId)
            ->whereJsonContains('arguments->timeframe', $timeframe)
            ->whereNotIn('state', Step::terminalStepStates())
            ->latest('id')
            ->get()
            ->first(fn (Step $step): bool => $this->reachesBack($step, $maxMonths, $gapLookbackTs));
    }

    private function reachesBack(Step $step, int $maxMonths, ?int $gapLookbackTs): bool
    {
        $arguments = (array) $step->arguments;

        if ((int) ($arguments['maxMonths'] ?? BacktestWindow::DEFAULT_MONTHS) < $maxMonths) {
            return false;
        }

        $running = $arguments['gapLookbackTs'] ?? null;

        if ($gapLookbackTs === null) {
            return $running === null;
        }

        return $running !== null && (int) $running <= $gapLookbackTs;
    }

    /**
     * @return array<string, mixed>
     */
    private function coverageStepAttributes(
        int $symbolId,
        string $timeframe,
        int $maxMonths,
        ?int $gapLookbackTs,
        string $blockUuid,
    ): array {
        return [
            'block_uuid' => $blockUuid,
            'index' => 1,
            'class' => EnsureBacktestCandleCoverageStep::class,
            'queue' => 'indicators',
            'relatable_type' => (new ExchangeSymbol)->getMorphClass(),
            'relatable_id' => $symbolId,
            'arguments' => [
                'exchangeSymbolId' => $symbolId,
                'timeframe' => $timeframe,
                'maxMonths' => $maxMonths,
                'gapLookbackTs' => $gapLookbackTs,
            ],
        ];
    }

    private function findCoverageOrchestrator(string $blockUuid): ?Step
    {
        return Step::query()
            ->where('block_uuid', $blockUuid)
            ->where('class', EnsureBacktestCandleCoverageStep::class)
            ->first();
    }

    /**
     * @param  Collection<int, Step>  $children
     * @return array{verdict: array<string, mixed>|null, steps_done: int, steps_total: int}
     */
    private function coverageProgress(Step $orchestrator, Collection $children): array
    {
        return [
            'verdict' => $children->firstWhere('class', VerifyCoverageResultStep::class)?->response ?? $orchestrator->response,
            'steps_done' => $children->filter(fn (Step $step): bool => in_array(get_class($step->state), Step::terminalStepStates(), true))->count(),
            'steps_total' => $children->count(),
        ];
    }

    /**
     * @param  Collection<int, Step>  $children
     * @return array{state: string, error: string|null}
     */
    private function coverageState(Step $orchestrator, string $orchState, Collection $children): array
    {
        if ($orchState === 'Completed') {
            return ['state' => 'done', 'error' => null];
        }

        $failedChild = $children->first(fn (Step $step): bool => in_array(class_basename($step->state), self::FAILED_STATES, true));

        if (in_array($orchState, self::FAILED_STATES, true) || $failedChild !== null) {
            return ['state' => 'failed', 'error' => $orchestrator->error_message ?? $failedChild?->error_message];
        }

        return $this->pendingCoverageState($orchestrator, $orchState, $children);
    }

    /**
     * @param  Collection<int, Step>  $children
     * @return array{state: string, error: string|null}
     */
    private function pendingCoverageState(Step $orchestrator, string $orchState, Collection $children): array
    {
        $waiting = ['Pending', 'Dispatched'];
        $overdue = $orchestrator->created_at?->lt(now()->subMinutes(3)) === true;

        if ($orchestrator->child_block_uuid !== null) {
            $untouched = $children->every(fn (Step $step): bool => in_array(class_basename($step->state), $waiting, true));

            return ['state' => $untouched && $overdue ? 'daemon_slow' : 'fetching', 'error' => null];
        }

        if ($orchState === 'Running') {
            return ['state' => 'checking', 'error' => null];
        }

        if (in_array($orchState, $waiting, true) && $overdue) {
            return ['state' => 'daemon_slow', 'error' => null];
        }

        return ['state' => 'queued', 'error' => null];
    }

    /**
     * @param  array{state: string, error: string|null}  $state
     * @param  array{verdict: array<string, mixed>|null, steps_done: int, steps_total: int}  $progress
     * @return array<string, mixed>
     */
    private function coverageStatusPayload(array $state, array $progress): array
    {
        $verdict = $progress['verdict'];

        return [
            'ok' => true,
            'state' => $state['state'],
            'steps_done' => $progress['steps_done'],
            'steps_total' => $progress['steps_total'],
            'ready' => is_array($verdict) ? ($verdict['ready'] ?? null) : null,
            'coverage' => is_array($verdict) ? ($verdict['coverage'] ?? null) : null,
            'reason' => is_array($verdict) ? ($verdict['reason'] ?? null) : null,
            'error' => $state['error'],
        ];
    }
}
