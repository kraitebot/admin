<?php

declare(strict_types=1);

namespace App\Services\Positions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Position;

/** One page of a trader's position history, as the history request returns it. */
final class PositionHistoryBuilder
{
    public function __construct(
        private readonly PositionFigures $figures,
        private readonly PositionLadderProjections $projections,
    ) {}

    /** @return array<string, mixed> */
    public function page(Account $account, int $page, int $perPage): array
    {
        $paginator = $this->historyPaginator($account, $page, $perPage);

        return [
            'positions' => collect($paginator->items())->map(fn ($p): array => $this->historyPositionRow($p))->all(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /** @return LengthAwarePaginator<int, Position> */
    private function historyPaginator(Account $account, int $page, int $perPage): LengthAwarePaginator
    {
        return $account->positions()
            ->with([
                'exchangeSymbol',
                'orders' => fn ($q) => $q->orderBy('id'),
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, mixed> */
    private function historyPositionRow(mixed $position): array
    {
        $entryPrice = $this->figures->entryPrice($position);
        [$pnl, $pnlKind] = $this->figures->computePnl($position, $entryPrice);

        return [
            ...$this->historyPositionFields($position, $entryPrice, $pnl, $pnlKind),
            'orders' => $this->historyOrderRows($position),
            'pnl_projections' => $this->projections->computePnlProjections($position),
        ];
    }

    /** @return array<string, mixed> */
    private function historyPositionFields(mixed $position, ?string $entryPrice, ?string $pnl, ?string $pnlKind): array
    {
        return [
            'id' => $position->id,
            'symbol' => $this->figures->pairName($position) ?? 'Unknown',
            'direction' => $position->direction,
            'status' => $position->status,
            'quantity' => (string) $position->quantity,
            'opening_price' => $this->figures->displayEntryPrice($entryPrice),
            'closing_price' => (string) ($position->closing_price ?? ''),
            'mark_price' => $position->exchangeSymbol?->mark_price !== null ? (string) $position->exchangeSymbol->mark_price : null,
            'leverage' => (string) $position->leverage,
            'margin' => (string) $position->margin,
            'pnl' => $pnl,
            'pnl_kind' => $pnlKind,
            'created_at' => optional($position->created_at)->format('Y-m-d H:i:s'),
            'closed_at' => optional($position->closed_at ?? null)->format('Y-m-d H:i:s'),
            'order_count' => $position->orders->count(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function historyOrderRows(mixed $position): array
    {
        return $position->orders->map(fn ($order): array => [
            'id' => $order->id,
            'type' => strtoupper((string) $order->type),
            'side' => strtoupper((string) $order->side),
            'status' => strtoupper((string) $order->status),
            'quantity' => (string) $order->quantity,
            'price' => (string) $order->price,
            'client_order_id' => $order->client_order_id,
            'exchange_order_id' => $order->exchange_order_id,
        ])->all();
    }
}
