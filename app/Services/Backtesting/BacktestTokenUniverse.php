<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use Illuminate\Support\Collection;
use Kraite\Core\Models\ExchangeSymbol;

/**
 * The tokens the backtesting console offers: every Binance listing that has not
 * been retired by an exchange rename.
 *
 * @phpstan-type SymbolRow array<string, scalar|null>
 */
final class BacktestTokenUniverse
{
    /**
     * Listings grouped by quote currency, with the stored defaults the UI
     * pre-fills into the form. Every listing is backtestable regardless of
     * enable/approval state so the operator can vet a token before promoting it.
     *
     * @return array<string, array<int, SymbolRow>>
     */
    public function groups(): array
    {
        $immediatelyTradeableIds = $this->immediatelyTradeableIds();
        $buckets = $this->groupSymbolRows($this->backtestableSymbolRows(), $immediatelyTradeableIds);

        return $this->orderSymbolGroups($buckets);
    }

    /**
     * @return Collection<int, int>
     */
    private function immediatelyTradeableIds(): Collection
    {
        return ExchangeSymbol::query()
            ->awaitingBacktestingApproval()
            ->pluck('exchange_symbols.id')
            ->flip();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function backtestableSymbolRows(): Collection
    {
        return ExchangeSymbol::query()
            ->notRenamed()
            ->join('symbols', 'symbols.id', '=', 'exchange_symbols.symbol_id')
            ->join('api_systems', 'api_systems.id', '=', 'exchange_symbols.api_system_id')
            ->where('api_systems.canonical', 'binance')
            ->orderByRaw('UPPER(COALESCE(exchange_symbols.token, symbols.token)) ASC')
            ->selectRaw('COALESCE(exchange_symbols.token, symbols.token) AS token')
            ->addSelect([
                'exchange_symbols.id',
                'exchange_symbols.symbol_id',
                'symbols.cmc_ranking',
                'symbols.cmc_category',
                'symbols.image_url',
                'exchange_symbols.quote',
                'api_systems.canonical as exchange',
                'exchange_symbols.percentage_gap_long',
                'exchange_symbols.percentage_gap_short',
                'exchange_symbols.total_limit_orders',
                'exchange_symbols.limit_quantity_multipliers',
                'exchange_symbols.was_backtesting_approved',
                'exchange_symbols.backtesting_review_status',
                'exchange_symbols.backtesting_reviewed_at',
                'exchange_symbols.profit_percentage',
                'exchange_symbols.stop_market_percentage',
                'exchange_symbols.direction',
            ])
            ->toBase()
            ->get();
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @param  Collection<int, int>  $immediatelyTradeableIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function groupSymbolRows(Collection $rows, Collection $immediatelyTradeableIds): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $q = mb_strtoupper((string) $row->quote);
            $buckets[$q][] = $this->formatSymbolRow($row, $immediatelyTradeableIds);
        }

        return $buckets;
    }

    /**
     * @param  Collection<int, int>  $immediatelyTradeableIds
     * @return SymbolRow
     */
    private function formatSymbolRow(\stdClass $row, Collection $immediatelyTradeableIds): array
    {
        return [
            'id' => (int) $row->id,
            'symbol_id' => (int) $row->symbol_id,
            'label' => $row->token, 'token' => $row->token,
            'cmc_ranking' => $row->cmc_ranking !== null ? (int) $row->cmc_ranking : null,
            'cmc_category' => $row->cmc_category,
            'image_url' => $row->image_url,
            'quote' => $row->quote,
            'exchange' => $row->exchange,
            'percentage_gap_long' => $row->percentage_gap_long,
            'percentage_gap_short' => $row->percentage_gap_short,
            'total_limit_orders' => $row->total_limit_orders,
            'limit_quantity_multipliers' => $row->limit_quantity_multipliers,
            'was_backtesting_approved' => (bool) $row->was_backtesting_approved,
            'backtesting_review_status' => $row->backtesting_review_status,
            'backtesting_reviewed_at' => $row->backtesting_reviewed_at,
            'profit_percentage' => $row->profit_percentage,
            'stop_market_percentage' => $row->stop_market_percentage,
            'direction' => $row->direction !== null ? mb_strtoupper((string) $row->direction) : null,
            'is_immediately_tradeable' => $immediatelyTradeableIds->has((int) $row->id),
        ];
    }

    /**
     * @param  array<string, array<int, SymbolRow>>  $buckets
     * @return array<string, array<int, SymbolRow>>
     */
    private function orderSymbolGroups(array $buckets): array
    {
        $ordered = [];
        foreach (['USDT', 'USDC'] as $primary) {
            if (! empty($buckets[$primary])) {
                $ordered[$primary] = $buckets[$primary];
                unset($buckets[$primary]);
            }
        }
        ksort($buckets);

        return $ordered + $buckets;
    }
}
