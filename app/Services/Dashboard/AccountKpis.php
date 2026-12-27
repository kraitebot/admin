<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Account;
use Kraite\Core\Support\Financial\AccountFinancials;
use Kraite\Core\Support\Financial\Window;

/**
 * Portfolio, realised result, exposure and balance figures of one account.
 *
 * @phpstan-import-type PositionPayload from PositionCards
 */
class AccountKpis
{
    /**
     * KPI strip — real numbers only:
     *
     *  - Portfolio value: latest wallet snapshot + the recent snapshot
     *    series for the sparkline. Its 24h delta is trade-driven, not
     *    wallet-driven, so transferred money never reads as a gain.
     *  - P&L today / 30d: realized trade PnL via AccountFinancials (the
     *    same engine Projections and the marketing site read), so the
     *    dashboard can never disagree with them. 30d carries a sparkline
     *    of the cumulative daily realized series.
     *  - Open positions: count + long/short split from the live payload.
     *
     * @param  array<int, PositionPayload>  $positions
     * @return array<string, mixed>
     */
    public function kpis(Account $account, array $positions): array
    {
        $financials = new AccountFinancials($account);
        $now = CarbonImmutable::now();

        return [
            ...$this->portfolioKpis($account, $financials, $now),
            ...$this->realizedKpis($financials, $now),
            ...$this->positionCountKpis($positions),
        ];
    }

    /** @return array{balance: ?string, balance_delta_24h_pct: ?float, balance_spark: array<int, float>} */
    private function portfolioKpis(Account $account, AccountFinancials $financials, CarbonImmutable $now): array
    {
        $series = $this->balanceSeries($account);
        $balance = $series === [] ? null : end($series);
        $dayAgo = $this->balanceDayAgo($account, $now);
        $pnl24h = $financials->realizedDelta(Window::between($now->subDay(), $now));

        return [
            'balance' => $balance !== null ? number_format($balance, 2, '.', '') : null,
            'balance_delta_24h_pct' => $this->balanceDelta24hPct($pnl24h, $dayAgo),
            'balance_spark' => $series,
        ];
    }

    /** @return array<int, float> */
    private function balanceSeries(Account $account): array
    {
        return $this->walletSnapshots($account)
            ->limit(30)
            ->pluck('total_wallet_balance')
            ->reverse()
            ->map(fn ($value): float => (float) $value)
            ->values()
            ->all();
    }

    private function balanceDayAgo(Account $account, CarbonImmutable $now): int|float|string|null
    {
        return $this->walletSnapshots($account)
            ->where('created_at', '<=', $now->subDay())
            ->value('total_wallet_balance');
    }

