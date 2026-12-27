<?php

declare(strict_types=1);

namespace App\Services\Backtesting;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\ExchangeSymbol;

/**
 * The real-money gate: approving enables the token and writes the tested
 * settings; rejecting only records the decision.
 *
 * @phpstan-type ValidatedInput array<string, scalar|null>
 */
final class BacktestApprovalService
{
    /**
     * The row and the copies the core observer makes onto sibling listings are
     * written together or not at all.
     *
     * @param  ValidatedInput  $validated
     * @return array<string, scalar|null>
     */
    public function decide(array $validated, ?Model $actor = null): array
    {
        $symbol = DB::transaction(function () use ($validated): ExchangeSymbol {
            $symbol = ExchangeSymbol::query()
                ->notRenamed()
                ->lockForUpdate()
                ->findOrFail((int) $validated['exchange_symbol_id']);

            $this->applyApprovalDecision($symbol, $validated, (bool) $validated['approve']);
            $symbol->save();

            return $symbol;
            // Two decisions on listings of one token lock them in opposite
            // order; the one the database drops is taken again.
        }, attempts: 3);

        // Who decided on a real-money token. The decision is already saved, so
        // a failing audit write is reported rather than undoing it.
        rescue(fn () => $symbol->modelLog(
            eventType: 'backtesting_approval_updated',
            metadata: ['approved' => (bool) $validated['approve']],
            relatable: $actor,
        ), report: true);

        return $this->approvalPayload($symbol);
    }

    /**
     * @param  ValidatedInput  $validated
     */
    private function applyApprovalDecision(ExchangeSymbol $symbol, array $validated, bool $approve): void
    {
        $symbol->setAttribute('was_backtesting_approved', $approve);
        $symbol->setAttribute('backtesting_review_status', $approve ? 'approved' : 'rejected');
        $symbol->setAttribute('backtesting_reviewed_at', now());

        if ($approve) {
            $this->applyApprovedConfiguration($symbol, $validated);
        }
    }

    /**
     * @param  ValidatedInput  $validated
     */
    private function applyApprovedConfiguration(ExchangeSymbol $symbol, array $validated): void
    {
        $symbol->is_manually_enabled = true;

        if (isset($validated['gap_long_percent'])) {
            $symbol->percentage_gap_long = (float) $validated['gap_long_percent'];
        }
        if (isset($validated['gap_short_percent'])) {
            $symbol->percentage_gap_short = (float) $validated['gap_short_percent'];
        }
        if (isset($validated['tp_percent'])) {
            $symbol->profit_percentage = (float) $validated['tp_percent'];
        }
        if (isset($validated['sl_percent'])) {
            $symbol->stop_market_percentage = (float) $validated['sl_percent'];
        }
    }

    /**
     * @return array<string, scalar|null>
     */
    private function approvalPayload(ExchangeSymbol $symbol): array
    {
        return [
            'ok' => true,
            'was_backtesting_approved' => $symbol->was_backtesting_approved,
            'backtesting_review_status' => $symbol->backtesting_review_status,
            'backtesting_reviewed_at' => optional($symbol->backtesting_reviewed_at)->toIso8601String(),
            'percentage_gap_long' => $symbol->percentage_gap_long,
            'percentage_gap_short' => $symbol->percentage_gap_short,
            'profit_percentage' => $symbol->profit_percentage,
            'stop_market_percentage' => $symbol->stop_market_percentage,
        ];
    }
}
