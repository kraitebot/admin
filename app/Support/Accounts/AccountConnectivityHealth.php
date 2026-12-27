<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Support\Collection;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ForbiddenHostname;
use Kraite\Core\Models\Server;

/**
 * How reachable an account is from the Kraite servers, read from the stored
 * bans and disable reason. No exchange call is made.
 */
final class AccountConnectivityHealth
{
    /**
     * @param  Collection<int, Account>  $accounts
     * @return Collection<int, ForbiddenHostname>
     */
    public function activeBans(Collection $accounts): Collection
    {
        $apiSystemIds = $accounts->pluck('api_system_id')->filter()->unique()->values();
        $accountIds = $accounts->pluck('id')->filter()->unique()->values();

        if ($apiSystemIds->isEmpty() || $accountIds->isEmpty()) {
            return collect();
        }

        return ForbiddenHostname::query()
            ->whereIn('api_system_id', $apiSystemIds)
            ->where(static function ($query) use ($accountIds): void {
                $query->whereIn('account_id', $accountIds)->orWhereNull('account_id');
            })
            ->where(static function ($query): void {
                $query->whereNull('forbidden_until')->orWhere('forbidden_until', '>', now());
            })
            ->get();
    }

    /**
     * @param  Collection<int, ForbiddenHostname>  $activeBans
     * @param  Collection<int, Server>  $servers
     * @return array{kind: string, label: string, blocked_servers: int, total_servers: int}
     */
    public function for(Account $account, Collection $activeBans, Collection $servers): array
    {
        $totalServers = $servers->count();
        if (AccountTradingReadiness::isStoppedByEngine($account)) {
            return $this->result('critical', 'Trading stopped: no safe server route', 0, $totalServers);
        }
        if (! AccountCredentials::isComplete($account)) {
            return $this->result('unconfigured', 'Not connected', 0, $totalServers);
        }
        if ($totalServers === 0) {
            return $this->result('unconfigured', 'No eligible servers configured', 0, 0);
        }

        $accountBans = $activeBans->filter(
            static fn (ForbiddenHostname $ban): bool => (int) $ban->api_system_id === (int) $account->api_system_id
                && ($ban->account_id === null || (int) $ban->account_id === (int) $account->id),
        );
        $blocked = $this->blockedServerCount($accountBans, $servers);
        $accountBlocked = $accountBans->contains(
            static fn (ForbiddenHostname $ban): bool => $ban->type === ForbiddenHostname::TYPE_ACCOUNT_BLOCKED,
        );

        if ($accountBlocked || $blocked > 0 || AccountTradingReadiness::hasFailedTest($account)) {
            $label = $blocked > 0
                ? sprintf('%d of %d servers blocked', $blocked, $totalServers)
                : 'Connectivity degraded';

            return $this->result('degraded', $label, $blocked, $totalServers);
        }

        return $this->result('healthy', 'No active server blocks', 0, $totalServers);
    }

    /**
     * @param  Collection<int, ForbiddenHostname>  $accountBans
     * @param  Collection<int, Server>  $servers
     */
    private function blockedServerCount(Collection $accountBans, Collection $servers): int
    {
        return $accountBans
            ->whereIn('type', [
                ForbiddenHostname::TYPE_IP_NOT_WHITELISTED,
                ForbiddenHostname::TYPE_IP_RATE_LIMITED,
                ForbiddenHostname::TYPE_IP_BANNED,
            ])
            ->pluck('ip_address')
            ->intersect($servers->pluck('ip_address')->filter()->unique())
            ->unique()
            ->count();
    }

    /** @return array{kind: string, label: string, blocked_servers: int, total_servers: int} */
    private function result(string $kind, string $label, int $blockedServers, int $totalServers): array
    {
        return [
            'kind' => $kind,
            'label' => $label,
            'blocked_servers' => $blockedServers,
            'total_servers' => $totalServers,
        ];
    }
}
