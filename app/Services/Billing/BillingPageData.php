<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Support\Accounts\ConnectivityDrafts;
use Illuminate\Database\Eloquent\Collection;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\TopUpCoin;
use Kraite\Core\Models\User;
use Kraite\Core\Models\WalletTransaction;

/** What the billing page shows, on first load and on every wallet poll. */
final class BillingPageData
{
    private const LEDGER_ROWS = 50;

    private const COIN_COLORS = ['USDT' => '#26a17b', 'USDC' => '#2775ca', 'BTC' => '#f7931a', 'ETH' => '#627eea', 'SOL' => '#9945ff', 'LTC' => '#345d9d', 'BNB' => '#f3ba2f', 'TRX' => '#ff060a', 'XRP' => '#23292f'];

    public function __construct(
        private readonly SubscriptionPlanSwitcher $plans,
        private readonly TopUpMinimums $minimums,
    ) {}

    /** @return array<string, mixed> */
    public function viewData(User $user): array
    {
        $subscriptions = $this->publicPlans();
        $accounts = $this->pickerAccounts($user);

        return [
            'plans' => $this->planCards($subscriptions),
            'coins' => $this->coinChips(),
            'pickerAccounts' => $accounts,
            'billingCfg' => $this->state($user, $subscriptions, array_column($accounts, 'id')),
        ];
    }

    /**
     * The changing part of the page.
     *
     * @param  Collection<int, Subscription>|null  $subscriptions
     * @param  array<int, int>|null  $accountIds
     * @return array<string, mixed>
     */
    public function state(User $user, ?Collection $subscriptions = null, ?array $accountIds = null): array
    {
        $subscriptions ??= $this->publicPlans();
        $accountIds ??= array_column($this->pickerAccounts($user), 'id');
        $tier = $user->subscription;
        $isComplimentary = $tier !== null && (float) $tier->monthly_rate_usdt <= 0;
        $view = $this->viewName($user, $isComplimentary);
        $trialEndsAt = ! $isComplimentary && $user->isTrialActive()
            ? $user->trial_started_at?->copy()->addDays($user->effectiveTrialDays())
            : null;
        $renewsAt = $isComplimentary ? null : $user->subscription_renews_at;

        $known = $subscriptions->values();
        if ($tier !== null && ! $known->contains('id', $tier->id)) {
            $known = $known->push($tier);
        }

        return [
            'view' => $view,
            'readOnlyReason' => $view === 'read-only' ? $this->readOnlyReason($user) : null,
            'plan' => $tier === null ? null : $this->key($tier),
            'wallet' => (float) $user->wallet_balance_usdt,
            'rates' => $known->mapWithKeys(fn (Subscription $s): array => [$this->key($s) => (float) $s->monthly_rate_usdt])->all(),
            'names' => $known->mapWithKeys(fn (Subscription $s): array => [$this->key($s) => $s->name])->all(),
            'planIds' => $subscriptions->mapWithKeys(fn (Subscription $s): array => [$this->key($s) => $s->id])->all(),
            'maxAccounts' => $subscriptions->mapWithKeys(fn (Subscription $s): array => [$this->key($s) => $s->max_accounts])->all(),
            'trialDays' => $known->mapWithKeys(fn (Subscription $s): array => [$this->key($s) => $s->trial_days])->all(),
            'accountIds' => $accountIds,
            'activeAccountId' => $user->active_account_id,
            'minimumTopUp' => $this->minimums->ruleMinimum($user),
            'freeSwitch' => $this->plans->isFreeSwitch($user),
            'prorationRefund' => $this->plans->prorationRefund($user),
            'trialSecs' => $trialEndsAt?->isFuture() ? (int) now()->diffInSeconds($trialEndsAt) : 0,
            'renewalLabel' => $renewsAt?->format('M j, Y') ?? '—',
            'daysLeft' => $renewsAt ? max(0, (int) ceil(now()->floatDiffInDays($renewsAt, false))) : 0,
            'ledger' => $this->ledger($user),
            'walletStatusUrl' => route('billing.wallet-status', absolute: false),
        ];
    }

    private function viewName(User $user, bool $isComplimentary): string
    {
        return match (true) {
            $user->subscription === null => 'no-plan',
            $user->isPaused() => 'read-only',
            $isComplimentary => 'complimentary',
            $user->trial_started_at === null && ! $this->plans->hasRunningCycle($user) => 'trial-ready',
            $user->isTrialActive() => 'trial',
            $user->isInClosingMode() => 'read-only',
            default => 'active',
        };
    }

    private function readOnlyReason(User $user): string
    {
        return match (true) {
            $user->isPaused() => 'paused',
            $user->renewalShortfallUsdt() > 0 => 'shortfall',
            default => 'pending',
        };
    }

    private function key(Subscription $subscription): string
    {
        return $subscription->canonical ?? (string) $subscription->id;
    }

    /** @return Collection<int, Subscription> */
    private function publicPlans(): Collection
    {
        return Subscription::publiclyAvailable()->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, Subscription>  $subscriptions
     * @return array<int, array<string, mixed>>
     */
    private function planCards(Collection $subscriptions): array
    {
        return $subscriptions->map(fn (Subscription $s): array => [
            'id' => $this->key($s),
            'name' => $s->name,
            'price' => (float) $s->monthly_rate_usdt,
            'trial_days' => (int) $s->trial_days,
            'popular' => $s->max_accounts === null,
            'blurb' => $s->description ?? '',
            // Account-count feature is real (max_accounts); the rest are
            // platform-wide copy (not modelled per-tier in the DB).
            'features' => [
                $s->max_accounts === null ? 'Unlimited exchange accounts' : ($s->max_accounts.' exchange account'.($s->max_accounts === 1 ? '' : 's')),
                'Full autonomous trading',
                'Priority support',
            ],
        ])->values()->all();
    }

    /** @return array<int, array{sym: string, color: string}> */
    private function coinChips(): array
    {
        return TopUpCoin::active()->map(function (TopUpCoin $coin): array {
            $label = strtoupper($coin->display_name ?: $coin->canonical);
            $key = collect(self::COIN_COLORS)->keys()->first(fn (string $symbol): bool => str_contains($label, $symbol));

            return ['sym' => $label, 'color' => self::COIN_COLORS[$key] ?? 'var(--fg-mute)'];
        })->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function pickerAccounts(User $user): array
    {
        return $user->accounts()->tap(ConnectivityDrafts::exclude(...))->with('apiSystem')->orderBy('id')->get()
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'mono' => mb_strtoupper(mb_substr($account->apiSystem?->name ?? '?', 0, 1)),
                'ex' => $account->apiSystem?->name ?? 'Unknown',
                'tag' => $account->name,
                'equity' => '—',   // per-account equity not surfaced here yet
            ])->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function ledger(User $user): array
    {
        return WalletTransaction::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LEDGER_ROWS)
            ->get()
            ->map(fn (WalletTransaction $t): array => [
                'id' => $t->id,
                'date' => $t->created_at?->format('M j'),
                'type' => $t->type,
                'desc' => $t->description,
                'amount' => (float) $t->amount_usdt,
                'balance' => $t->balance_after !== null ? (float) $t->balance_after : null,
            ])->values()->all();
    }
}
