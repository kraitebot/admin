<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Support\Accounts\ConnectivityDrafts;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\User;
use Kraite\Core\Models\WalletTransaction;
use Kraite\Core\Support\Billing\InsufficientFundsException;
use Kraite\Core\Support\Billing\Wallet;

/**
 * Plan changes and the trial start. Every decision is taken on the user row
 * read under lock, so two clicks cannot both act on the same old state.
 */
final class SubscriptionPlanSwitcher
{
    private const CYCLE_DAYS = 30;

    private const PAUSED = 'Your subscription is paused. Plans and trials cannot change while it is paused.';

    public function __construct(private readonly Wallet $wallet) {}

    public function startTrading(User $user): BillingNotice
    {
        return DB::transaction(function () use ($user): BillingNotice {
            $locked = $this->locked($user);

            if ($locked->subscription_id === null) {
                return BillingNotice::error('Pick a plan before starting your trial.');
            }

            if ((float) ($locked->subscription?->monthly_rate_usdt ?? 0) <= 0) {
                return BillingNotice::status("{$locked->subscription?->name} is free forever. No trial or renewal is needed.");
            }

            if ($locked->isPaused()) {
                return BillingNotice::error(self::PAUSED);
            }

            // Starting the trial moves the renewal date, which would take
            // away days already paid for.
            if ($locked->trial_started_at === null && $this->hasRunningCycle($locked)) {
                return BillingNotice::status('Your paid cycle is already running. Nothing changed.');
            }

            if ($locked->trial_started_at === null) {
                $locked->startTrial();

                return BillingNotice::status($locked->isTrialActive()
                    ? 'Trial started. Enjoy your free days!'
                    : 'Trading started. This plan has no free trial.');
            }

            if ($locked->subscription_renews_at === null) {
                $locked->syncTrialRenewalAnchor();
            }

            return BillingNotice::status($locked->isTrialActive()
                ? 'Your free trial is already running.'
                : 'Your free trial has already ended.');
        });
    }

    public function change(User $user, Subscription $newTier, ?int $activeAccountId): BillingNotice
    {
        try {
            return DB::transaction(fn (): BillingNotice => $this->changeLocked($this->locked($user), $newTier, $activeAccountId));
        } catch (InsufficientFundsException) {
            return BillingNotice::error('Wallet does not cover the new plan after prorate. Top up first.');
        }
    }

    /**
     * Switching costs nothing during the trial, and before it has started
     * when no paid cycle is running.
     */
    public function isFreeSwitch(User $user): bool
    {
        if ((float) ($user->subscription?->monthly_rate_usdt ?? 0) <= 0) {
            return false;
        }

        return $user->isTrialActive()
            || ($user->trial_started_at === null && ! $this->hasRunningCycle($user));
    }

    /** What a switch made now would pay back for the unused days, never more than one month. */
    public function prorationRefund(User $user): float
    {
        $monthly = (float) ($user->subscription?->monthly_rate_usdt ?? 0);
        $days = $this->daysRemaining($user);

        if ($days <= 0 || $monthly <= 0 || ! $this->paidForRunningCycle($user)) {
            return 0.0;
        }

        return round(min($monthly, $days * ($monthly / self::CYCLE_DAYS)), 4);
    }

    private function locked(User $user): User
    {
        $locked = User::query()->lockForUpdate()->findOrFail($user->id);
        $locked->load('subscription');

        return $locked;
    }

    private function changeLocked(User $user, Subscription $newTier, ?int $activeAccountId): BillingNotice
    {
        if ($newTier->id === $user->subscription_id) {
            return BillingNotice::status('Already on this plan.');
        }

        if ($user->isPaused()) {
            return BillingNotice::error(self::PAUSED);
        }

        // A stale page can still offer an account that has since been removed.
        if ($activeAccountId !== null
            && ! $user->accounts()->tap(ConnectivityDrafts::exclude(...))->whereKey($activeAccountId)->exists()) {
            $activeAccountId = null;
        }

        if ($this->requiresActiveAccountSelection($user, $newTier) && $activeAccountId === null) {
            return BillingNotice::error('Pick which account stays active under the new plan.');
        }

        if ($user->subscription_id === null && $user->trial_started_at === null) {
            $this->assignPlan($user, $newTier, $activeAccountId);
            $user->save();

            return BillingNotice::status('Plan selected. Click "Start trading" when ready.');
        }

        if ($this->isFreeSwitch($user)) {
            $this->switchForFree($user, $newTier, $activeAccountId);

            return BillingNotice::status('Plan updated.');
        }

        $this->switchPaid($user, $newTier, $activeAccountId);

        return BillingNotice::status('Plan updated.');
    }

