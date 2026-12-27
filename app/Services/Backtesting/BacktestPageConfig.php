<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

/** The data the backtesting console starts from. */
final class BacktestPageConfig
{
    /**
     * @param  iterable<iterable<array<string, mixed>>>  $symbolGroups  tokens grouped by quote
     * @param  array<string, mixed>  $defaults
     * @param  array<array-key, string>  $timeframes
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public function build(iterable $symbolGroups, array $defaults, array $timeframes, array $envelope): array
    {
        return [
            'symbols' => $this->flatten($symbolGroups),
            'defaults' => $defaults,
            'timeframes' => array_values($timeframes),
            'envelope' => $envelope,
            'routes' => [
                'fetch' => route('system.backtesting.fetch-candles'),
                'verify' => route('system.backtesting.verify-coverage'),
                'run' => route('system.backtesting.run'),
                'adjust' => route('system.backtesting.suggest-adjustment'),
                'toggle' => route('system.backtesting.toggle-approval'),
                'ai' => route('system.backtesting.ai-insights'),
                'ensure' => route('system.backtesting.ensure-coverage'),
                'status' => route('system.backtesting.coverage-status'),
            ],
        ];
    }

    /**
     * The client re-groups (USDT/USDC first), so a flat list with `quote` on
     * each row is all it needs. Each token pre-fills the config form on select.
     *
     * @param  iterable<iterable<array<string, mixed>>>  $symbolGroups
     * @return array<int, array<string, mixed>>
     */
    private function flatten(iterable $symbolGroups): array
    {
        $rows = [];

        foreach ($symbolGroups as $group) {
            foreach ($group as $token) {
                $rows[] = $this->row($token);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $token
     * @return array<string, mixed>
     */
    private function row(array $token): array
    {
        $multipliers = $token['limit_quantity_multipliers'] ?? null;

        if (is_string($multipliers)) {
            $decoded = json_decode($multipliers, true);
            $multipliers = is_array($decoded) ? $decoded : null;
        }

        return [
            'id' => $token['id'],
            // Listings of one token share this; a decision covers them all.
            'symbolId' => $token['symbol_id'],
            'token' => $token['token'],
            'img' => $token['image_url'] ?? null,
            'quote' => $token['quote'],
            'exchange' => ucfirst((string) $token['exchange']),
            'rank' => $token['cmc_ranking'],
            'cat' => $token['cmc_category'] ?? '',
            'gapL' => $this->text($token['percentage_gap_long']),
            'gapS' => $this->text($token['percentage_gap_short']),
            'orders' => $token['total_limit_orders'],
            'mult' => is_array($multipliers) ? implode(',', $multipliers) : '',
            // 'pending' means not reviewed yet, the same as no status.
            'status' => in_array($token['backtesting_review_status'], [null, '', 'pending'], true) ? null : $token['backtesting_review_status'],
            'decidedAt' => $token['backtesting_reviewed_at'] ?? null,
            // The configuration currently live on the token — what the
            // standing decision was actually taken against.
            'liveTp' => $this->text($token['profit_percentage']),
            'liveSl' => $this->text($token['stop_market_percentage']),
            'direction' => $token['direction'],
            'immediateTradeable' => $token['is_immediately_tradeable'],
        ];
    }

    private function text(mixed $value): string
    {
        return $value !== null ? (string) $value : '';
    }
}
