<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Accounts\ConnectivityDrafts;
use App\Http\Requests\ProjectionMonthRequest;
use App\Services\ProjectionsPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\Financial\ReportingDay;

final class ProjectionsController extends Controller
{
    public function index(): View
    {
        $accounts = Account::with(['apiSystem', 'user'])
            ->tap(ConnectivityDrafts::exclude(...))
            ->where('user_id', Auth::id())
            ->orderBy('user_id')
            ->orderBy('name')
            ->get()
            ->map(fn (Account $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'exchange' => $a->apiSystem?->name ?? 'Unknown',
                'owner' => $a->user?->name ?? 'Unknown',
            ]);

        // First-run gate: projections are built from realized revenue — an
        // account that has never traded has nothing to project. On any query
        // failure default to SHOWING the page (the data feed degrades on its
        // own) rather than hiding it behind the first-run screen.
        return view('projections', [
            'accounts' => $accounts,
            'noPositions' => $this->hasNoPositions(),
        ]);
    }

    /**
     * Per-month feed for the projections calendar. Returns:
     *  - `actuals`     : map of YYYY-MM-DD → exchange-reported net PnL from
     *                    positions closed on that day.
     *  - `current_wallet`: latest `total_wallet_balance` for the account.
     *  - `realized_roi_pct`: what the viewed month has actually returned —
     *                    its daily rates chained (time-weighted), so a
     *                    deposit inside the month never reads as a gain.
     *  - `investment_basis`: auto-assessed personal capital still funding
     *                    the account, plus PnL-coverage metadata.
     *  - `scenarios`   : pessimistic / neutral / optimistic *daily*
     *                    percentages, computed from the **current calendar
     *                    month** to-date (independent of which month the
     *                    operator is currently viewing).
     *  - `today`       : server-side today (YYYY-MM-DD) so the frontend
     *                    paints past vs future cells against an authoritative
     *                    boundary instead of the browser's clock.
     */
    public function data(ProjectionMonthRequest $request, ProjectionsPresenter $presenter): JsonResponse
    {
        $account = Account::query()
            ->where('id', $request->validated('account_id'))
            ->where('user_id', Auth::id())
            ->firstOrFail();

        return response()->json($presenter->calendar(
            $account,
            (int) $request->validated('year'),
            (int) $request->validated('month'),
            CarbonImmutable::now(),
        ));
    }

    public function yearly(): View
    {
        return view('projections.yearly', [
            'noPositions' => $this->hasNoPositions(),
        ]);
    }

    public function yearlyData(ProjectionsPresenter $presenter): JsonResponse
    {
        // `incomes_synced_from` comes along deliberately: the financial engine
        // reads it off the account to decide whether a window can be built
        // from the exchange income ledger, and an account hydrated without it
        // would quietly fall back to close-day figures.
        $accounts = Account::query()
            ->tap(ConnectivityDrafts::exclude(...))
            ->where('user_id', Auth::id())
            ->get(['id', 'incomes_synced_from']);

        return response()->json($presenter->yearly(
            $accounts,
            ReportingDay::forUser(Auth::user()),
            CarbonImmutable::now(),
            years: 5,
        ));
    }

    private function hasNoPositions(): bool
    {
        return rescue(fn (): bool => ! Position::query()
            ->whereIn(
                'account_id',
                Account::where('user_id', Auth::id())->select('id'),
            )
            ->exists(), false);
    }
}
