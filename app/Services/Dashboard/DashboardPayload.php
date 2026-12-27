<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Kraite\Core\Models\Account;
use Kraite\Core\Support\Connectivity\AccountServerConnectivityService;
use Kraite\Core\Support\Financial\DayBasisLocationHint;

/**
 * The dashboard payloads of one account, shared by the web page and the phone.
 */
class DashboardPayload
{
    public function __construct(
        private readonly PositionCards $positionCards,
        private readonly AccountKpis $accountKpis,
        private readonly BtcStrip $btcStrip,
        private readonly RegimeBadge $regimeBadge,
        private readonly ActivityFeed $activityFeed,
    ) {}

    /**
     * Full dashboard payload for one account — shared by the first paint
     * (index) and the polling endpoint (data) so both render one shape.
     *
     * @return array<string, mixed>
     */
    public function web(Account $account): array
    {
        $positions = $this->positionCards->openPositions($account);

        return [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'exchange' => $account->apiSystem?->name ?? 'Unknown',
                'is_trading' => $account->isReadyToTrade(),
            ],
            'metrics' => $this->accountKpis->accountMetrics($account),
            'kpis' => $this->accountKpis->webKpis($account, $positions),
            'btc' => $this->btcStrip->btcStrip(),
            'bscs' => $this->regimeBadge->bscsBadge($account),
            'last_position_closed_at' => $this->lastPositionClosedAt($account),
            'positions' => $positions,
            'activity' => $this->activityFeed->activityFeed($account),
            'connectivity_servers' => $this->connectivityServers(),
            'day_basis_hint' => $this->dayBasisHint(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * A one-time offer to move the trading day basis after the trader shows up
     * in a different country. Never changes anything on its own — the basis is
     * there to match their exchange, which does not travel with them.
     *
     * The country comes from the CDN edge, which sees the real client IP; the
     * origin only ever sees Cloudflare's.
     *
     * @return array<string, mixed>|null
     */
    public function dayBasisHint(): ?array
    {
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        $hint = DayBasisLocationHint::for($user, request()->header('CF-IPCountry'));

        return $hint?->toArray();
    }

    /**
     * Bounded read-only payload for the first-party mobile dashboard.
     * Deliberately omits activity and connectivity. BTC and BSCS are included
     * as bounded market-context summaries for the mobile dashboard.
     *
     * @return array<string, mixed>
     */
    public function mobile(Account $account): array
    {
        $positions = $this->positionCards->openPositions($account);

        return [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'exchange' => $account->apiSystem?->name ?? 'Unknown',
            ],
            'kpis' => $this->accountKpis->kpis($account, $positions),
            'day_basis_hint' => $this->dayBasisHint(),
            'btc' => $this->btcStrip->btcStrip(),
            'bscs' => $this->regimeBadge->mobileBscsBadge($account),
            'last_position_closed_at' => $this->lastPositionClosedAt($account),
            'positions' => $positions,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function lastPositionClosedAt(Account $account): ?string
    {
        return $account->positions()
            ->where('status', 'closed')
            ->whereNotNull('closed_at')
            ->latest('closed_at')
            ->first(['closed_at'])
            ?->closed_at
            ?->toIso8601String();
    }

    /**
     * The apiable-server roster the connectivity card lists in its idle
     * state — the same fleet the on-demand check fans out to (the check
     * itself runs through the engine's existing connectivity workflow via
     * the core API endpoints; this is just the "what will be tested" list).
     *
     * @return array<int, array<string, mixed>>
     */
    public function connectivityServers(): array
    {
        // Fleet-global and near-static, but the payload is polled every 10s
        // per open tab — a short cache keeps the roster query off that path.
        return rescue(
            fn (): array => Cache::remember(
                'dashboard.connectivity-servers',
                60,
                fn (): array => app(AccountServerConnectivityService::class)
                    ->apiConnectivityServers()
                    ->map(fn ($server): array => [
                        'id' => (int) $server->id,
                        'hostname' => $server->hostname,
                        'ip_address' => $server->ip_address,
                    ])
                    ->values()
                    ->all(),
            ),
            [],
        );
    }
}
