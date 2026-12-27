<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\Backtesting\AiInsightsRequest;
use App\Http\Requests\System\Backtesting\CoverageStatusRequest;
use App\Http\Requests\System\Backtesting\EnsureCoverageRequest;
use App\Http\Requests\System\Backtesting\FetchCandlesRequest;
use App\Http\Requests\System\Backtesting\RunBacktestRequest;
use App\Http\Requests\System\Backtesting\SuggestAdjustmentRequest;
use App\Http\Requests\System\Backtesting\ToggleApprovalRequest;
use App\Http\Requests\System\Backtesting\VerifyCoverageRequest;
use App\Services\Backtesting\BacktestApprovalService;
use App\Services\Backtesting\BacktestCandleFetchService;
use App\Services\Backtesting\BacktestCoverageService;
use App\Services\Backtesting\BacktestEnvelope;
use App\Services\Backtesting\BacktestInsightsService;
use App\Services\Backtesting\BacktestPageConfig;
use App\Services\Backtesting\BacktestSimulationService;
use App\Services\Backtesting\BacktestTokenUniverse;
use App\Support\SafeErrorMessage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Kraite;
use Throwable;

/**
 * BacktrackingController
 *
 * Admin-only console for per-token ladder backtesting. Endpoint map:
 *
 *   POST fetch-candles       — manual three-tier pull (Vision → REST →
 *       TAAPI) into the `candles` table. Idempotent.
 *   POST verify-coverage     — coverage audit (earliest / latest / holes /
 *       contiguity) feeding the UI's coverage pill.
 *   POST ensure-coverage     — dispatcher-orchestrated coverage block on
 *       the worker fleet; GET coverage-status polls it to completion.
 *   POST run                 — BacktestSimulator with operator overrides;
 *       grades on whatever candles are present, attaches a coverage
 *       warning when the data is imperfect (advisory, not blocking).
 *   POST suggest-adjustment  — smart single-lever search for the 5–10
 *       stop-loss "adjust" band.
 *   POST toggle-approval     — the real-money gate: approve persists the
 *       tested config onto exchange_symbols and enables the token.
 *   POST ai-insights         — LLM read of a finished run. Advisory.
 *
 * The work lives in App\Services\Backtesting; this class only maps requests to
 * it and turns failures into the JSON the page reads.
 *
 * Results are ephemeral by design (no persistence this release). If we
 * want the per-customer selection UI later, we'll add a
 * token_backtest_reports table and persist the totals on each run.
 */
final class BacktrackingController extends Controller
{
    public function index(BacktestTokenUniverse $universe, BacktestPageConfig $page): View
    {
        $symbols = $universe->groups();
        $envelope = BacktestEnvelope::forView();

        return view('system.backtesting', [
            'symbols' => $symbols,
            'envelope' => $envelope,
            'btConfig' => $page->build($symbols, $this->pullDefaultsFromMainAccount(), $this->availableTimeframes(), $envelope),
        ]);
    }

