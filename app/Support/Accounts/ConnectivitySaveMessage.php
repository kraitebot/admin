<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Kraite\Core\Models\Account;

/** The sentence a trader reads after applying a connectivity test. */
final class ConnectivitySaveMessage
{
    public static function for(Account $account, bool $usedSavedCredentials, bool $allConnected, bool $subscriptionActive): string
    {
        $lead = $usedSavedCredentials ? 'Connectivity result applied.' : 'API keys saved.';

        return match (true) {
            ! $allConnected => $usedSavedCredentials
                ? "{$lead} Trading stays disabled until every Kraite server connects."
                : "{$lead} Trading stays disabled until connectivity succeeds from every Kraite server.",
            ! $account->is_active => "{$lead} Every server connected, but this account remains inactive.",
            ! $subscriptionActive => "{$lead} The connection is ready, but an inactive subscription prevents new positions.",
            (bool) $account->can_trade => "{$lead} Trading is enabled for this account.",
            default => "{$lead} The connection is ready. Trading stays off until you turn it on.",
        };
    }
}
