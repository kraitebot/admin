<?php

declare(strict_types=1);

namespace App\Services\Positions;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Position;

/** Rows and detail panels of the server-rendered Positions page. */
final class PositionsPageBuilder
{
    private const CLOSED_WINDOW_HOURS = 48;

    public function __construct(private readonly PositionFigures $figures) {}

    /**
     * Resolve a per-exchange logo to a self-hosted asset path. Avoids
     * leaning on api_systems.logo_url, which points at the exchange's
     * own favicon — a 16×16 .ico that scales to a fuzzy mess in the
     * 48×48 chip and would force a CSP whitelist for each exchange host.
     * The local PNGs (64×64, sourced from CoinMarketCap) sit in
     * public/logos/exchanges/{canonical}.png.
     */
    private function exchangeLogoUrl(?string $canonical): ?string
    {
        if (! $canonical) {
            return null;
        }

        $path = public_path("logos/exchanges/{$canonical}.png");

        return file_exists($path) ? "/logos/exchanges/{$canonical}.png" : null;
    }

    /**
     * @param  EloquentCollection<int, Account>  $accountModels
     * @return array<string, mixed>
     */
    public function build(EloquentCollection $accountModels): array
    {
        $accountIds = $accountModels->pluck('id')->all();
        [$positions, $closed, $details, $noPositions] = $this->indexPositionData($accountIds);

        return [
            'accounts' => $accountModels->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'exchange' => $account->apiSystem?->name ?? 'Unknown',
                'exchange_canonical' => $account->apiSystem?->canonical,
                'exchange_logo' => $this->exchangeLogoUrl($account->apiSystem?->canonical),
                'user' => $account->user?->name ?? 'Unknown',
                'can_trade' => (bool) $account->can_trade,
            ]),
            'positions' => $positions,
            'closed' => $closed,
            'details' => $details,
            'noPositions' => $noPositions,
            // Slots are set per account and the page spans all of them.
            'slots' => [
                'long' => (int) $accountModels->sum('total_positions_long'),
                'short' => (int) $accountModels->sum('total_positions_short'),
            ],
        ];
    }

    /**
     * @param  array<int, int>  $accountIds
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>, 3: bool}
     */
    private function indexPositionData(array $accountIds): array
    {
        $openModels = $this->openPositionModels($accountIds);
        $closedModels = $this->closedPositionModels($accountIds);

        return [
            $openModels->map(fn ($p): array => $this->mapOpenRow($p))->all(),
            $closedModels->map(fn ($p): array => $this->mapClosedRow($p))->all(),
            $this->positionDetails($openModels, $closedModels),
            ! Position::query()->whereIn('account_id', $accountIds)->exists(),
        ];
    }

    /** @return array<int|string, mixed> */
    private function positionRelations(): array
    {
        return ['exchangeSymbol.symbol', 'account.apiSystem', 'orders' => fn ($query) => $query->orderBy('id')];
    }

    /**
     * @param  array<int, int>  $accountIds
     * @return EloquentCollection<int, Position>
     */
    private function openPositionModels(array $accountIds): EloquentCollection
    {
        return Position::query()
            ->whereIn('account_id', $accountIds)
            ->whereIn('status', PositionFigures::OPEN_STATUSES)
            ->select('positions.*')
            ->selectRaw($this->figures->secondsBetween('COALESCE(opened_at, created_at)').' as opened_seconds_ago')
            ->with($this->positionRelations())
            ->orderByDesc('opened_at')
            ->get();
    }

    /**
     * @param  array<int, int>  $accountIds
     * @return EloquentCollection<int, Position>
     */
    private function closedPositionModels(array $accountIds): EloquentCollection
    {
        return Position::query()
            ->whereIn('account_id', $accountIds)
            ->where('status', 'closed')
            ->where('closed_at', '>=', now()->subHours(self::CLOSED_WINDOW_HOURS))
            ->select('positions.*')
            ->selectRaw($this->figures->secondsBetween('COALESCE(opened_at, created_at)', 'closed_at').' as held_seconds')
            ->selectRaw($this->figures->secondsBetween('closed_at').' as closed_seconds_ago')
            ->with($this->positionRelations())
            ->orderByDesc('closed_at')
            ->limit(50)
            ->get();
    }

    /**
     * @param  EloquentCollection<int, Position>  $openModels
     * @param  EloquentCollection<int, Position>  $closedModels
     * @return array<int, array<string, mixed>>
     */
    private function positionDetails(EloquentCollection $openModels, EloquentCollection $closedModels): array
    {
        $details = [];
        foreach ($openModels as $position) {
            $details[$position->id] = $this->mapDetail($position, false);
        }
        foreach ($closedModels as $position) {
            $details[$position->id] = $this->mapDetail($position, true);
        }

        return $details;
    }

    /** Trailing-zero-trimmed numeric string for display. */
    private function fmtNum(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }

        return $this->figures->trim((string) $v);
    }

    /** Human age from a seconds count (e.g. "28h", "2d 4h"). */
    private function humanAge(?int $seconds): string
    {
        $h = (int) round(((int) $seconds) / 3600);
        if ($h < 1) {
            return max(1, (int) round(((int) $seconds) / 60)).'m';
        }
        if ($h < 24) {
            return $h.'h';
        }
        $d = intdiv($h, 24);
        $rem = $h % 24;

        return $d.'d'.($rem ? ' '.$rem.'h' : '');
    }

    /**
     * Map a DB open position to the open-table row shape. Liq is exchange-only
     * (not stored) so it renders "—".
     *
     * @return array<string, mixed>
     */
    private function mapOpenRow($p): array
    {
        $metrics = $this->openRowMetrics($p);

        return array_merge(
            $this->openRowIdentity($p, $metrics),
            $this->openRowValues($p, $metrics),
        );
    }

    /** @return array<string, mixed> */
    private function openRowMetrics(mixed $position): array
    {
        $entryPrice = $this->figures->entryPrice($position);
        [$pnl] = $this->figures->computePnl($position, $entryPrice);
        $limits = $position->orders->where('type', 'LIMIT');

        return [
            'entryPrice' => $entryPrice,
            'pnl' => $pnl !== null ? (float) $pnl : null,
            'margin' => (float) ($position->margin ?? 0),
            'mark' => $position->exchangeSymbol?->mark_price,
            'notional' => (float) ($position->quantity ?? 0) * $this->markForNotional($position->exchangeSymbol?->mark_price, $entryPrice),
            'total' => max(1, (int) ($position->total_limit_orders ?? $limits->count())),
            'filled' => $limits->where('status', 'FILLED')->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function openRowIdentity(mixed $position, array $metrics): array
    {
        return [
            'rowId' => $position->id,
            'sym' => $position->exchangeSymbol?->symbol?->token ?? $position->parsed_trading_pair ?? '—',
            'market' => $this->figures->pairName($position) ?? '—',
            'name' => $position->exchangeSymbol?->symbol?->name ?? '',
            'icon' => $position->exchangeSymbol?->symbol?->image_url,
            'side' => strtolower((string) $position->direction),
            'lev' => ((int) $position->leverage).'×',
            'status' => $this->openRowStatus(strtolower((string) $position->status)),
            'filled' => $metrics['filled'].' / '.$metrics['total'],
            'open' => $this->fmtNum($this->figures->displayEntryPrice($metrics['entryPrice'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function openRowValues(mixed $position, array $metrics): array
    {
        return [
            'mark' => $this->displayMark($metrics['mark']),
            'liq' => '—',
            'pnl' => $this->roundedPnl($metrics['pnl']),
            'size' => $this->fmtNum($position->quantity),
            'notional' => (int) round($metrics['notional']),
            'margin' => (int) round($metrics['margin']),
            'roe' => $this->returnOnEquity($metrics['pnl'], $metrics['margin']),
            'ageH' => round(((int) ($position->opened_seconds_ago ?? 0)) / 3600, 2),
        ];
    }

    private function markForNotional(mixed $mark, ?string $entryPrice): float
    {
        return $mark !== null && (string) $mark !== '' ? (float) $mark : (float) $entryPrice;
    }

    private function openRowStatus(string $status): ?string
    {
        return $status === 'waping' ? 'waped' : ($status === 'opening' ? 'opening' : null);
    }

    private function displayMark(mixed $mark): string
    {
        return $mark !== null && (string) $mark !== '' ? $this->fmtNum($mark) : '—';
    }

    /** An unknown result stays unknown; it is never shown or added up as zero. */
    private function returnOnEquity(?float $pnl, float $margin): ?float
    {
        if ($pnl === null) {
            return null;
        }

        return $margin > 0 ? round($pnl / $margin * 100, 2) : 0.0;
    }

    private function roundedPnl(?float $pnl): ?float
    {
        return $pnl !== null ? round($pnl, 2) : null;
    }

    /**
     * Map a DB closed position to the closed-table row shape.
     *
     * @return array<string, mixed>
     */
    private function mapClosedRow($p): array
    {
        $entryPrice = $this->figures->entryPrice($p);
        [$pnl] = $this->figures->computePnl($p, $entryPrice);
        $pnlF = $pnl !== null ? (float) $pnl : null;
        $marginF = (float) ($p->margin ?? 0);

        return [
            'rowId' => $p->id,
            'sym' => $p->exchangeSymbol?->symbol?->token ?? $p->parsed_trading_pair ?? '—',
            'name' => $p->exchangeSymbol?->symbol?->name ?? '',
            'icon' => $p->exchangeSymbol?->symbol?->image_url,
            'side' => strtolower((string) $p->direction),
            'lev' => ((int) $p->leverage).'×',
            'entry' => $this->fmtNum($this->figures->displayEntryPrice($entryPrice)),
            'exit' => $this->fmtNum($p->closing_price),
            'size' => $this->fmtNum($p->quantity),
            'pnl' => $this->roundedPnl($pnlF),
            'roe' => $this->returnOnEquity($pnlF, $marginF),
            'durH' => round(((int) ($p->held_seconds ?? 0)) / 3600, 2),
            'closedAgo' => $this->humanAge((int) ($p->closed_seconds_ago ?? 0)),
            'reason' => $this->closeReason($p),
        ];
    }

    /**
     * Infer a close reason from the position's filled exit orders.
     * Approximate — there's no stored reason column.
     */
    private function closeReason($p): string
    {
        $filledExit = $p->orders->first(fn ($o) => strtoupper((string) $o->status) === 'FILLED'
            && in_array(strtoupper((string) $o->type), ['PROFIT-LIMIT', 'PROFIT-MARKET'], true));
        if ($filledExit) {
            return 'tp';
        }

        $filledStop = $p->orders->first(fn ($o) => in_array(strtoupper((string) $o->status), ['FILLED', 'TRIGGERED'], true)
            && str_contains(strtoupper((string) $o->type), 'STOP'));
        if ($filledStop) {
            return 'stop';
        }

        return 'manual';
    }

    /**
     * Build the expandable detail panel payload from real orders.
     *
     * @return array<string, mixed>
     */
    private function mapDetail($p, bool $closed): array
    {
        $entryPrice = $this->figures->entryPrice($p);
        [$pnl] = $this->figures->computePnl($p, $entryPrice);

        return [
            ...$this->detailLifecycle($p, $closed),
            ...$this->detailMetrics($p, $closed, $entryPrice, $pnl),
            'orders' => $this->detailOrderRows($p),
        ];
    }

    /** @return array<string, mixed> */
    private function detailLifecycle(mixed $p, bool $closed): array
    {
        $heldSeconds = $closed ? (int) ($p->held_seconds ?? 0) : (int) ($p->opened_seconds_ago ?? 0);

        return [
            'closed' => $closed,
            'status' => strtoupper((string) $p->status),
            'reason' => $closed ? $this->closeReason($p) : null,
            'exch' => $p->account?->apiSystem?->name ?? 'Exchange',
            'account' => $p->account?->name ?? '',
            'openedAt' => optional($p->opened_at ?? $p->created_at)?->timestamp,
            'closedAt' => $closed ? optional($p->closed_at)?->timestamp : null,
            'duration' => $this->humanAge($heldSeconds),
        ];
    }

    /** @return array<string, mixed> */
    private function detailMetrics(mixed $p, bool $closed, ?string $entryPrice, ?string $pnl): array
    {
        return [
            'leverage' => ((int) $p->leverage).'×',
            'margin' => (int) round((float) ($p->margin ?? 0)),
            'qty' => $this->fmtNum($p->quantity),
            'total' => max(1, (int) ($p->total_limit_orders ?? $p->orders->where('type', 'LIMIT')->count())),
            'openPrice' => $this->fmtNum($this->figures->displayEntryPrice($entryPrice)),
            'markPrice' => $this->detailMarkPrice($p, $closed),
            'pnl' => $pnl !== null ? round((float) $pnl, 2) : null,
            'tpPct' => $p->profit_percentage !== null ? (float) $p->profit_percentage : null,
            'slPct' => $p->stop_market_percentage !== null ? (float) $p->stop_market_percentage : null,
            'firstProfit' => $this->fmtNum($p->first_profit_price),
            'tf' => $p->indicators_timeframe ?? '—',
        ];
    }

    private function detailMarkPrice(mixed $position, bool $closed): string
    {
        if ($closed) {
            return $this->fmtNum($position->closing_price);
        }

        return $this->displayMark($position->exchangeSymbol?->mark_price);
    }

    /** @return array<int, array<string, int|string|null>> */
    private function detailOrderRows(mixed $position): array
    {
        return $position->orders->map(fn ($order): array => [
            'id' => $order->id,
            'type' => strtoupper((string) $order->type),
            'side' => strtoupper((string) $order->side),
            'status' => strtoupper((string) $order->status),
            'qty' => $this->fmtNum($order->quantity),
            'price' => $this->fmtNum($order->price),
            'opened' => optional($order->opened_at ?? $order->created_at)?->timestamp,
            'filled' => optional($order->filled_at)?->timestamp,
        ])->all();
    }
}
