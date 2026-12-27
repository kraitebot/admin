<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Account;

/**
 * Recent position lifecycle events: opens, ladder fills and closes.
 *
 * @phpstan-type ActivityEvent array{
 *     kind: string,
 *     sort: string,
 *     time: string,
 *     position_id: int,
 *     active: bool,
 *     waped?: bool,
 *     side: string,
 *     symbol: ?string,
 *     quantity: ?string,
 *     price: ?string,
 *     pnl: ?string
 * }
 * @phpstan-type FinalActivityEvent array{
 *     kind: string,
 *     time: string,
 *     position_id: int,
 *     active: bool,
 *     waped?: bool,
 *     side: string,
 *     symbol: ?string,
 *     quantity: ?string,
 *     price: ?string,
 *     pnl: ?string
 * }
 */
class ActivityFeed
{
    /**
     * Recent bot activity — position lifecycle events only (opens, closes,
     * WAPs). Sync/heartbeat noise is deliberately excluded. Built from the
     * positions + orders tables directly; newest first, capped at 30.
     *
     * @return array<int, array<string, mixed>>
     */
    public function activityFeed(Account $account): array
    {
        $events = collect();
        $this->appendActiveOpenActivityEvents($events, $account);
        $this->appendHistoryOpenActivityEvents($events, $account);
        $this->appendClosedActivityEvents($events, $account);
        $this->appendActiveWapActivityEvents($events, $account);
        $this->appendHistoryWapActivityEvents($events, $account);

        return $this->finalizeActivityEvents($events);
    }

    /** @param  Collection<int, ActivityEvent>  $events */
    private function appendActiveOpenActivityEvents(Collection $events, Account $account): void
    {
        DB::table('positions')
            ->where('account_id', $account->id)
            ->whereIn('status', PositionCards::OPEN_STATUSES)
            ->whereNotNull('opened_at')
            ->orderByDesc('opened_at')
            ->get($this->activityOpenColumns())
            ->each(fn (\stdClass $position): Collection => $events->push($this->openActivityEvent($position, true)));
    }

    /** @param  Collection<int, ActivityEvent>  $events */
    private function appendHistoryOpenActivityEvents(Collection $events, Account $account): void
    {
        DB::table('positions')
            ->where('account_id', $account->id)
            ->whereNotIn('status', PositionCards::OPEN_STATUSES)
            ->whereNotNull('opened_at')
            ->orderByDesc('opened_at')
            ->limit(30)
            ->get($this->activityOpenColumns())
            ->each(fn (\stdClass $position): Collection => $events->push($this->openActivityEvent($position, false)));
    }

    /** @param  Collection<int, ActivityEvent>  $events */
    private function appendClosedActivityEvents(Collection $events, Account $account): void
    {
        DB::table('positions')
            ->where('account_id', $account->id)
            ->where('status', 'closed')
            ->whereNotNull('closed_at')
            ->orderByDesc('closed_at')
            ->limit(30)
            ->get(['id', 'pnl', 'was_waped', 'parsed_trading_pair', 'direction', 'quantity', 'opening_price', 'closing_price', 'closed_at'])
            ->pipe(function (Collection $positions) use ($events): Collection {
                $entries = $this->entryOrdersWithoutResult($positions);

                return $positions->each(fn (\stdClass $position): Collection => $events->push(
                    $this->closedActivityEvent($position, $entries->get($position->id, collect())),
                ));
            });
    }

    /**
     * Entry orders of the closes whose exchange result has not arrived yet.
     *
     * @param  Collection<int, \stdClass>  $positions
     * @return Collection<int|string, Collection<int, \stdClass>>
     */
    private function entryOrdersWithoutResult(Collection $positions): Collection
    {
        $ids = $positions->reject(fn (\stdClass $position): bool => is_numeric($position->pnl))->pluck('id');

        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('orders')
            ->whereIn('position_id', $ids)
            ->whereIn('type', ['MARKET', 'LIMIT'])
            ->get()
            ->groupBy('position_id');
    }

    /** @param  Collection<int, ActivityEvent>  $events */
    private function appendActiveWapActivityEvents(Collection $events, Account $account): void
    {
        DB::table('orders')
            ->join('positions', 'positions.id', '=', 'orders.position_id')
            ->where('positions.account_id', $account->id)
            ->whereIn('positions.status', PositionCards::OPEN_STATUSES)
            ->where('orders.type', 'LIMIT')
            ->where('orders.status', 'FILLED')
            ->whereNotNull('orders.filled_at')
            ->orderByDesc('orders.filled_at')
            ->get($this->activityWapColumns())
            ->each(fn (\stdClass $order): Collection => $events->push($this->wapActivityEvent($order, true)));
    }

