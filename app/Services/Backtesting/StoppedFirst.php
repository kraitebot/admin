<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

/**
 * Orders backtest failure rows so the stopped ones come first, keeping the
 * original order inside each group.
 */
final class StoppedFirst
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function sort(array $rows): array
    {
        $stopped = array_filter($rows, static fn (array $row): bool => ($row['status'] ?? null) === 'stopped_out');

        return [...array_values($stopped), ...array_values(array_diff_key($rows, $stopped))];
    }
}
