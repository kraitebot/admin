<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ForbiddenHostname;

/**
 * Applies a finished connectivity test to the real account. Everything is
 * decided from the locked rows, so two saves, or a save racing a stop, cannot
 * act on a stale picture.
 */
final class TestedCredentialsApplier
{
    /** @param array{api_key?: string|null, api_secret?: string|null, passphrase?: string|null} $replacement */
    public function apply(int $accountId, int $draftId, array $replacement, bool $allConnected): void
    {
        DB::transaction(function () use ($accountId, $draftId, $replacement, $allConnected): void {
            $account = Account::with('apiSystem')->lockForUpdate()->findOrFail($accountId);
            $draft = Account::query()->lockForUpdate()->find($draftId);
            if (! $draft instanceof Account || ! ConnectivityDrafts::isDraftFor($draft, $account)) {
                $this->refuse('Run a connection test before saving these API keys.');
            }

            $exchange = AccountCredentials::exchangeOf($account);
            if (AccountCredentials::hasInput($replacement)) {
                if (! AccountCredentials::isHeldBy($draft, $exchange, $replacement)) {
                    $this->refuse('The API keys changed after the test. Test the new keys before saving.');
                }
                $account->all_credentials = AccountCredentials::columns($exchange, $replacement);
            } else {
                if (! AccountCredentials::isComplete($account)) {
                    $this->refuse('This account has no saved API credentials to apply.');
                }
                if (! AccountCredentials::isHeldBy($draft, $exchange, AccountCredentials::stored($account))) {
                    $this->refuse('The saved API credentials changed during the test. Test them again.');
                }
            }

            $account->forceFill(AccountTradingReadiness::afterTest($account, $allConnected))->save();
            if ($allConnected) {
                $this->clearConnectivityBans($account);
            }
            ConnectivityDrafts::discard($draft);
            ConnectivityDrafts::purge($account);
        });

        Cache::forget(ExchangeQuoteLookup::cacheKey($accountId));
    }

    private function clearConnectivityBans(Account $account): void
    {
        ForbiddenHostname::query()
            ->where('account_id', $account->id)
            ->where('api_system_id', $account->api_system_id)
            ->whereIn('type', [ForbiddenHostname::TYPE_IP_NOT_WHITELISTED, ForbiddenHostname::TYPE_ACCOUNT_BLOCKED])
            ->delete();
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['tested_block_uuid' => $message]);
    }
}