    /** @param  Collection<int, ActivityEvent>  $events */
    private function appendHistoryWapActivityEvents(Collection $events, Account $account): void
    {
        DB::table('orders')
            ->join('positions', 'positions.id', '=', 'orders.position_id')
            ->where('positions.account_id', $account->id)
            ->whereNotIn('positions.status', PositionCards::OPEN_STATUSES)
            ->where('orders.type', 'LIMIT')
            ->where('orders.status', 'FILLED')
            ->whereNotNull('orders.filled_at')
            ->orderByDesc('orders.filled_at')
            ->limit(30)
            ->get($this->activityWapColumns())
            ->each(fn (\stdClass $order): Collection => $events->push($this->wapActivityEvent($order, false)));
    }

    /** @return list<string> */
    private function activityOpenColumns(): array
    {
        return ['id', 'parsed_trading_pair', 'direction', 'quantity', 'opening_price', 'opened_at'];
    }

    /** @return list<string> */
    private function activityWapColumns(): array
    {
        return ['positions.id as position_id', 'positions.parsed_trading_pair', 'positions.direction', 'orders.price', 'orders.quantity', 'orders.filled_at'];
    }

    /** @return ActivityEvent */
    private function openActivityEvent(\stdClass $position, bool $active): array
    {
        return [
            'kind' => 'OPEN',
            'sort' => (string) $position->opened_at,
            'time' => $this->activityTime($position->opened_at),
            'position_id' => (int) $position->id,
            'active' => $active,
            'side' => strtoupper((string) $position->direction),
            'symbol' => $position->parsed_trading_pair,
            'quantity' => $this->trimActivityNumber($position->quantity),
            'price' => $this->trimActivityNumber($position->opening_price),
            'pnl' => null,
        ];
    }

    /** @return ActivityEvent */
    private function wapActivityEvent(\stdClass $order, bool $active): array
    {
        return [
            'kind' => 'WAP',
            'sort' => (string) $order->filled_at,
            'time' => $this->activityTime($order->filled_at),
            'position_id' => (int) $order->position_id,
            'active' => $active,
            'side' => strtoupper((string) $order->direction),
            'symbol' => $order->parsed_trading_pair,
            'quantity' => $this->trimActivityNumber($order->quantity),
            'price' => $this->trimActivityNumber($order->price),
            'pnl' => null,
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $entryOrders
     * @return ActivityEvent
     */
    private function closedActivityEvent(\stdClass $position, Collection $entryOrders): array
    {
        return [
            'kind' => 'CLOSE',
            'sort' => (string) $position->closed_at,
            'time' => $this->activityTime($position->closed_at),
            'position_id' => (int) $position->id,
            'active' => false,
            'waped' => (bool) $position->was_waped,
            'side' => strtoupper((string) $position->direction),
            'symbol' => $position->parsed_trading_pair,
            'quantity' => null,
            'price' => $this->trimActivityNumber($position->closing_price),
            'pnl' => $this->closedPositionPnl($position, $entryOrders),
        ];
    }

    private function activityTime(CarbonInterface|string|null $timestamp): string
    {
        return Format::humanAgo($timestamp) ?? 'just now';
    }

    private function trimActivityNumber(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * The exchange's own result when it has arrived. Until then, the price
     * move from the weighted entry: after averaging down, the first fill is
     * not the entry and would show a winning close as a loss.
     *
     * @param  Collection<int, \stdClass>  $entryOrders
     */
    private function closedPositionPnl(\stdClass $position, Collection $entryOrders): ?string
    {
        if (is_numeric($position->pnl)) {
            return number_format((float) $position->pnl, 2, '.', '');
        }

        $entry = $this->closedEntryPrice($position, $entryOrders);
        $close = (string) $position->closing_price;
        $quantity = (string) $position->quantity;

        if (! Format::isNumericPrice($entry) || ! Format::isNumericPrice($close) || ! Format::isNumericPrice($quantity)) {
            return null;
        }

        return Format::priceMoveResult((string) $position->direction, $entry, $close, $quantity);
    }

    /** @param  Collection<int, \stdClass>  $entryOrders */
    private function closedEntryPrice(\stdClass $position, Collection $entryOrders): ?string
    {
        $firstFill = $position->opening_price === null ? null : (string) $position->opening_price;

        if (! $position->was_waped) {
            return ExecutedEntries::averagePrice($entryOrders, 18) ?? $firstFill;
        }

        return ExecutedEntries::hasExecutedRung($entryOrders)
            ? ExecutedEntries::averagePrice($entryOrders, 18)
            : null;
    }

    /**
     * @param  Collection<int, ActivityEvent>  $events
     * @return array<int, FinalActivityEvent>
     */
    private function finalizeActivityEvents(Collection $events): array
    {
        $active = $events->filter(fn (array $event): bool => $event['active']);
        $history = $events->reject(fn (array $event): bool => $event['active'])
            ->sortByDesc('sort')
            ->take(30);

        return $active->merge($history)
            ->sortByDesc('sort')
            ->map(function (array $event): array {
                unset($event['sort']);

                return $event;
            })
            ->values()
            ->all();
    }
}