    private function switchForFree(User $user, Subscription $newTier, ?int $activeAccountId): void
    {
        $this->assignPlan($user, $newTier, $activeAccountId);

        if ($user->trial_started_at === null && (float) $newTier->monthly_rate_usdt <= 0) {
            $user->subscription_renews_at = null;
        }

        $user->save();
        $user->syncTrialRenewalAnchor();
    }

    private function switchPaid(User $user, Subscription $newTier, ?int $activeAccountId): void
    {
        $this->creditProrationRefund($user);
        $this->assignPlan($user, $newTier, $activeAccountId);

        if ((float) $newTier->monthly_rate_usdt <= 0) {
            $user->subscription_renews_at = null;
            $user->save();

            return;
        }

        $user->save();
        $user->load('subscription');

        $this->wallet->runRenewal(
            user: $user,
            newRenewsAt: now()->addMonth()->subDay(),
        );
    }

    private function creditProrationRefund(User $user): void
    {
        $refund = $this->prorationRefund($user);
        $tier = $user->subscription;

        if ($tier === null || $refund <= 0) {
            return;
        }

        $days = $this->daysRemaining($user);

        $this->wallet->credit(
            user: $user,
            amount: $refund,
            type: WalletTransaction::TYPE_CREDIT_PRORATE_REFUND,
            description: sprintf('Prorate refund · %s · %d unused days', $tier->name, $days),
            meta: [
                'subscription_id' => $tier->id,
                'days_remaining' => $days,
                'monthly_rate_usdt' => (float) $tier->monthly_rate_usdt,
            ],
        );
    }

    public function hasRunningCycle(User $user): bool
    {
        return $user->subscription_renews_at?->isFuture() ?? false;
    }

    /**
     * Shortening a plan's trial leaves traders with a renewal date that no
     * charge stands behind. Those days were free, so they are not paid back.
     */
    private function paidForRunningCycle(User $user): bool
    {
        return $user->trial_started_at === null
            || $user->walletTransactions()
                ->where('type', WalletTransaction::TYPE_DEBIT_SUBSCRIPTION)
                ->where('created_at', '>=', $user->trial_started_at)
                ->exists();
    }

    private function daysRemaining(User $user): int
    {
        return $this->hasRunningCycle($user)
            ? (int) ceil(now()->diffInDays($user->subscription_renews_at, absolute: false))
            : 0;
    }

    private function requiresActiveAccountSelection(User $user, Subscription $newTier): bool
    {
        return ! $newTier->hasUnlimitedAccounts()
            && $newTier->max_accounts === 1
            && $user->accounts()->tap(ConnectivityDrafts::exclude(...))->count() > 1;
    }

    private function assignPlan(User $user, Subscription $newTier, ?int $activeAccountId): void
    {
        $user->subscription_id = $newTier->id;

        if ($newTier->hasUnlimitedAccounts()) {
            $user->active_account_id = null;

            return;
        }

        if ((int) ($newTier->max_accounts ?? 0) !== 1) {
            return;
        }

        if ($activeAccountId !== null) {
            $user->active_account_id = $activeAccountId;

            return;
        }

        // Capped at 1 account, no explicit pick — auto-assign when
        // the user has exactly one account; nothing to do otherwise.
        $accounts = $user->accounts()->tap(ConnectivityDrafts::exclude(...))->pluck('id');

        if ($accounts->count() === 1) {
            $user->active_account_id = (int) $accounts->first();
        }
    }
}
