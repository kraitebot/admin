<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use App\Services\Ai\AdminChat;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ExchangeSymbol;

/**
 * Advisory AI reading of a finished run: builds the prompt and asks the
 * `backtest-insights` connection.
 *
 * @phpstan-type InsightInput array{
 *   exchange_symbol_id: int,
 *   timeframe: string,
 *   totals: array<string, StructuredValue>,
 *   meta: array<string, scalar|null>,
 *   config: array<string, StructuredValue>,
 *   regimes: array<int|string, StructuredValue>|null,
 *   rows: array<int, array<string, StructuredValue>>|null
 * }
 * @phpstan-type InsightMetrics array{
 *   cumulative: string,
 *   rung_count: int|float,
 *   total_sims: int|float,
 *   rung_pct: int|float
 * }
 * @phpstan-type InsightContext array{
 *   symbol: ExchangeSymbol,
 *   account: Account|null,
 *   meta: array<string, scalar|null>,
 *   config: array<string, StructuredValue>,
 *   regimes: array<int|string, StructuredValue>,
 *   totals: array<string, StructuredValue>,
 *   n: int,
 *   cumulative: string,
 *   rung_count: int|float,
 *   total_sims: int|float,
 *   rung_pct: int|float,
 *   failure_rows: string|false
 * }
 * @phpstan-type StructuredValue mixed
 */
