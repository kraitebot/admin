<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Accounts\ConnectivityDrafts;
use App\Support\Accounts\ConnectivityPayload;
use App\Services\Dashboard\Candles;
use App\Services\Dashboard\DashboardPayload;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\AccountIdRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\User as KraiteUser;
use Kraite\Core\Support\Connectivity\AccountServerConnectivityService;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardPayload $payload,
        private readonly Candles $candles,
    ) {}

    public function index(): View
    {
        $accountModels = Account::with(['apiSystem', 'user.subscription'])
            ->tap(ConnectivityDrafts::exclude(...))
            ->where('user_id', Auth::id())
            ->orderBy('user_id')
            ->orderBy('name')
            ->get();

        $accounts = $this->accountOptions($accountModels);

        // First paint renders the same payload the polling endpoint serves,
        // so the page never flashes empty and both paths share one shape.
        $initialAccount = $accountModels->first();

        return view('dashboard', [
            'accounts' => $accounts,
            'initialAccountId' => $initialAccount?->id,
            // Only the welcome card of a fresh registration names the trial.
            'trialDays' => session('registration_welcome')
                ? KraiteUser::query()->find(Auth::id())?->effectiveTrialDays() ?? 0
                : 0,
            'initialPayload' => $initialAccount ? $this->payload->web($initialAccount) : null,
            // The engine's configured spans, longest first — the same order
            // the direction dots render in, so the help text can name them
            // instead of describing them vaguely.
            'dotTimeframes' => $this->candles->dotTimeframes(),
        ]);
    }

    /**
     * Live tile feed for the dashboard. Scoped by owner — same 404 surface
     * whether the account doesn't exist or belongs to someone else, so
     * existence isn't leaked.
     */
    public function data(AccountIdRequest $request): JsonResponse
    {
        $account = Account::query()
            ->where('id', $request->input('account_id'))
            ->where('user_id', Auth::id())
            ->firstOrFail();

        return response()->json($this->payload->web($account));
    }

    /**
     * Fire the engine's connectivity workflow for one of the caller's OWN
     * accounts (saved credentials, one test per apiable server). Owner-scoped
     * exactly like data() — the core API route's policy gate expects the
     * core User model and rejects this app's authenticated user outright,
     * so the dashboard drives the service through this thin endpoint
     * instead. Polling reuses accounts.connectivity.status (same ownership
     * rule, no policy involved).
     */
    public function startConnectivity(AccountIdRequest $request, AccountServerConnectivityService $connectivity): JsonResponse
    {
        $account = Account::query()
            ->where('id', $request->input('account_id'))
            ->where('user_id', Auth::id())
            ->firstOrFail();

        return response()->json(ConnectivityPayload::forBrowser($connectivity->start($account)));
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Account>  $accounts
     * @return Collection<int, array{id: int, name: string, exchange: string, owner: string, is_trading: bool, disabled_reason: ?string}>
     */
    private function accountOptions(Collection $accounts): Collection
    {
        return $accounts->map(fn (Account $account): array => [
            'id' => $account->id,
            'name' => $account->name,
            'exchange' => $account->apiSystem?->name ?? 'Unknown',
            'owner' => $account->user?->name ?? 'Unknown',
            'is_trading' => $account->isReadyToTrade(),
            'disabled_reason' => $account->disabled_reason === null ? null : (string) $account->disabled_reason,
        ]);
    }
}
