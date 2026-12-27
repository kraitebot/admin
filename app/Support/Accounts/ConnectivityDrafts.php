<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Kraite\Core\Jobs\Lifecycles\Account\TestExchangeConnectivityStep;
use Kraite\Core\Models\Account;
use StepDispatcher\Models\Step;

/**
 * Connectivity tests run against a throwaway copy of the account, stored in
 * the accounts table. This class owns those copies: their names, their
 * creation and removal, and keeping them out of every account list.
 */
final class ConnectivityDrafts
{
    private const ACCOUNT_PREFIX = 'Connection test for account ';

    /** Written by the registration wizard on the marketing site. */
    private const REGISTRATION_NAME = 'Registration connectivity test';

    /** @param Builder<Account> $accounts */
    public static function exclude(Builder $accounts): void
    {
        $accounts
            ->where('accounts.name', 'not like', self::ACCOUNT_PREFIX.'%')
            ->where('accounts.name', '!=', self::REGISTRATION_NAME);
    }

    public static function isReservedName(string $name): bool
    {
        $name = Str::lower(trim($name));

        return Str::startsWith($name, Str::lower(self::ACCOUNT_PREFIX))
            || $name === Str::lower(self::REGISTRATION_NAME);
    }

    public static function nameFor(Account $account): string
    {
        return self::ACCOUNT_PREFIX.$account->id;
    }

    /**
     * Every test gets its own draft, so a finished test can only ever vouch
     * for the keys it actually ran with. Older drafts whose test is over are
     * removed; a draft the servers are still testing is left to finish.
     *
     * @param  array{api_key: string, api_secret: string, passphrase?: string|null}  $credentials
     */
    public static function create(Account $account, array $credentials): Account
    {
        self::purge($account);
        // Names are unique per user: a draft still being tested steps aside.
        self::draftsOf($account)->each(static function (Account $running): void {
            $running->forceFill(['name' => $running->name.' (superseded '.$running->id.')'])->save();
        });

        $draft = new Account;
        $draft->forceFill(self::attributesFrom($account));
        $draft->forceFill(AccountCredentials::emptyColumns());
        $draft->all_credentials = AccountCredentials::columns(AccountCredentials::exchangeOf($account), $credentials);
        $draft->save();

        return $draft;
    }

    public static function purge(Account $account): void
    {
        self::draftsOf($account)
            ->reject(static fn (Account $draft): bool => Step::hasLiveWorkflow($draft, TestExchangeConnectivityStep::class))
            ->each(static function (Account $draft): void {
                self::discard($draft);
            });
    }

    /**
     * The exchange history sync reads every account, so a draft may have been
     * given income rows, which must keep their account. Such a draft is retired
     * without its keys; any other one is removed outright.
     */
    public static function discard(Account $draft): void
    {
        if (Schema::hasTable('account_incomes') && DB::table('account_incomes')->where('account_id', $draft->id)->exists()) {
            // The query builder keeps the removed keys out of the change log.
            DB::table('accounts')->where('id', $draft->id)->update(
                AccountCredentials::emptyColumns() + [
                    // Names are unique per user; free this one for the next test.
                    'name' => $draft->name.' (retired '.$draft->id.')',
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ],
            );

            return;
        }

        $draft->forceDelete();
    }

    /** @return Collection<int, Account> */
    private static function draftsOf(Account $account): Collection
    {
        return Account::query()
            ->where('user_id', $account->user_id)
            ->where(static fn (Builder $names) => $names
                ->where('name', self::nameFor($account))
                ->orWhere('name', 'like', self::nameFor($account).' (superseded %'))
            ->where('is_active', false)
            ->where('can_trade', false)
            ->get();
    }

    public static function isDraftFor(Account $draft, Account $account): bool
    {
        return (int) $draft->user_id === (int) $account->user_id
            && $draft->name === self::nameFor($account)
            && (bool) $draft->is_active === false
            && (bool) $draft->can_trade === false;
    }

    /** @return array<string, mixed> */
    private static function attributesFrom(Account $account): array
    {
        $copied = [
            'user_id', 'api_system_id', 'trade_configuration_id', 'margin', 'balance_for_trading_basis',
            'profit_percentage', 'total_limit_orders_filled_to_notify', 'stop_market_initial_percentage',
            'override_tp', 'override_sl', 'total_positions_long', 'total_positions_short',
            'position_leverage_long', 'position_leverage_short', 'margin_percentage_long',
            'margin_percentage_short', 'margin_mode', 'on_hedge_mode', 'allow_other_positions',
            'allow_other_orders',
        ];
        $attributes = [];
        foreach ($copied as $column) {
            $attributes[$column] = $account->{$column};
        }

        return $attributes + [
            'uuid' => (string) Str::uuid(),
            'name' => self::nameFor($account),
            'portfolio_quote' => $account->portfolio_quote ?: 'USDT',
            'trading_quote' => $account->trading_quote ?: 'USDT',
            'can_trade' => false,
            'is_active' => false,
            'disabled_reason' => null,
            'disabled_at' => null,
        ];
    }
}
