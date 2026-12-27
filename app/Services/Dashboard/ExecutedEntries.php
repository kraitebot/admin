<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

/**
 * The executed entry side of a position, read the way the engine reads it:
 * the MARKET open plus every LIMIT rung, each at its executed quantity. An
 * order's placed quantity only counts once the order is FILLED, so a
 * part-filled or later cancelled rung contributes exactly what it bought.
 */
final class ExecutedEntries
{
    /**
     * Weighted-average entry price, or null when nothing has executed.
     *
     * @param  iterable<int, object>  $orders  Order models or raw order rows.
     */
    public static function averagePrice(iterable $orders, int $scale = 8): ?string
    {
        $cost = '0';
        $quantity = '0';

        foreach ($orders as $order) {
            $fill = self::fill($order);

            if ($fill === null) {
                continue;
            }

            $cost = bcadd($cost, bcmul($fill['price'], $fill['quantity'], 18), 18);
            $quantity = bcadd($quantity, $fill['quantity'], 18);
        }

        return bccomp($quantity, '0', 18) > 0 ? bcdiv($cost, $quantity, $scale) : null;
    }

    /**
     * Whether any ladder rung above the opening market order has executed.
     *
     * @param  iterable<int, object>  $orders
     */
    public static function hasExecutedRung(iterable $orders): bool
    {
        foreach ($orders as $order) {
            if (strtoupper((string) $order->type) === 'LIMIT' && self::fill($order) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array{price: numeric-string, quantity: numeric-string}|null */
    private static function fill(object $order): ?array
    {
        if (! in_array(strtoupper((string) $order->type), ['MARKET', 'LIMIT'], true)) {
            return null;
        }

        $price = (string) $order->price;
        $executed = ($order->filled_quantity ?? null)
            ?? (strtoupper((string) $order->status) === 'FILLED' ? $order->quantity : null);
        $quantity = (string) $executed;

        if (! is_numeric($price) || ! is_numeric($quantity)
            || bccomp($price, '0', 16) <= 0 || bccomp($quantity, '0', 16) <= 0) {
            return null;
        }

        return ['price' => $price, 'quantity' => $quantity];
    }
}
