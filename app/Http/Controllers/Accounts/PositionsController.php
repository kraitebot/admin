<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounts\PositionComparisonRequest;
use App\Http\Requests\Accounts\PositionHistoryRequest;
use App\Services\Positions\PositionDriftReconciler;
use App\Services\Positions\PositionHistoryBuilder;
use App\Services\Positions\PositionsPageBuilder;
use App\Services\Positions\PositionsPageSummary;
use App\Support\Accounts\ConnectivityDrafts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Kraite\Core\Models\Account;

final class PositionsController extends Controller
{
    public function index(PositionsPageBuilder $page, PositionsPageSummary $summary): View
    {
        return view('accounts.positions', $summary->apply($page->build($this->indexAccountModels())));
    }

    /** @return Collection<int, Account> */
    private function indexAccountModels(): Collection
    {
        return Account::with('apiSystem', 'user')
            ->where('user_id', Auth::id())
            ->tap(ConnectivityDrafts::exclude(...))
            ->orderBy('user_id')
            ->orderBy('name')
            ->get();
    }

    public function history(PositionHistoryRequest $request, PositionHistoryBuilder $history): JsonResponse
    {
        return response()->json($history->page(
            $this->ownedAccount($request->integer('account_id')),
            (int) $request->input('page', 1),
            (int) $request->input('per_page', 25),
        ));
    }

    public function data(PositionComparisonRequest $request, PositionDriftReconciler $reconciler): JsonResponse
    {
        return response()->json($reconciler->report($this->ownedAccount($request->integer('account_id'))));
    }

    private function ownedAccount(int $accountId): Account
    {
        return Account::with('apiSystem')
            ->where('id', $accountId)
            ->where('user_id', Auth::id())
            ->firstOrFail();
    }
}
