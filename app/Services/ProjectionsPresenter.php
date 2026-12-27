<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Kraite\Core\Models\Account;
use Kraite\Core\Support\Financial\AccountFinancials;
use Kraite\Core\Support\Financial\FleetFinancials;
use Kraite\Core\Support\Financial\ReportingDay;
use Kraite\Core\Support\Financial\Window;

/**
 * The projections payloads served to both the web pages and the mobile app,
 * so the two can never disagree on a day, a rate or a rounding.
 */
final class ProjectionsPresenter
{
    private const MONEY_PRECISION = 4;

    private const RATE_PRECISION = 6;

    public function __construct(private readonly YearlyProjectionPlanner $planner) {}

    /**
     * Round an exact decimal string without passing it through a float.
     *
     * @return ($value is null ? null : string)
     */
    public static function rounded(?string $value, int $precision): ?string
    {
        // Adding zero pads to the requested scale and drops the sign of a zero.
        return $value === null ? null : bcadd(bcround($value, $precision), '0', $precision);
    }

    /** @return array<string, mixed> */
    public function calendar(Account $account, int $year, int $month, CarbonImmutable $now): array
    {
        $financials = new AccountFinancials($account);

        // Calendar days, the month's edges and "today" all follow the day
        // basis the trader's exchange uses, so a close at 22:30 UTC lands on
        // the same square here as it does on their exchange statement.
        $dayBasis = $financials->reportingDay();

        // Midday, not midnight: a trader west of UTC would see 00:00 on the
        // 1st shifted back into the previous month, and the whole calendar
        // would silently render the wrong month.
        $monthWindow = Window::thisMonth(CarbonImmutable::create($year, $month, 1, 12), $dayBasis);

        $investmentBasis = $financials->investmentBasis();

        return [
            'account_id' => $account->id,
            'year' => $year,
            'month' => $month,
            'actuals' => array_map(
                static fn (string $delta): string => self::rounded($delta, self::MONEY_PRECISION),
                $financials->dailyRevenues($monthWindow),
            ),
            'current_wallet' => $investmentBasis['current_wallet'],
            'month_start_wallet' => $financials->startWallet($monthWindow),
            'realized_roi_pct' => $financials->realizedRoiPct($monthWindow),
            // Scenario rates always come from the current month, whichever
            // month is being viewed.
            'scenarios' => $this->scenarios($financials->scenarios(Window::thisMonth($now, $dayBasis))),
            'investment_basis' => $this->investmentBasis($investmentBasis),
            'today' => $dayBasis->dateOf($now),
            'utc_offset_minutes' => $dayBasis->offsetMinutes,
            'day_basis_label' => $dayBasis->label(),
        ];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<string, mixed>
     */
    public function yearly(Collection $accounts, ReportingDay $dayBasis, CarbonImmutable $now, int $years): array
    {
        $financials = new FleetFinancials($accounts, $dayBasis);
        $scenarios = $financials->scenarios(Window::thisMonth($now, $dayBasis));
        $currentWallet = $financials->totalCurrentWallet();

        return [
            'account_count' => $financials->count(),
            'current_wallet' => $currentWallet,
            'days_observed' => $scenarios['days_observed'],
            'today' => $dayBasis->dateOf($now),
            'outlook' => $this->planner->plan(
                currentWallet: $currentWallet,
                scenarios: $scenarios,
                now: $dayBasis->startOfLocalDay($now),
                years: $years,
            ),
        ];
    }

    /**
     * 6-decimal rate strings plus a `days_with_revenue` companion count, the
     * shape the web calendar and the phone both read.
     *
     * @param  array{pessimistic_pct: ?string, neutral_pct: ?string, optimistic_pct: ?string, days_observed: int}  $scenarios
     * @return array<string, string|int|null>
     */
    private function scenarios(array $scenarios): array
    {
        return [
            'pessimistic_pct' => self::rounded($scenarios['pessimistic_pct'], self::RATE_PRECISION),
            'neutral_pct' => self::rounded($scenarios['neutral_pct'], self::RATE_PRECISION),
            'optimistic_pct' => self::rounded($scenarios['optimistic_pct'], self::RATE_PRECISION),
            'days_observed' => $scenarios['days_observed'],
            'days_with_revenue' => $scenarios['days_observed'],
        ];
    }

    /**
     * @param  array{amount: ?string, current_wallet: ?string, known_realized_pnl: string, tracking_started_at: ?string, tracking_ended_at: ?string, closed_positions: int, missing_pnl_positions: int, is_complete: bool}  $basis
     * @return array{amount: ?string, known_realized_pnl: ?string, tracking_started_at: ?string, tracking_ended_at: ?string, closed_positions: int, missing_pnl_positions: int, is_complete: bool}
     */
    private function investmentBasis(array $basis): array
    {
        return [
            'amount' => self::rounded($basis['amount'], self::MONEY_PRECISION),
            'known_realized_pnl' => self::rounded($basis['known_realized_pnl'], self::MONEY_PRECISION),
            'tracking_started_at' => $basis['tracking_started_at'],
            'tracking_ended_at' => $basis['tracking_ended_at'],
            'closed_positions' => $basis['closed_positions'],
            'missing_pnl_positions' => $basis['missing_pnl_positions'],
            'is_complete' => $basis['is_complete'],
        ];
    }
}
