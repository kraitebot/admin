<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;

/**
 * Sysadmin fleet-wide position picture — general level.
 *
 * Collapsed: one row per account CURRENTLY HOLDING open positions (idle /
 * paused / deactivated accounts don't appear): owner + exchange, position
 * count, margin ratio (liquidation proximity), unrealised PnL, and a
 * roll-up dot coloured by the account's WORST position so danger shows
 * without expanding.
 *
 * Expanded: Shorts / Longs tabs, one general-level row per position:
 * token, rungs filled, alpha path %, position PnL. Alpha-path bands are
 * Bruno's triage line: green ≤ 50, yellow 50–85, red ≥ 85.
 *
 * Deep per-position analysis is deliberately out of scope (v2 topic).
 */
final class PositionsController extends Controller
{
    /** Statuses that make a position "open" for this page. */
    private const OPEN_FLAG = 1;

    public function index(): View
    {
        // Null, never an empty list, when the book could not be read.
        return view('system.positions', [
            'positions' => [
                'accounts' => rescue(fn () => $this->accountRows(), null),
            ],
        ]);
    }

    /**
     * A failed read answers with an error, so the page keeps its last good
     * list instead of showing an empty book.
     */
    public function data(): JsonResponse
    {
        return response()->json([
            'accounts' => $this->accountRows(),
        ]);
    }

    /**
     * Expanded payload for one account: its open positions split into
     * longs / shorts, general-picture columns only.
     */
    public function positions(Account $account): JsonResponse
    {
        $rows = $this->positionRows((int) $account->id);

        return response()->json([
            'longs' => array_values(array_filter($rows, fn (array $r): bool => $r['direction'] === 'LONG')),
            'shorts' => array_values(array_filter($rows, fn (array $r): bool => $r['direction'] === 'SHORT')),
        ]);
    }

    // ------------------------------------------------------------------
    // Collapsed account rows
    // ------------------------------------------------------------------

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accountRows(): array
    {
        $positions = $this->openPositions();

        if ($positions->isEmpty()) {
            return [];
        }

        $byAccount = $positions->groupBy('account_id');
        $accountIds = $byAccount->keys()->all();

        $accounts = $this->accountMetadata($accountIds);

        // Freshest exchange-reported account state we hold — one row per
        // account. Margin ratio the Binance way: maintenance margin over
        // margin balance; 100% = liquidation.
        $balances = $this->latestAccountBalances($accountIds);

        $rows = [];
        foreach ($byAccount as $accountId => $accountPositions) {
            $meta = $accounts->get($accountId);
            if ($meta === null) {
                continue;
            }

            $rows[] = $this->accountSummaryRow((int) $accountId, $accountPositions, $meta, $balances->get($accountId));
        }

        // Worst first: deepest roll-up, then closest to liquidation.
        usort($rows, static fn (array $a, array $b): int => [$b['worst_alpha_pct'], $b['margin_ratio'] ?? 0]
            <=> [$a['worst_alpha_pct'], $a['margin_ratio'] ?? 0]);

        return $rows;
    }

    /**
     * @param  Collection<int, Position>  $accountPositions
     * @return array<string, mixed>
     */
    private function accountSummaryRow(int $accountId, Collection $accountPositions, \stdClass $meta, ?\stdClass $balance): array
    {
        $marginRatio = $this->accountMarginRatio($accountPositions, $balance);
        $worstAlpha = (float) $accountPositions->max(fn (Position $position): float => $this->alphaPct($position));

        return [
            'id' => $accountId,
            'owner' => $meta->owner,
            'exchange' => $meta->exchange,
            'positions' => $accountPositions->count(),
            'margin_ratio' => $marginRatio,
            'pnl' => $balance !== null ? round((float) $balance->total_unrealized_profit, 2) : null,
            'pnl_age_seconds' => $this->snapshotAge($balance),
            'worst_alpha_pct' => round($worstAlpha, 1),
            'band' => $this->band($worstAlpha),
        ];
    }

