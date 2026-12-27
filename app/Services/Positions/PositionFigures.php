<?php

declare(strict_types=1);

namespace App\Services\Positions;

use App\Services\Dashboard\ExecutedEntries;
use Illuminate\Support\Facades\DB;

/**
 * The numbers every Positions screen derives from a position and its orders:
 * weighted entry, gross result, pair name and age. Web and mobile share them.
 *
 * @phpstan-type OrderTotals array{0: numeric-string, 1: numeric-string}
 */
final class PositionFigures
{
    /** Position statuses that still occupy a slot on the exchange. */
    public const OPEN_STATUSES = ['new', 'opening', 'active', 'syncing', 'waping', 'closing', 'cancelling'];

    /**
     * Whole seconds between two time expressions on the database clock; an
     * empty end (or a null end column) means now.
     */
    public function secondsBetween(string $from, ?string $to = null): string
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $end = $to === null ? 'NOW()' : "COALESCE({$to}, NOW())";

            return "TIMESTAMPDIFF(SECOND, {$from}, {$end})";
        }

        $end = $to === null ? "'now'" : "COALESCE({$to}, 'now')";

        return "CAST(strftime('%s', {$end}) - strftime('%s', {$from}) AS INTEGER)";
    }

    /** The exchange pair of a position, from the stored name or its exchange symbol. */
    public function pairName(mixed $position): ?string
    {
        return $position->parsed_trading_pair ?? $position->exchangeSymbol?->parsed_trading_pair;
    }

    /**
     * Weighted-average entry price across a position's executed entry-side
     * orders (BUY for LONG, SELL for SHORT). Mirrors what the exchange
     * reports as the running position entry price so the comparator has a
     * fair DB-side value to check against.
     *
     * FILLED rows carry their executed qty/price directly. PARTIALLY_FILLED
     * rows are trickier — only the original ladder qty is persisted, not
     * the executed portion. The gap between the position's total quantity
     * (exchange-truth) and the sum of FILLED entry rows IS the executed
     * portion of the partial rungs; credit it back at each rung's limit
     * price, in id order (creation order = ladder ascending). Otherwise
     * positions mid-ladder-fill flag false entry-price drift.
     *
     * Null when there are no executed entry orders (callers should fall
     * back to the stored opening_price snapshot).
     */
    public function computeWeightedAvgEntry($dbPos, string $direction): ?string
    {
        $entrySide = strtoupper($direction) === 'LONG' ? 'BUY' : 'SELL';
        // The engine's own figure whenever each part-filled order records what
        // it bought; the size-gap reconstruction below covers rows without it.
        $entries = collect($dbPos->orders)
            ->filter(fn ($order): bool => strtoupper((string) $order->side) === $entrySide);
        $unrecorded = $entries->contains(fn ($order): bool => strtoupper((string) $order->status) === 'PARTIALLY_FILLED'
            && ($order->filled_quantity ?? null) === null);
        if (! $unrecorded) {
            $average = ExecutedEntries::averagePrice($entries, 18);

            return $average === null ? null : $this->trim($average);
        }

        [$totalQty, $weightedCost] = $this->filledEntryTotals($dbPos, $entrySide);

        $posQty = (string) ($dbPos->quantity ?? '0');
        [$totalQty, $weightedCost] = $this->partialEntryTotals($dbPos, $entrySide, $posQty, $totalQty, $weightedCost);

        if (bccomp($totalQty, '0', 18) <= 0) {
            return null;
        }

        return $this->trim(bcdiv($weightedCost, $totalQty, 18));
    }

    /**
     * @param  numeric-string  $totalQty
     * @param  numeric-string  $weightedCost
     * @return array{0: numeric-string, 1: numeric-string}
     */
    private function partialEntryTotals(mixed $dbPos, string $entrySide, string $posQty, string $totalQty, string $weightedCost): array
    {
        if (! is_numeric($posQty) || bccomp($posQty, $totalQty, 18) <= 0) {
            return [$totalQty, $weightedCost];
        }

        $remaining = bcsub($posQty, $totalQty, 18);

        return $this->accumulatePartialOrders($dbPos, $entrySide, $remaining, $totalQty, $weightedCost);
    }

    /**
     * @param  numeric-string  $remaining
     * @param  numeric-string  $totalQty
     * @param  numeric-string  $weightedCost
     * @return array{0: numeric-string, 1: numeric-string}
     */
    private function accumulatePartialOrders(mixed $dbPos, string $entrySide, string $remaining, string $totalQty, string $weightedCost): array
    {
        $partials = $dbPos->orders
            ->filter(fn ($order): bool => $this->isPartialEntryOrder($order, $entrySide))
            ->sortBy('id');

        foreach ($partials as $order) {
            if (bccomp($remaining, '0', 18) <= 0) {
                break;
            }

            $rungQty = (string) $order->quantity;
            $rungPrice = (string) $order->price;
            if (! is_numeric($rungQty) || ! is_numeric($rungPrice)) {
                continue;
            }

            $take = $this->partialRungAmount($remaining, $rungQty);
            $totalQty = bcadd($totalQty, $take, 18);
            $weightedCost = bcadd($weightedCost, bcmul($take, $rungPrice, 18), 18);
            $remaining = bcsub($remaining, $take, 18);
        }

        return [$totalQty, $weightedCost];
    }

    /**
     * @param  numeric-string  $remaining
     * @param  numeric-string  $rungQty
     * @return numeric-string
     */
    private function partialRungAmount(string $remaining, string $rungQty): string
    {
        return bccomp($remaining, $rungQty, 18) <= 0 ? $remaining : $rungQty;
    }

    private function isPartialEntryOrder(mixed $order, string $entrySide): bool
    {
        return strtoupper((string) $order->status) === 'PARTIALLY_FILLED'
            && in_array(strtoupper((string) $order->type), ['MARKET', 'LIMIT'], true)
            && strtoupper((string) $order->side) === $entrySide;
    }

    /** @return array{0: numeric-string, 1: numeric-string} */
    private function filledEntryTotals(mixed $dbPos, string $entrySide): array
    {
        $totalQty = '0';
        $weightedCost = '0';
        foreach ($dbPos->orders as $o) {
            if (! $this->isFilledEntryOrder($o, $entrySide)) {
                continue;
            }
            $q = (string) $o->quantity;
            $p = (string) $o->price;
            if (! is_numeric($q) || ! is_numeric($p)) {
                continue;
            }
            $totalQty = bcadd($totalQty, $q, 18);
            $weightedCost = bcadd($weightedCost, bcmul($q, $p, 18), 18);
        }

        return [$totalQty, $weightedCost];
    }

    private function isFilledEntryOrder(mixed $order, string $entrySide): bool
    {
        return strtoupper((string) $order->side) === $entrySide
            && in_array(strtoupper((string) $order->type), ['MARKET', 'LIMIT'], true)
            && strtoupper((string) $order->status) === 'FILLED';
    }

    /**
     * What a move from entry to exit is worth before fees: a LONG gains when
     * the price rises, a SHORT when it falls.
     */
    public static function grossResult(string $direction, string $entry, string $exit, string $quantity, int $scale = 18): string
    {
        $move = strtoupper($direction) === 'LONG'
            ? bcsub($exit, $entry, $scale)
            : bcsub($entry, $exit, $scale);

        return bcmul($move, $quantity, $scale);
    }

    /**
     * Compute gross PnL for a position. Returns [pnl (string|null), kind
     * ('realized'|'unrealized'|null)]. Realized for positions with a
     * closing_price; unrealized uses exchange_symbols.mark_price for
     * still-open positions. Fees are ignored (gross). Returns null when
     * we don't have enough data to compute.
     */
    public function computePnl($p, ?string $entryPrice): array
    {
        $isClosed = $this->isTerminalPnlStatus($p->status);

        // Prefer exchange-reported PnL when available (backfilled by cron)
        if ($isClosed && $p->pnl !== null) {
            return [$this->trim((string) $p->pnl), 'realized'];
        }

        $inputs = $this->pnlInputs($entryPrice, $p->quantity);
        if ($inputs === null) {
            return [null, null];
        }

        return $this->fallbackPnl($p, $inputs[0], $inputs[1], strtoupper((string) $p->direction), $isClosed);
    }

    /**
     * @return array{0: non-empty-string, 1: non-empty-string}|null
     */
    private function pnlInputs(?string $entryPrice, mixed $quantity): ?array
    {
        if ($entryPrice === null || $entryPrice === '' || $quantity === null || (string) $quantity === '') {
            return null;
        }

        return [$entryPrice, (string) $quantity];
    }

    /**
     * @param  non-empty-string  $open
     * @param  non-empty-string  $qty
     * @return array{0: string|null, 1: string|null}
     */
    private function fallbackPnl(mixed $p, string $open, string $qty, string $direction, bool $isClosed): array
    {
        $realized = $this->realizedFallbackPnl($p, $open, $qty, $direction, $isClosed);
        if ($realized !== null) {
            return [$realized, 'realized'];
        }

        $mark = $p->exchangeSymbol?->mark_price;
        if ($mark === null || (string) $mark === '') {
            return [null, null];
        }

        return [$this->trim(self::grossResult($direction, $open, (string) $mark, $qty)), 'unrealized'];
    }

    /**
     * @param  non-empty-string  $open
     * @param  non-empty-string  $qty
     */
    private function realizedFallbackPnl(mixed $p, string $open, string $qty, string $direction, bool $isClosed): ?string
    {
        // Fallback for closed positions without exchange PnL yet.
        $close = $p->closing_price ?? null;
        if ($close === null || (string) $close === '' || ! $isClosed) {
            return null;
        }

        return $this->trim(self::grossResult($direction, $open, (string) $close, $qty));
    }

    private function isTerminalPnlStatus(mixed $status): bool
    {
        return in_array(strtolower((string) $status), ['closed', 'cancelled', 'failed'], true);
    }

    /**
     * The stored opening_price is only the first fill. Once ladder orders
     * fill, the exchange and every PnL calculation use the weighted entry.
     */
    public function entryPrice($position): ?string
    {
        return $this->computeWeightedAvgEntry($position, strtoupper((string) $position->direction))
            ?? ($position->opening_price !== null ? (string) $position->opening_price : null);
    }

    public function displayEntryPrice(?string $entryPrice): ?string
    {
        return $entryPrice !== null ? bcadd($entryPrice, '0', 8) : null;
    }

    public function trim(string $n): string
    {
        if (str_contains($n, '.')) {
            $n = rtrim(rtrim($n, '0'), '.');
        }

        return $n === '' || $n === '-' ? '0' : $n;
    }
}
