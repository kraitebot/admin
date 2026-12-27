<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

/**
 * The fixed sizing every admin backtest runs with, and the stop-loss count
 * thresholds of the decision proposal. Server, page and AI prompt read these.
 */
final class BacktestEnvelope
{
    public const MARGIN = '5000';

    public const LEVERAGE = 20;

    public const TOTAL_LIMIT_ORDERS = 4;

    public const MULTIPLIERS = ['2', '2', '2', '2'];

    /** A token with fewer stop-loss hits than this is proposed for approval. */
    public const APPROVE_STOPS_BELOW = 5;

    /** A token with more stop-loss hits than this is proposed for rejection. */
    public const REJECT_STOPS_ABOVE = 10;

    /**
     * @return array{margin: string, leverage: int, totalLimitOrders: int, multipliers: array<int, string>, approveStopsBelow: int, rejectStopsAbove: int}
     */
    public static function forView(): array
    {
        return [
            'margin' => self::MARGIN,
            'leverage' => self::LEVERAGE,
            'totalLimitOrders' => self::TOTAL_LIMIT_ORDERS,
            'multipliers' => self::MULTIPLIERS,
            'approveStopsBelow' => self::APPROVE_STOPS_BELOW,
            'rejectStopsAbove' => self::REJECT_STOPS_ABOVE,
        ];
    }
}