    /** Both stamps come from the database, so no application timezone is involved. */
    private function snapshotAge(?\stdClass $balance): ?int
    {
        if ($balance?->created_at === null) {
            return null;
        }

        return max(0, CarbonImmutable::parse($balance->db_now)->getTimestamp() - CarbonImmutable::parse($balance->created_at)->getTimestamp());
    }

    /** @param Collection<int, Position> $accountPositions */
    private function accountMarginRatio(Collection $accountPositions, ?\stdClass $balance): ?float
    {
        $marginBalance = (float) ($balance->total_margin_balance ?? 0);
        $maintenance = (float) ($balance->total_maintenance_margin ?? 0);
        if ($maintenance <= 0.0) {
            $maintenance = (float) $accountPositions->sum(
                fn (Position $position): float => $this->estimatedMaintenanceMargin($position)
            );
        }

        return $marginBalance > 0.0 && $maintenance > 0.0
            ? round(($maintenance / $marginBalance) * 100, 2)
            : null;
    }

    /**
     * @param  array<int, int>  $accountIds
     * @return Collection<int, \stdClass>
     */
    private function accountMetadata(array $accountIds): Collection
    {
        return Account::query()->toBase()
            ->join('users', 'users.id', '=', 'accounts.user_id')
            ->join('api_systems', 'api_systems.id', '=', 'accounts.api_system_id')
            ->whereIn('accounts.id', $accountIds)
            ->get(['accounts.id', 'users.name as owner', 'api_systems.name as exchange'])
            ->keyBy('id');
    }

    /**
     * @param  array<int, int>  $accountIds
     * @return Collection<int, \stdClass>
     */
    private function latestAccountBalances(array $accountIds): Collection
    {
        return DB::table('account_balance_history as abh')
            ->whereIn('abh.account_id', $accountIds)
            ->whereIn('abh.id', function ($query) use ($accountIds): void {
                $query->selectRaw('MAX(id)')
                    ->from('account_balance_history')
                    ->whereIn('account_id', $accountIds)
                    ->groupBy('account_id');
            })
            ->get(['abh.account_id', 'abh.total_maintenance_margin', 'abh.total_margin_balance', 'abh.total_unrealized_profit', 'abh.created_at', DB::raw('CURRENT_TIMESTAMP as db_now')])
            ->keyBy('account_id');
    }

    // ------------------------------------------------------------------
    // Expanded position rows
    // ------------------------------------------------------------------

    /**
     * @return array<int, array<string, mixed>>
     */
    private function positionRows(int $accountId): array
    {
        return $this->openPositions($accountId)
            ->map(fn (Position $p): array => $this->positionRow($p))
            ->all();
    }

    // ------------------------------------------------------------------
    // Shared queries + math — the ENGINE'S OWN getters (Bruno's call:
    // same Position methods as every other surface, zero drift).
    // ------------------------------------------------------------------