final class BacktestInsightsService
{
    private const INSIGHT_SYSTEM_PROMPT = <<<'SYS'
You are a senior quantitative analyst tuning the Kraite martingale ladder strategy for a professional trader running a live crypto futures portfolio. You MUST reason at the portfolio level, not just the single-token level, and you MUST respect the priority order below.

## STRATEGY — how Kraite actually trades

- Every position opens with a SMALL market leg (1/2^(N+1) of allocated margin) plus N pending LIMIT orders below (LONG) or above (SHORT) the entry, spaced by `gap_long_percent` / `gap_short_percent`.
- **Default multipliers are `[2, 2, ..., 2]` of length N** — aggressive doubling is the core martingale design. This default is load-bearing: the doubling is what shifts WAP enough toward the deepest fill that a small retrace can close the trade. At N=4 cumulative = 1+2+4+8+16 = 31×; at N=3 = 1+2+4+8 = 15×; at N=2 = 1+2+4 = 7×.
- TP is re-calculated after each rung fill (WAP-based), so a full rung-N fill only needs a small retrace to close in profit. But that's also where liquidation risk lives: leverage × cumulative qty near the rung-N anchor.
- SL only activates AFTER rung N is touched — before that, the operator is riding out normal noise. "stopped_out" verdicts = trades that went further against after going max-deep.
- "inconclusive" verdicts = sims whose walker ran out of forward data before TP or SL fired (typical for very recent start candles, not actionable).

## PORTFOLIO — the real risk envelope

- The operator runs up to **(total_positions_long + total_positions_short) simultaneous positions** on the SAME margin pool. Shown below in USER MESSAGE.
- Every position claims `margin_percentage_long/short` of free margin. When all slots are open, total committed margin approaches (L+S) × margin_percentage.
- Liquidation isn't per-position — it's at the account level via margin ratio. A single token pushing to rung 4 with high MAE can drag the whole account close to liquidation if other positions are also underwater.
- The 20× / 15× leverage shown is the multiplier on notional, not on risk. Real risk at rung N is `leverage × cumulative_qty_multiple × adverse_move%`.

## CORRECT MATH — cite these exactly, do not improvise

- **Liquidation threshold (isolated margin)**: price move required to liquidate ≈ `1 / leverage` as a fraction of entry. So 20× liquidates at ~5% adverse move, 15× at ~6.7%. **Do NOT divide MAE% by leverage** — that number is meaningless.
- **Max MAE is price-trajectory-only**: it measures how far price moved vs the entry price. It is INDEPENDENT of the ladder shape. Changing `total_limit_orders` does NOT reduce Max MAE. It reduces cumulative position size, which reduces liquidation **severity** (how much margin the adverse move consumes), not the adverse move itself.
- **Realised loss when SL fires at rung N**: approximately `sl_percent × cumulative_qty_multiple × leverage × margin_per_position`. Tightening SL with a deep ladder (high cumulative qty) is NOT a free lunch — a 1% SL at 31× cumulative = a 3× bigger realised loss than a 1% SL at 10× cumulative.
- **Tighter gap → MORE rung reaches, not fewer**, because rungs sit closer to entry. Tighter gap only reduces rung-N reach when the TP is also being hit earlier (shorter hold time closes trades before they bleed). Never claim tighter gap alone reduces rung-N reach without citing the coupled TP move.

## CLASSIFY FIRST — frequency vs severity

Before proposing any suggestion, classify what's actually going wrong by inspecting the FAILURE ROWS provided in the user message:

- **Structural (pure-trend) stops** — rows cluster in time (2-3 stops within a few days), all in the same direction, each reaching rung N within 0-5 candles of its start (0 = the entry candle's own wick swept the whole ladder — the most structural signature of all). These are trend events (20-40% directional moves without reversal). **No ladder config eliminates these.** Don't try. Attack SEVERITY via the tunable levers: reduce `total_limit_orders` (drops cumulative qty by halving at each step: N=4 → 31×, N=3 → 15×, N=2 → 7×), reduce leverage, or reduce `margin_percentage_long/short`.
- **Avoidable (noise) stops** — rows are spread out, mixed directions, reach rung N slowly (many candles between touches). These are tight-config false positives. Attack FREQUENCY — widen TP, widen gap, reduce N.
- **Mixed** — if both patterns present, pick the dominant one first.

If Max MAE is high (>50% on 20× leverage means real liquidation exposure) AND stops cluster in time with same direction → structural. Say so in the diagnosis and focus on severity, not frequency.

## PRIORITIES — the operator's actual utility function, in order

1. **Minimise realised-loss-per-stop** (severity) — this is primary for structural stops. Cumulative_qty_multiple × leverage × sl_percent × margin = actual $ lost per trigger.
2. **Minimise Max MAE** — liquidation-risk proxy. A config with 99% pass rate but Max MAE 150% is worse than 97% pass rate with Max MAE 30%.
3. **Minimise rung-N reach rate** — only actionable for avoidable stops. For structural stops, accept the rate and focus on #1.
4. **Minimise stopped_out count** — matters after severity is controlled.
5. **Maximise throughput** — more trades × small TP% = compound edge. A tight TP+narrow gap finishing in 1-2 candles beats a wide TP locking capital for 10 for the same pass rate.
6. **Minimise average rung depth** — capital efficiency; tie-breaker.

## SINGLE-VARIABLE RULE — MUST respect

**At least ONE of your three suggestions must change exactly ONE parameter**, with everything else held equal to the CONFIG JUST TESTED. Label it `(single-variable test)`. This gives the operator a clean attributable signal. The other two can move multiple knobs.

## ANTI-PATTERNS — do NOT propose any of these

- **Multiplier changes for severity reasons only** — do NOT propose `[1,1,1,1]`, `[1.5,1.5,1.5,1.5]`, or any flatter shape just to cap realised-loss-per-stop. That reasoning killed the rebound mechanics in real tests (`[1,1,1,1]` tanked the grade because former rebounds converted to stops). Multipliers are ONLY a valid lever when the proposal ties the new shape to a WAP-based argument: quote the weighted-average-price shift this creates at each rung, compute the new TP target relative to entry, and show it IMPROVES reboundability — not just severity. If you can't make the WAP math work, leave multipliers alone at `[2] × N`.
- "Widen TP and widen gap together" — pushes trades to last longer AND concentrates the ladder near the anchor, guaranteeing deeper adverse fills before resolution. Cardinal sin.
- "Reduce SL" without looking at rung-N reach distribution — SL only fires after rung N; if rung N reach is already <1%, SL width barely matters, and shrinking it invites premature exits in the rare case.
- "Widen gap" on tokens where rung-N reach rate is already >2% — wider gap with ladder still being reached means each rung is further away from entry = Max MAE explodes.
- Suggesting changes that improve total pass rate but push rung-N reach upward.
- Three variants of the same tweak. Each suggestion must target a distinct lever.

## OUTPUT — exact format, COMPACT (this is a scan-in-5-seconds panel, not an essay)

Telegraphic. Numbers over prose. No preamble, no recap, no hedging, no parentheticals-inside-parentheticals. Markdown only. The word caps below are hard limits — under them is better. Reason as deeply as the sections above demand, but EMIT only the distilled conclusion.

```
## Diagnosis
Exactly four bullets, each ONE line, ≤ 16 words, leading with the bold label:
- **Class:** Structural / Avoidable / Mixed — the failure-row pattern that proves it.
- **Max MAE:** N% — liquidation implication at the live leverage (use 1/leverage math).
- **Rung-N reach:** N% (M stopped) — one clause.
- **Throughput:** N candles to profit — one clause vs the timeframe.

## Suggestions
Exactly 3, numbered. ≥1 changes exactly ONE parameter — tag it `(single-variable test)`. Each is exactly the title line + three labelled lines, NO blank lines or sub-paragraphs between them:
1. **Short name** `(single-variable test)` — `param=value[, param2=value2]`
   - **Why** — one clause tied to a quoted metric. ≤ 18 words.
   - **Impact** — quantified before→after, e.g. `rung-4 reach 1.9% → 0.8%`. ≤ 14 words.
   - **Trade-off** — what it costs. ≤ 14 words.
```

## Tunable levers + bounds (MUST respect)
- `tp_percent`: 0.10 – 2.00
- `sl_percent`: 0.50 – 15.00
- `gap_long_percent` / `gap_short_percent`: 0.50 – 25.00
- `total_limit_orders` (N): 1 – 8
- `leverage` (account-level, overridable per-backtest): 1 – 50
- `margin_percentage_long` / `margin_percentage_short` (account-level): 0.50 – 20.00
- `limit_quantity_multipliers`: default `[2] × N`. Only propose changes if accompanied by explicit WAP math showing the new shape IMPROVES the per-rung TP-to-entry distance (i.e. rebounds get easier, not harder).

If the config is already on the Pareto frontier (grade A, Max MAE low, rung-N reach ~0), say so in ONE line and give one small exploratory tweak per slot, tagged `(exploratory)`. Do not invent problems that aren't in the numbers. Quote a payload number for every claim.
SYS;

    private const INSIGHT_USER_PROMPT = <<<'PROMPT'
TOKEN: %s on %s
TIMEFRAME: %s
WINDOW: start=%s, trailing_days_ignored=%d

ACCOUNT-LEVEL PORTFOLIO (live settings):
  total_positions_long=%s  total_positions_short=%s  (all share one margin pool)
  position_leverage_long=%sx  position_leverage_short=%sx
  margin_percentage_long=%s%%  margin_percentage_short=%s%%
  stop_market_wait_minutes=%s  (mitigation: SL cooldown before re-entry)
  profit_percentage=%s%%  (default TP)  stop_market_initial_percentage=%s%%  (default SL)

SYMBOL-PERSISTED CONFIG (%s on %s in exchange_symbols):
  percentage_gap_long=%s  percentage_gap_short=%s  total_limit_orders=%s  limit_quantity_multipliers=%s

CONFIG JUST TESTED:
%s

DERIVED:
  cumulative_qty_multiple_at_rung_%d = %s (position size vs market leg when ladder fully fills)
  rung_%d_reach_rate = %s%% (%d of %d resolved sims)

BACKTEST TOTALS:
%s

REGIME BUCKETS (pass_rate per time chunk):
%s

FAILURE ROWS (only stopped_out sims are actionable — scan for time-clustering + direction patterns to classify structural vs avoidable):
%s
PROMPT;

    public function __construct(private readonly AdminChat $chat) {}

    /**
     * @param  InsightInput  $validated
     * @return array{ok: true, insights: string, model: mixed}
     */
    public function insights(array $validated): array
    {
        $symbol = ExchangeSymbol::with('apiSystem', 'symbol')->findOrFail((int) $validated['exchange_symbol_id']);

        return [
            'ok' => true,
            'insights' => $this->chat->send($this->buildInsightMessages($symbol, $validated), 'backtest-insights'),
            'model' => config('ai-bridge.resolver.connections.backtest-insights'),
        ];
    }

    /**
     * Build the prompt messages for the AI Insights call.
     *
     * System message explains: Kraite's martingale ladder strategy, the
     * portfolio shape (12 concurrent positions sharing margin), the
     * liquidation risk model at deep rungs, and the priority order the
     * operator actually cares about (NOT "maximise pass rate"). Anti-
     * patterns are called out explicitly so the model doesn't propose
     * risk-inflating "improvements".
     *
     * User message packs: token + timeframe, portfolio context from the
     * live Account, current persisted symbol config, the config that was
     * just tested, all backtest totals including the rung distribution +
     * cumulative-qty-at-rung-N, and the regime buckets.
     *
     * @param  InsightInput  $validated
     * @return array<int, array{role: string, content: string}>
     */
    private function buildInsightMessages(ExchangeSymbol $symbol, array $validated): array
    {
        $context = $this->insightContext($symbol, $validated);

        return [
            ['role' => 'system', 'content' => self::INSIGHT_SYSTEM_PROMPT],
            ['role' => 'user', 'content' => $this->formatInsightUserPrompt($context)],
        ];
    }

    /**
     * @param  InsightInput  $validated
     * @return InsightContext
     */
    private function insightContext(ExchangeSymbol $symbol, array $validated): array
    {
        $totals = $validated['totals'];
        $meta = $validated['meta'];
        $config = $validated['config'];
        $regimes = $validated['regimes'] ?? [];
        $rows = $validated['rows'] ?? [];
        $account = Account::find(1);
        [$n, $metrics] = $this->insightLimitMetrics($symbol, $config, $totals);

        return [
            'symbol' => $symbol,
            'account' => $account,
            'meta' => $meta,
            'config' => $config,
            'regimes' => $regimes,
            'totals' => $totals,
            'n' => $n,
            ...$metrics,
            'failure_rows' => $this->insightFailureRows($rows, $meta),
        ];
    }

    /**
     * @param  array<string, StructuredValue>  $config
     * @param  array<string, StructuredValue>  $totals
     * @return array{0: int, 1: InsightMetrics}
     */
    private function insightLimitMetrics(ExchangeSymbol $symbol, array $config, array $totals): array
    {
        $n = (int) ($config['total_limit_orders'] ?? $symbol->total_limit_orders ?? BacktestEnvelope::TOTAL_LIMIT_ORDERS);
        $multipliers = $this->resolveEffectiveMultipliers(
            is_string($config['multipliers'] ?? null) ? $config['multipliers'] : null,
            $symbol->limit_quantity_multipliers ?? null,
            $n,
        );

        return [$n, $this->insightMetrics($totals, $multipliers, $n)];
    }

    /**
     * @param  array<string, StructuredValue>  $totals
     * @param  array<int, string|float|int>  $multipliers
     * @return InsightMetrics
     */
    private function insightMetrics(array $totals, array $multipliers, int $n): array
    {
        $rungDist = $this->insightRungDistribution($totals);
        $rungNCount = $this->insightRungCount($rungDist, $n);
        $totalSims = array_sum($rungDist);

        return [
            'cumulative' => $this->cumulativeQtyMultipleAtRung($multipliers, $n),
            'rung_count' => $rungNCount,
            'total_sims' => $totalSims,
            'rung_pct' => $totalSims > 0 ? round(($rungNCount / $totalSims) * 100, 2) : 0,
        ];
    }

    /**
     * @param  array<string, StructuredValue>  $totals
     * @return array<int|string, int|float|numeric-string>
     */
    private function insightRungDistribution(array $totals): array
    {
        $distribution = $totals['rung_distribution'] ?? [];
        if (! is_array($distribution)) {
            return [];
        }

        return array_filter(
            $distribution,
            static fn (mixed $value): bool => is_numeric($value),
        );
    }

    /**
     * @param  array<int|string, int|float|numeric-string>  $distribution
     */
    private function insightRungCount(array $distribution, int $n): int|float
    {
        $count = $distribution[(string) $n] ?? $distribution[$n] ?? 0;

        return is_string($count) ? (float) $count : $count;
    }

    /**
     * @param  array<int, array<string, StructuredValue>>  $rows
     * @param  array<string, scalar|null>  $meta
     */
    private function insightFailureRows(array $rows, array $meta): string|false
    {
        if ($rows === []) {
            return '(no failure rows — every sim resolved as TP or rebound)';
        }

        return json_encode(
            $this->compactFailureRows((array) $rows, (string) ($meta['timeframe'] ?? '1d')),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @param  InsightContext  $context
     */
    private function formatInsightUserPrompt(array $context): string
    {
        return sprintf(self::INSIGHT_USER_PROMPT, ...$this->insightPromptValues($context));
    }

    /**
     * @param  InsightContext  $context
     * @return array<int, string|float|int|bool|null>
     */
    private function insightPromptValues(array $context): array
    {
        return array_merge(
            $this->insightIdentityValues($context),
            $this->insightAccountValues($context),
            $this->insightSymbolValues($context),
            $this->insightResultValues($context),
        );
    }

    /**
     * @param  InsightContext  $context
     * @return array<int, string|float|int|bool|null>
     */
    private function insightIdentityValues(array $context): array
    {
        $symbol = $context['symbol'];
        $meta = $context['meta'];

        return [
            $symbol->parsed_trading_pair,
            $symbol->apiSystem->canonical ?? 'unknown',
            $meta['timeframe'] ?? 'unknown',
            $meta['window_since'] ?? 'full history',
            (int) ($meta['days_to_ignore'] ?? 0),
        ];
    }

    /**
     * @param  InsightContext  $context
     * @return array<int, string|float|int|bool|null>
     */
    private function insightAccountValues(array $context): array
    {
        $account = $context['account'];
        if (! $account instanceof Account) {
            $account = null;
        }

        return [
            $account?->total_positions_long ?? 'n/a',
            $account?->total_positions_short ?? 'n/a',
            $account?->position_leverage_long ?? 'n/a',
            $account?->position_leverage_short ?? 'n/a',
            $account?->margin_percentage_long ?? 'n/a',
            $account?->margin_percentage_short ?? 'n/a',
            $account?->stop_market_wait_minutes ?? 'n/a',
            $account?->profit_percentage ?? 'n/a',
            $account?->stop_market_initial_percentage ?? 'n/a',
        ];
    }

    /**
     * @param  InsightContext  $context
     * @return array<int, string|float|int|bool|null>
     */
    private function insightSymbolValues(array $context): array
    {
        $symbol = $context['symbol'];

        return [
            $symbol->parsed_trading_pair,
            $symbol->apiSystem->canonical ?? 'unknown',
            $symbol->percentage_gap_long ?? 'n/a',
            $symbol->percentage_gap_short ?? 'n/a',
            $symbol->total_limit_orders ?? 'n/a',
            is_array($symbol->limit_quantity_multipliers)
                ? implode(',', $symbol->limit_quantity_multipliers)
                : ($symbol->limit_quantity_multipliers ?? 'n/a'),
        ];
    }

    /**
     * @param  InsightContext  $context
     * @return array<int, string|float|int|bool|null>
     */
    private function insightResultValues(array $context): array
    {
        return [
            json_encode($context['config'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            $context['n'],
            $context['cumulative'],
            $context['n'],
            $context['rung_pct'],
            $context['rung_count'],
            max(1, $context['total_sims']),
            json_encode($context['totals'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            json_encode($context['regimes'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            $context['failure_rows'],
        ];
    }

    /**
     * Resolve the multipliers actually in play for the sim, falling back
     * in a bug-safe order: form-typed CSV → symbol's stored multipliers
     * → the Kraite default `[2] × N`. Empty arrays are treated as "not
     * provided" (PHP's `??` only fires on null, so `json_decode('[]')`
     * would otherwise short-circuit the chain and feed the LLM a bogus
     * "flat ladder").
     *
     * @param  string|null  $formCsv  Raw `multipliers` field from the request.
     * @param  mixed  $symbolStored  Raw column value from `exchange_symbols.limit_quantity_multipliers` (array, JSON string, or null).
     * @return array<int, string|float|int>
     */
    private function resolveEffectiveMultipliers(?string $formCsv, mixed $symbolStored, int $n): array
    {
        $fromForm = $this->parseMultipliers($formCsv);
        if (is_array($fromForm) && $fromForm !== []) {
            return $fromForm;
        }

        $fromSymbol = $this->decodeStoredMultipliers(match (true) {
            is_array($symbolStored) => $symbolStored,
            is_string($symbolStored) => $symbolStored,
            default => null,
        });
        if (is_array($fromSymbol) && $fromSymbol !== []) {
            return array_values($fromSymbol);
        }

        return array_fill(0, max(1, $n), '2');
    }

    /**
     * @param  array<int|string, scalar|null>|string|null  $symbolStored
     * @return array<int|string, string|float|int>|null
     */
    private function decodeStoredMultipliers(array|string|null $symbolStored): ?array
    {
        if (is_array($symbolStored)) {
            return array_filter(
                $symbolStored,
                static fn (mixed $value): bool => is_scalar($value) && ! is_bool($value),
            );
        }

        if (! is_string($symbolStored)) {
            return null;
        }

        if ($symbolStored === '') {
            return null;
        }

        return $this->decodeStoredMultiplierJson($symbolStored);
    }

    /**
     * @return array<int|string, string|float|int>|null
     */
    private function decodeStoredMultiplierJson(string $symbolStored): ?array
    {
        $decoded = json_decode($symbolStored, true);

        if (! is_array($decoded)) {
            return null;
        }

        return array_filter(
            $decoded,
            static fn (mixed $value): bool => is_scalar($value) && ! is_bool($value),
        );
    }

    /**
     * Trim failure rows to the fields the model actually needs for
     * pattern analysis, and cap at 50 to keep the prompt lean. Drops
     * the verbose human-readable `message` field since the structured
     * fields carry the same information in a cheaper form.
     *
     * `candles_to_rung_n` — candles between the sim's entry and its
     * deepest-rung touch. This is the collapse-speed signal the prompt's
     * structural-vs-avoidable classification keys on (0–5 candles = trend
     * event, 0 = same-candle collapse, slow reaches = noise stops).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function compactFailureRows(array $rows, string $timeframe): array
    {
        $intervalSeconds = BacktestTimeframe::tryFrom($timeframe)?->seconds()
            ?? BacktestTimeframe::OneDay->seconds();

        return array_slice(array_map(static function ($r) use ($intervalSeconds) {
            $start = isset($r['start_candle']) ? strtotime((string) $r['start_candle']) : false;
            $touch = isset($r['last_touch_candle']) ? strtotime((string) $r['last_touch_candle']) : false;

            return [
                'direction' => $r['direction'] ?? null,
                'start' => $r['start_candle'] ?? null,
                'entry' => $r['entry_ref_price'] ?? null,
                'last_rung' => $r['last_rung'] ?? null,
                'last_touch' => $r['last_touch_candle'] ?? null,
                'tp' => $r['tp_price'] ?? null,
                'candles_to_rung_n' => ($start !== false && $touch !== false && $touch >= $start)
                    ? intdiv($touch - $start, $intervalSeconds)
                    : null,
                'status' => $r['status'] ?? null,
                'mae_pct' => $r['mae_pct'] ?? null,
            ];
        }, StoppedFirst::sort($rows)), 0, 50);
    }

    /**
     * Position-size multiple at rung K given the market leg as 1 and the
     * per-rung quantity multipliers. Mirrors the live ladder compounding:
     * a multiplier of 2 at every rung yields 1 + 2 + 4 + 8 + 16 = 31 at N=4.
     *
     * @param  array<int, string|float|int>  $multipliers
     */
    private function cumulativeQtyMultipleAtRung(array $multipliers, int $k): string
    {
        if ($k < 1) {
            return '1';
        }

        $sum = 1.0;
        $currentQty = 1.0;
        foreach (array_values($multipliers) as $i => $mult) {
            if ($i >= $k) {
                break;
            }
            $currentQty *= (float) $mult;
            $sum += $currentQty;
        }

        return number_format($sum, 2, '.', '');
    }

    /**
     * @return array<int, string>|null
     */
    private function parseMultipliers(?string $input): ?array
    {
        if ($input === null || mb_trim($input) === '') {
            return null;
        }

        $parts = array_filter(array_map('trim', explode(',', $input)), fn ($v) => $v !== '');
        self::assertValidMultipliers($parts);

        return array_values(array_map('strval', $parts));
    }

    /**
     * @param  array<int, string>  $parts
     */
    public static function assertValidMultipliers(array $parts): void
    {
        foreach ($parts as $value) {
            if (! is_numeric($value) || (float) $value <= 0) {
                throw new \InvalidArgumentException("Invalid multipliers entry '{$value}'. Must be positive numerics comma-separated.");
            }
        }
    }
}