    /** Recorded wallet balances, newest first. */
    private function walletSnapshots(Account $account): Builder
    {
        return DB::table('account_balance_history')
            ->where('account_id', $account->id)
            ->whereNotNull('total_wallet_balance')
            ->whereNotNull('created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function balanceDelta24hPct(?string $pnl24h, int|float|string|null $dayAgo): ?float
    {
        if ($pnl24h === null || ! Format::isPositiveNumber($dayAgo)) {
            return null;
        }

        return round((float) bcmul(bcdiv($pnl24h, (string) $dayAgo, 8), '100', 4), 2);
    }

    /** @return array{pnl_today: ?string, pnl_today_pct: ?float, pnl_yesterday: ?string, pnl_30d: ?string, pnl_30d_pct: ?float, pnl_30d_spark: array<int, float>} */
    private function realizedKpis(AccountFinancials $financials, CarbonImmutable $now): array
    {
        $basis = $financials->reportingDay();
        $todayWindow = Window::today($now, $basis);
        $yesterdayWindow = Window::between(
            $todayWindow->start->subDay(),
            $todayWindow->end->subDay(),
        );
        $monthWindow = Window::lastDays(30, $now, $basis);

        $pnlToday = $financials->realizedDelta($todayWindow);
        $pnlYesterday = $financials->realizedDelta($yesterdayWindow);
        $pnl30d = $financials->realizedDelta($monthWindow);
        $roi30dPct = $financials->realizedRoiPct($monthWindow);

        return [
            'pnl_today' => $pnlToday !== null ? number_format((float) $pnlToday, 2, '.', '') : null,
            'pnl_today_pct' => $this->pnlPercentage($pnlToday, $financials->startWallet($todayWindow)),
            'pnl_yesterday' => $pnlYesterday !== null ? bcround($pnlYesterday, precision: 2) : null,
            'pnl_30d' => $pnl30d !== null ? number_format((float) $pnl30d, 2, '.', '') : null,
            'pnl_30d_pct' => $roi30dPct !== null ? round($roi30dPct, 2) : null,
            'pnl_30d_spark' => $this->cumulativeRevenueSpark($financials->dailyRevenues($monthWindow)),
        ];
    }

    private function pnlPercentage(?string $pnl, ?string $start): ?float
    {
        if ($pnl === null || $start === null || bccomp($start, '0', 8) <= 0) {
            return null;
        }

        return round((float) bcmul(bcdiv($pnl, $start, 8), '100', 4), 2);
    }

    /**
     * @param  array<string, string>  $revenues
     * @return array<int, float>
     */
    private function cumulativeRevenueSpark(array $revenues): array
    {
        $cumulative = 0.0;
        $spark = [];

        foreach ($revenues as $delta) {
            $cumulative += (float) $delta;
            $spark[] = round($cumulative, 2);
        }

        return $spark;
    }

    /**
     * @param  array<int, PositionPayload>  $positions
     * @return array<string, int>
     */
    private function positionCountKpis(array $positions): array
    {
        $longCount = count(array_filter($positions, fn (array $position): bool => $position['direction'] === 'LONG'));

        return [
            'open_count' => count($positions),
            'long_count' => $longCount,
            'short_count' => count($positions) - $longCount,
        ];
    }

    /**
     * @param  array<int, PositionPayload>  $positions
     * @return array<string, mixed>
     */
    public function webKpis(Account $account, array $positions): array
    {
        $kpis = $this->kpis($account, $positions);

        return [
            ...$kpis,
            ...$this->openPositionKpis($positions, $kpis['balance']),
        ];
    }

    /**
     * @param  array<int, PositionPayload>  $positions
     * @return array{
     *     open_long_max_pain_total: ?string,
     *     open_long_max_pain_pct: ?float,
     *     open_short_max_pain_total: ?string,
     *     open_short_max_pain_pct: ?float,
     *     open_positions_pnl: ?string
     * }
     */
    public function openPositionKpis(array $positions, ?string $portfolioBalance): array
    {
        $summary = $this->summarizeOpenPositions($positions);

        $longMaxPain = $this->maxPainSummary(
            $summary['max_pain_totals']['LONG'],
            $summary['complete_max_pain']['LONG'],
            $portfolioBalance,
        );
        $shortMaxPain = $this->maxPainSummary(
            $summary['max_pain_totals']['SHORT'],
            $summary['complete_max_pain']['SHORT'],
            $portfolioBalance,
        );

        return [
            'open_long_max_pain_total' => $longMaxPain['total'],
            'open_long_max_pain_pct' => $longMaxPain['percentage'],
            'open_short_max_pain_total' => $shortMaxPain['total'],
            'open_short_max_pain_pct' => $shortMaxPain['percentage'],
            'open_positions_pnl' => $summary['complete_pnl']
                ? bcround($summary['pnl'], precision: 2)
                : null,
        ];
    }

    /**
     * @param  array<int, PositionPayload>  $positions
     * @return array{
     *     max_pain_totals: array{LONG: numeric-string, SHORT: numeric-string},
     *     complete_max_pain: array{LONG: bool, SHORT: bool},
     *     pnl: string,
     *     complete_pnl: bool
     * }
     */
    private function summarizeOpenPositions(array $positions): array
    {
        $maxPainTotals = ['LONG' => '0', 'SHORT' => '0'];
        $completeMaxPain = ['LONG' => true, 'SHORT' => true];
        $pnl = '0';
        $completePnl = true;

        foreach ($positions as $position) {
            $this->accumulateMaxPain($position, $maxPainTotals, $completeMaxPain);
            $this->accumulatePositionPnl($position, $pnl, $completePnl);
        }

        return [
            'max_pain_totals' => $maxPainTotals,
            'complete_max_pain' => $completeMaxPain,
            'pnl' => $pnl,
            'complete_pnl' => $completePnl,
        ];
    }

    /**
     * @param  array{direction?: string|null, max_pain?: int|float|string|null, pnl?: string|null}  $position
     * @param  array{LONG: numeric-string, SHORT: numeric-string}  $totals
     * @param  array{LONG: bool, SHORT: bool}  $complete
     */
    private function accumulateMaxPain(array $position, array &$totals, array &$complete): void
    {
        $direction = $position['direction'] ?? null;

        if (! is_string($direction)) {
            $this->markMaxPainIncomplete($complete);

            return;
        }

        if (! isset($totals[$direction])) {
            $this->markMaxPainIncomplete($complete);

            return;
        }

        $maxPain = Format::numericString($position['max_pain'] ?? null);
        if ($maxPain === null) {
            $complete[$direction] = false;

            return;
        }

        $total = Format::numericString($totals[$direction]);
        if ($total === null) {
            $this->markMaxPainIncomplete($complete);

            return;
        }

        $totals[$direction] = bcadd($total, $maxPain, scale: 8);
    }

    /** @param array{LONG: bool, SHORT: bool} $complete */
    private function markMaxPainIncomplete(array &$complete): void
    {
        $complete['LONG'] = false;
        $complete['SHORT'] = false;
    }

    /** @param  array{direction?: string|null, max_pain?: int|float|string|null, pnl?: string|null}  $position */
    private function accumulatePositionPnl(array $position, string &$pnl, bool &$complete): void
    {
        $value = Format::numericString($position['pnl'] ?? null);

        $currentPnl = Format::numericString($pnl);
        if ($value !== null && $currentPnl !== null) {
            $pnl = bcadd($currentPnl, $value, scale: 8);

            return;
        }

        $complete = false;
    }

    /**
     * @return array{total: ?string, percentage: ?float}
     */
    private function maxPainSummary(string $total, bool $isComplete, ?string $portfolioBalance): array
    {
        if (! $isComplete) {
            return $this->emptyMaxPainSummary();
        }

        $numericTotal = Format::numericString($total);
        if ($numericTotal === null) {
            return $this->emptyMaxPainSummary();
        }

        $percentage = null;
        if ($portfolioBalance !== null && bccomp($portfolioBalance, '0', scale: 8) > 0) {
            $percentage = (float) bcround(
                bcmul(bcdiv($numericTotal, $portfolioBalance, scale: 8), '100', scale: 4),
                precision: 2,
            );
        }

        return [
            'total' => bcround($numericTotal, precision: 2),
            'percentage' => $percentage,
        ];
    }

    /** @return array{total: null, percentage: null} */
    private function emptyMaxPainSummary(): array
    {
        return ['total' => null, 'percentage' => null];
    }

    /**
     * Account-level KPIs for the top strip — sourced from the latest
     * `account_balance_history` snapshot (ingestion writes it on each
     * exchange balance poll). Drawdown is the deepest fall of
     * `total_margin_balance` below the highest value reached before it, so
     * it tracks the worst-case dent operators care about.
     *
     * @return array<string, mixed>
     */
    public function accountMetrics(Account $account): array
    {
        $latest = $this->walletSnapshots($account)
            ->first(['total_wallet_balance', 'total_unrealized_profit', 'total_maintenance_margin', 'total_margin_balance']);

        if (! $latest) {
            return [
                'balance' => null, 'pnl' => null, 'drawdown_pct' => null, 'margin_ratio' => null,
                'is_stub' => true,
            ];
        }

        $marginRatio = $this->marginRatio($latest);
        $drawdownPct = $this->historicalDrawdown($account);

        return [
            'balance' => number_format((float) $latest->total_wallet_balance, 2, '.', ''),
            'pnl' => number_format((float) $latest->total_unrealized_profit, 2, '.', ''),
            'drawdown_pct' => $drawdownPct,
            'margin_ratio' => $marginRatio,
            'is_stub' => false,
        ];
    }

    private function marginRatio(\stdClass $latest): ?string
    {
        $marginBalance = (string) ($latest->total_margin_balance ?? '0');
        $maintMargin = (string) ($latest->total_maintenance_margin ?? '0');

        if (! is_numeric($marginBalance) || bccomp($marginBalance, '0', 16) <= 0) {
            return null;
        }

        return number_format((float) bcmul(bcdiv($maintMargin, $marginBalance, 6), '100', 4), 2, '.', '');
    }

    private function historicalDrawdown(Account $account): ?string
    {
        $history = DB::table('account_balance_history')
            ->where('account_id', $account->id)
            ->whereNotNull('total_margin_balance')
            ->select('total_margin_balance')
            ->selectRaw('MAX(total_margin_balance) OVER (ORDER BY created_at, id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS peak');

        $deepestFall = DB::query()
            ->fromSub($history, 'balance_history')
            ->where('peak', '>', 0)
            ->selectRaw('MAX((peak - total_margin_balance) * 100.0 / peak) AS fall_pct')
            ->value('fall_pct');

        return $deepestFall === null ? null : number_format((float) $deepestFall, 2, '.', '');
    }
}