    public function fetchCandles(FetchCandlesRequest $request, BacktestCandleFetchService $candles): JsonResponse
    {
        // Up to 48 monthly archives plus two live sources.
        set_time_limit(120);

        try {
            $payload = $candles->fetch($request->validated());

            return response()->json($payload, $payload['ok'] ? 200 : 422);
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    public function verifyCoverage(VerifyCoverageRequest $request, BacktestCoverageService $coverage): JsonResponse
    {
        $validated = $request->validated();

        try {
            return response()->json($coverage->verify((int) $validated['exchange_symbol_id'], (string) $validated['timeframe']));
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * Kick off the dispatcher-orchestrated candle-coverage ensure for a token +
     * timeframe and return its block_uuid so the UI can poll coverageStatus.
     */
    public function ensureCoverage(EnsureCoverageRequest $request, BacktestCoverageService $coverage): JsonResponse
    {
        return response()->json($coverage->ensure($request->validated()));
    }

    public function coverageStatus(CoverageStatusRequest $request, BacktestCoverageService $coverage): JsonResponse
    {
        $payload = $coverage->status((string) $request->validated('block_uuid'));

        return $payload === null
            ? response()->json(['ok' => false, 'error' => 'unknown coverage block'], 404)
            : response()->json($payload);
    }

    public function run(RunBacktestRequest $request, BacktestSimulationService $simulation): JsonResponse
    {
        set_time_limit(120);

        try {
            return response()->json($simulation->run($request->validated()));
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * Smart configuration adjustment for the "adjust" band. Advisory only —
     * nothing is persisted.
     */
    public function suggestAdjustment(SuggestAdjustmentRequest $request, BacktestSimulationService $simulation): JsonResponse
    {
        // Six full re-simulations; give the request room without hanging forever.
        set_time_limit(120);

        try {
            return response()->json($simulation->suggestAdjustment($request->validated()));
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * Approve or reject a backtested token. The core observer copies the
     * decision, and on approve the settings, to the token's other listings.
     */
    public function toggleApproval(ToggleApprovalRequest $request, BacktestApprovalService $approval): JsonResponse
    {
        try {
            return response()->json($approval->decide($request->validated(), $request->user()));
        } catch (Throwable $e) {
            Log::error('[Backtest approval] '.$e->getMessage(), ['exception' => $e::class]);

            return response()->json(['ok' => false, 'error' => SafeErrorMessage::from($e)], 500);
        }
    }

    /**
     * Interpret a backtest result via LLM. No config changes are applied.
     */
    public function aiInsights(AiInsightsRequest $request, BacktestInsightsService $insights): JsonResponse
    {
        // Response parsing can push past FPM's 128M default when the prompt
        // includes full regime buckets + failure rows. Lifted for this single
        // operator-triggered, throttled action only.
        ini_set('memory_limit', '512M');

        try {
            return response()->json($insights->insights($request->validated()));
        } catch (Throwable $e) {
            Log::error('[AI Insights] '.$e->getMessage(), [
                'exception' => $e::class,
                'trace' => mb_substr($e->getTraceAsString(), 0, 2000),
            ]);

            return response()->json([
                'ok' => false,
                'error' => SafeErrorMessage::from($e),
            ], 500);
        }
    }

    private function failure(Throwable $e): JsonResponse
    {
        Log::warning('[Backtest] '.$e->getMessage(), ['exception' => $e::class]);

        return response()->json(['ok' => false, 'error' => SafeErrorMessage::from($e)], 422);
    }

    /**
     * Pull form defaults from the main admin account (id=1). Gives the
     * UI sensible pre-fills so the user doesn't need to remember TP /
     * SL / leverage values.
     *
     * @return array<string, mixed>
     */
    private function pullDefaultsFromMainAccount(): array
    {
        $account = Account::find(1);

        return [
            'tp_percent' => (string) ($account?->profit_percentage ?? '0.36'),
            'sl_percent' => (string) ($account?->stop_market_initial_percentage ?? '2.50'),
        ];
    }

    /**
     * Union of every timeframe any enabled exchange supports. Single source of
     * truth lives in `kraite.timeframes` (global singleton — used to live
     * per-exchange on `api_systems.timeframes` until the 2026-04-24 move).
     * Sorted short-to-long for the UI select; falls back to every known
     * interval key when the singleton hasn't been populated yet.
     *
     * @return array<int, string>
     */
    private function availableTimeframes(): array
    {
        $raw = collect(Kraite::timeframes())
            ->filter(fn ($tf) => BacktestTimeframe::tryFrom((string) $tf) !== null)
            ->unique()
            ->sortBy(fn ($tf) => BacktestTimeframe::from((string) $tf)->seconds())
            ->values()
            ->all();

        return empty($raw) ? BacktestTimeframe::values() : $raw;
    }
}
