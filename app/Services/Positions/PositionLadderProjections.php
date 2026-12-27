<?php

declare(strict_types=1);

namespace App\Services\Positions;

use Kraite\Core\Enums\OrderStatus;

/** Per-rung PnL grid of one position's order ladder. */
final class PositionLadderProjections
{
    public function __construct(private readonly PositionFigures $figures) {}

    /**
     * Per-stage PnL grid for a position. One row per lifecycle order:
     * MARKET → each LIMIT rung (qty asc) → STOP-MARKET, in that order.
     *
     * Each row carries the position's *post-fill* state at that point —
     * cumulative qty, WAP'd avg entry, and what the unrealized PnL would
     * be at the row's fill price plus what the profit would be at today's
     * stored TP. SL row assumes every limit rung filled before SL hit
     * (worst-case max size).
     *
     * Returns [] when no DB position is attached or the position has no
     * entry-side fills/orders. CANCELLED, EXPIRED and REJECTED orders are
     * excluded.
     */
    public function computePnlProjections($dbPos): array
    {
        if (! $dbPos) {
            return [];
        }

        return $this->projectionRows($this->projectionContext($dbPos));
    }

    /** @return array<string, mixed> */
    private function projectionContext(mixed $dbPos): array
    {
        $isLong = strtoupper((string) $dbPos->direction) === 'LONG';
        $orders = $dbPos->orders->reject(fn ($o) => in_array(strtoupper((string) $o->status), OrderStatus::terminalWithoutFillValues(), true));

        return [
            'sign' => $isLong ? '1' : '-1',
            'tpMultiplier' => $this->projectionTpMultiplier($dbPos, $isLong),
            'marketRows' => $orders->where('type', 'MARKET')->sortBy('id')->values(),
            'limitRows' => $orders->where('type', 'LIMIT')->sortBy(fn ($o) => (float) $o->quantity)->values(),
            'slOrder' => $orders->where('type', 'STOP-MARKET')->sortByDesc('id')->first(),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function projectionRows(array $context): array
    {
        $slPrice = $this->projectionStopPrice($context['slOrder']);

        $rows = [];
        $cumulativeQty = '0';
        $cumulativeCost = '0';

        foreach ($context['marketRows'] as $marketOrder) {
            $this->appendProjectionEntryRow($rows, $cumulativeQty, $cumulativeCost, 'MARKET', $marketOrder, $context['tpMultiplier'], $context['sign']);
        }
        foreach ($context['limitRows'] as $idx => $limitOrder) {
            $this->appendProjectionEntryRow($rows, $cumulativeQty, $cumulativeCost, 'LIMIT '.($idx + 1), $limitOrder, $context['tpMultiplier'], $context['sign']);
        }

        $this->appendProjectionStopRow($rows, $context['slOrder'], $slPrice, $cumulativeQty, $cumulativeCost, $context['tpMultiplier'], $context['sign']);

        return $rows;
    }

    private function projectionStopPrice(mixed $order): ?string
    {
        return $order?->price !== null ? (string) $order->price : null;
    }

    /** @return numeric-string|null */
    private function projectionTpMultiplier(mixed $position, bool $isLong): ?string
    {
        $profitPct = $position->profit_percentage;
        $tpFraction = $profitPct !== null && is_numeric((string) $profitPct)
            ? bcdiv((string) $profitPct, '100', 18)
            : null;

        return $tpFraction !== null
            ? ($isLong ? bcadd('1', $tpFraction, 18) : bcsub('1', $tpFraction, 18))
            : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  numeric-string  $cumulativeQty
     * @param  numeric-string  $cumulativeCost
     * @param  numeric-string|null  $tpMultiplier
     * @param  numeric-string  $sign
     */
    private function appendProjectionEntryRow(array &$rows, string &$cumulativeQty, string &$cumulativeCost, string $label, mixed $order, ?string $tpMultiplier, string $sign): void
    {
        $qty = (string) $order->quantity;
        $price = (string) $order->price;
        if (! is_numeric($qty) || ! is_numeric($price)) {
            return;
        }

        // A zero-price MARKET fill is not priced yet; including its quantity
        // would understate the average entry and inflate projected profit.
        if (bccomp($price, '0', 18) <= 0) {
            return;
        }

        $cumulativeQty = bcadd($cumulativeQty, $qty, 18);
        $cumulativeCost = bcadd($cumulativeCost, bcmul($qty, $price, 18), 18);
        if (bccomp($cumulativeQty, '0', 18) <= 0) {
            return;
        }

        $avgEntry = bcdiv($cumulativeCost, $cumulativeQty, 18);
        $rows[] = $this->projectionRow($label, $order, $price, $cumulativeQty, $avgEntry, $tpMultiplier, $sign);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  numeric-string  $cumulativeQty
     * @param  numeric-string  $cumulativeCost
     * @param  numeric-string|null  $tpMultiplier
     * @param  numeric-string  $sign
     */
    private function appendProjectionStopRow(array &$rows, mixed $slOrder, ?string $slPrice, string $cumulativeQty, string $cumulativeCost, ?string $tpMultiplier, string $sign): void
    {
        if ($slPrice === null || ! is_numeric($slPrice) || bccomp($cumulativeQty, '0', 18) <= 0) {
            return;
        }

        $avgEntry = bcdiv($cumulativeCost, $cumulativeQty, 18);
        $rows[] = $this->projectionRow('STOP-MARKET', $slOrder, $slPrice, $cumulativeQty, $avgEntry, $tpMultiplier, $sign);
    }

    /**
     * @param  numeric-string  $price
     * @param  numeric-string  $quantity
     * @param  numeric-string  $avgEntry
     * @param  numeric-string|null  $tpMultiplier
     * @param  numeric-string  $sign
     * @return array<string, mixed>
     */
    private function projectionRow(string $label, mixed $order, string $price, string $quantity, string $avgEntry, ?string $tpMultiplier, string $sign): array
    {
        $pnlAtFill = bcmul(bcmul(bcsub($price, $avgEntry, 18), $quantity, 18), $sign, 18);
        $tpPrice = $tpMultiplier !== null ? bcmul($avgEntry, $tpMultiplier, 18) : null;
        $profitAtTp = $tpPrice !== null
            ? bcmul(bcmul(bcsub($tpPrice, $avgEntry, 18), $quantity, 18), $sign, 18)
            : null;

        return [
            'type' => $label,
            'side' => strtoupper((string) $order->side),
            'price' => $this->figures->trim($price),
            'size' => $this->figures->trim($quantity),
            'avg_entry' => $this->figures->trim($avgEntry),
            'tp_price' => $tpPrice !== null ? $this->figures->trim($tpPrice) : null,
            'pnl_at_fill' => $this->figures->trim($pnlAtFill),
            'profit_at_tp' => $profitAtTp !== null ? $this->figures->trim($profitAtTp) : null,
            'status' => strtoupper((string) $order->status),
        ];
    }
}
