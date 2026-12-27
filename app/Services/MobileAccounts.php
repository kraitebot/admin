<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Accounts\ConnectivityDrafts;
use Illuminate\Database\Eloquent\Collection;
use Kraite\Core\Models\Account;

/** The accounts a mobile screen lists, the one it shows and how each is sent. */
final class MobileAccounts
{
    /** @return Collection<int, Account> */
    public function ownedBy(int $userId): Collection
    {
        return Account::query()
            ->with(['apiSystem', 'user.subscription'])
            ->tap(ConnectivityDrafts::exclude(...))
            ->where('user_id', $userId)
            ->orderBy('name')
            ->get();
    }

    /**
     * The asked-for account, or the first one. An id outside the list is a 404.
     *
     * @param  Collection<int, Account>  $accounts
     */
    public function selected(Collection $accounts, mixed $accountId): ?Account
    {
        if ($accountId === null) {
            return $accounts->first();
        }

        return $accounts->firstWhere('id', (int) $accountId) ?? abort(404);
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<int, array{id: int, name: string, exchange: string, is_trading: bool}>
     */
    public function payload(Collection $accounts): array
    {
        return $accounts->map(fn (Account $account): array => [
            'id' => $account->id,
            'name' => $account->name,
            'exchange' => $account->apiSystem?->name ?? 'Unknown',
            'is_trading' => $account->isReadyToTrade(),
        ])->values()->all();
    }
}
