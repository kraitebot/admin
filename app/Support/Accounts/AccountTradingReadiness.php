<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Support\Str;
use Kraite\Core\Models\Account;

/**
 * The single answer to "may trading be on for this account?", shared by the
 * edit screens and by the server-side checks behind them. It also owns the
 * disable reasons a connectivity problem leaves behind.
 */
final class AccountTradingReadiness
{
    /** A failed test switched trading off; a successful one switches it back on. */
    public const FAILED_TEST_STOPPED_TRADING = 'Connectivity failed from one or more Kraite servers.';

    /** A test failed while trading was already off; a successful one leaves it off. */
    public const FAILED_TEST_TRADING_ALREADY_OFF = 'Connectivity failed from one or more Kraite servers. Trading was already off.';

    private const ENGINE_STOP_PREFIX = 'All worker IPs blacklisted on ';

    public static function isStoppedByEngine(Account $account): bool
    {
        return ! $account->is_active
            && Str::startsWith((string) $account->disabled_reason, self::ENGINE_STOP_PREFIX);
    }

    public static function hasFailedTest(Account $account): bool
    {
        return in_array($account->disabled_reason, [self::FAILED_TEST_STOPPED_TRADING, self::FAILED_TEST_TRADING_ALREADY_OFF], true);
    }

    /** Whether a successful test would put trading back on for this account. */
    public static function successfulTestResumesTrading(Account $account): bool
    {
        return $account->disabled_reason === self::FAILED_TEST_STOPPED_TRADING
            || ($account->can_trade && self::isStoppedByEngine($account));
    }

    /** @param array<string, mixed> $serialized */
    public static function canEnable(array $serialized): bool
    {
        return $serialized['has_credentials']
            && $serialized['is_active']
            && $serialized['subscription_active']
            && $serialized['disabled_reason'] === null
            && $serialized['connectivity_health']['kind'] === 'healthy';
    }

    /**
     * Account state columns after a finished test is applied.
     *
     * @return array<string, mixed>
     */
    public static function afterTest(Account $account, bool $allConnected): array
    {
        $engineStopped = self::isStoppedByEngine($account);

        if ($allConnected) {
            if ($engineStopped) {
                return ['is_active' => true, 'disabled_reason' => null, 'disabled_at' => null];
            }
            if (! self::hasFailedTest($account)) {
                return [];
            }

            return ['disabled_reason' => null, 'disabled_at' => null]
                + ($account->disabled_reason === self::FAILED_TEST_STOPPED_TRADING ? ['can_trade' => true] : []);
        }

        // The engine's own stop already blocks trading; keep what it recorded.
        if ($engineStopped) {
            return [];
        }
        if ($account->disabled_reason !== null) {
            return ['can_trade' => false];
        }

        return [
            'can_trade' => false,
            'disabled_reason' => $account->can_trade ? self::FAILED_TEST_STOPPED_TRADING : self::FAILED_TEST_TRADING_ALREADY_OFF,
            'disabled_at' => now(),
        ];
    }
}