    /**
     * Open positions as real models so rows read the canonical getters:
     * unrealizedPnl(), alphaPathPercent(), nextPendingLimitOrderPrice().
     * Those getters query orders and candles per position; only the engine
     * package can make them read loaded relations instead.
     *
     * @return Collection<int, Position>
     */
    private function openPositions(?int $accountId = null): Collection
    {
        return Position::query()
            ->where('is_open', self::OPEN_FLAG)
            ->when($accountId !== null, fn ($q) => $q->where('account_id', $accountId))
            ->with(['exchangeSymbol.priceRow', 'orders'])
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function positionRow(Position $p): array
    {
        $alpha = $this->alphaPct($p);
        $limits = $p->orders->where('type', 'LIMIT')->whereNotNull('exchange_order_id');

        return [
            'id' => (int) $p->id,
            'symbol' => $p->parsed_trading_pair ?: ($p->exchangeSymbol?->token ?? '?'),
            'direction' => $p->direction,
            'rungs_filled' => $limits->where('status', 'FILLED')->count(),
            'rungs_total' => (int) $p->total_limit_orders,
            'alpha_pct' => round($alpha, 1),
            'alpha_limit_pct' => $this->alphaLimitPct($p),
            'band' => $this->band($alpha),
            'pnl' => $this->pnl($p),
            // Outside the ladder: a position without rungs still has a price.
            'mark_price' => $this->floatOrNull($p->exchangeSymbol?->mark_price),
            'opened_at' => optional($p->created_at)->format('Y-m-d H:i:s'),
            'ladder' => $this->ladder($p, $alpha),
        ];
    }

    /**
     * The ladder drawing: TP anchors the corridor at 0%, the deepest live
     * rung at 100%, every rung tick and the live price marker placed at
     * their proportional positions — the same corridor scale as alpha
     * path, so the price marker sits exactly at the alpha-path percent.
     *
     * @return array<string, mixed>|null
     */
    private function ladder(Position $p, float $alphaPct): ?array
    {
        $tp = $this->floatOrNull($p->first_profit_price);
        $mark = $this->floatOrNull($p->exchangeSymbol?->mark_price);

        // Live rungs in ladder order (quantity ascending — martingale
        // doubles each rung), same liveness rule as the engine's
        // lastLimitOrder(): placed on the exchange, not terminal.
        $rungs = $this->liveRungs($p);

        $deepest = $this->floatOrNull($rungs->last()?->price);

        if ($this->invalidLadder($tp, $deepest)) {
            return null;
        }

        $span = $deepest - $tp;
        $pct = fn (float $price): float => round(max(0.0, min(1.0, ($price - $tp) / $span)) * 100, 1);

        // Live TP — the position's CURRENT profit order (same liveness rule
        // as the engine's profitOrder(), read off the eager-loaded orders).
        // Starts equal to first_profit_price; each WAP recalculation after a
        // rung fills moves it deeper into the corridor.
        $liveTp = $this->liveTpPrice($p);

        return [
            'tp_price' => $tp,
            'deepest_price' => $deepest,
            'mark_price' => $mark,
            'live_tp_price' => $liveTp,
            'live_tp_pct' => $liveTp !== null ? $pct($liveTp) : null,
            'price_pct' => round($alphaPct, 1),
            'rungs' => $this->ladderRungRows($rungs, $pct),
        ];
    }

    /**
     * @param  Collection<int, Order>  $rungs
     * @param  callable(float): float  $percentage
     * @return array<int, array{n: int, price: float, pct: float, filled: bool}>
     */
    private function ladderRungRows(Collection $rungs, callable $percentage): array
    {
        return $rungs->map(fn ($order, int $index): array => [
            'n' => $index + 1,
            'price' => (float) $order->price,
            'pct' => $percentage((float) $order->price),
            'filled' => $order->status === 'FILLED',
        ])->all();
    }

    /** @return Collection<int, mixed> */
    private function liveRungs(Position $p): Collection
    {
        return $p->orders
            ->where('type', 'LIMIT')
            ->whereNotNull('exchange_order_id')
            ->whereIn('status', ['NEW', 'PARTIALLY_FILLED', 'FILLED'])
            ->sortBy(fn ($order) => (float) $order->quantity)
            ->values();
    }

    private function liveTpPrice(Position $p): ?float
    {
        $price = $p->orders
            ->whereIn('type', ['PROFIT-LIMIT', 'PROFIT-MARKET'])
            ->whereNotIn('status', ['CANCELLED', 'EXPIRED', 'REJECTED'])
            ->sortByDesc('id')
            ->first()?->price;

        return $price !== null ? (float) $price : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return $value !== null ? (float) $value : null;
    }

    private function invalidLadder(?float $tp, ?float $deepest): bool
    {
        return $tp === null || $deepest === null || $tp === $deepest;
    }

    /**
     * Alpha path % via the engine's own getter. Its price source is the
     * 5m candle close (null when stale — pheme holds no fresh candles),
     * so when the engine reads no price we fall back to the SAME corridor
     * math on the live mark price rather than showing a dead 0.
     */
    private function alphaPct(Position $p): float
    {
        try {
            if ($p->exchangeSymbol?->current_price !== null) {
                return (float) $p->alphaPathPercent();
            }
        } catch (\Throwable) {
            // candles table absent (dev suite) — fall through to mark math
        }

        return $this->fallbackAlphaPct($p);
    }

    private function fallbackAlphaPct(Position $p): float
    {
        $start = $this->floatOrNull($p->first_profit_price);
        $end = $this->lastLimitPrice($p);
        $current = $this->floatOrNull($p->exchangeSymbol?->mark_price);

        if ($this->invalidAlphaCorridor($start, $end, $current)) {
            return 0.0;
        }

        $fraction = ($start - $current) / ($start - $end);

        return max(0.0, min(1.0, $fraction)) * 100;
    }

    private function lastLimitPrice(Position $p): ?float
    {
        try {
            return $this->floatOrNull($p->lastLimitOrder()?->price);
        } catch (\Throwable) {
            return null;
        }
    }

    private function invalidAlphaCorridor(?float $start, ?float $end, ?float $current): bool
    {
        return $start === null || $end === null || $current === null || $start === $end;
    }

    /**
     * Alpha limit % — distance price still has to travel to fill the NEXT
     * pending rung (engine's qty-ascending pending getter), as a percent
     * of the current mark. 0 when price already sits at/past the rung.
     */
    private function alphaLimitPct(Position $p): ?float
    {
        try {
            $next = $p->nextPendingLimitOrderPrice();
        } catch (\Throwable) {
            return null;
        }
        $mark = $p->exchangeSymbol?->mark_price;

        if ($this->missingAlphaLimitPrice($next, $mark)) {
            return null;
        }

        $distance = $p->direction === 'LONG'
            ? ((float) $mark - (float) $next) / (float) $mark
            : ((float) $next - (float) $mark) / (float) $mark;

        return round(max(0.0, $distance) * 100, 1);
    }

    private function missingAlphaLimitPrice(mixed $next, mixed $mark): bool
    {
        return $next === null || $mark === null || (float) $mark === 0.0;
    }

    /**
     * Per-position maintenance margin from the symbol's stored leverage
     * brackets: mark notional × the matching bracket's maintenance rate,
     * minus the bracket's cumulative deduction — exactly how the exchange
     * computes it. 0 when mark or brackets are missing (the position then
     * simply doesn't contribute to the estimate).
     */
    private function estimatedMaintenanceMargin(Position $p): float
    {
        $mark = $p->exchangeSymbol?->mark_price;
        $brackets = $p->exchangeSymbol?->leverage_brackets ?? [];

        if ($this->cannotEstimateMaintenance($mark, $brackets)) {
            return 0.0;
        }

        $notional = abs((float) $p->quantity) * (float) $mark;

        foreach ($brackets as $bracket) {
            if (($bracket['maintMarginRatio'] ?? null) === null) {
                continue;
            }

            if ($this->notionalWithinBracket($notional, $bracket)) {
                return max(0.0, $notional * (float) $bracket['maintMarginRatio'] - (float) ($bracket['cum'] ?? 0));
            }
        }

        return 0.0;
    }

    /** @param array<int, array<string, mixed>> $brackets */
    private function cannotEstimateMaintenance(mixed $mark, array $brackets): bool
    {
        return $mark === null || $brackets === [];
    }

    /** @param array<string, mixed> $bracket */
    private function notionalWithinBracket(float $notional, array $bracket): bool
    {
        $floor = (float) ($bracket['notionalFloor'] ?? 0);
        $cap = $bracket['notionalCap'] ?? null;

        return $notional >= $floor && ($cap === null || $notional < (float) $cap);
    }

    /**
     * Bruno's triage bands: green <= 50 - yellow 50-85 - red >= 85.
     */
    private function band(float $alphaPct): string
    {
        return match (true) {
            $alphaPct >= 85.0 => 'red',
            $alphaPct > 50.0 => 'yellow',
            default => 'green',
        };
    }

    /**
     * The engine's unrealizedPnl(): live mark vs the cost-weighted average
     * entry across every filled order — identical numbers to the trader
     * surfaces. Null (rendered as em-dash) before the first fill lands.
     */
    private function pnl(Position $p): ?float
    {
        try {
            $value = $p->unrealizedPnl();
        } catch (\Throwable) {
            return null;
        }

        return $value !== null && is_numeric($value) ? round((float) $value, 2) : null;
    }
}
