<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Validation\Rule;
use Kraite\Core\Models\Account;

/**
 * The exchange API credentials of an account: which columns hold them, which
 * ones an exchange needs, and whether two sets are the same.
 */
final class AccountCredentials
{
    public static function exchangeOf(Account $account): string
    {
        return (string) $account->apiSystem?->canonical;
    }

    public static function needsPassphrase(string $exchange): bool
    {
        return in_array($exchange, ['kucoin', 'bitget'], true);
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(string $exchange, bool $required): array
    {
        $presenceRule = $required ? 'required' : 'nullable';

        return [
            'api_key' => [$presenceRule, 'string', 'max:2000'],
            'api_secret' => [$presenceRule, 'string', 'max:2000'],
            'passphrase' => [
                Rule::requiredIf($required && self::needsPassphrase($exchange)),
                'nullable',
                'string',
                'max:2000',
            ],
        ];
    }

    /** @param array<string, mixed> $input */
    public static function hasInput(array $input): bool
    {
        return filled($input['api_key'] ?? null)
            || filled($input['api_secret'] ?? null)
            || filled($input['passphrase'] ?? null);
    }

    public static function isComplete(Account $account): bool
    {
        $exchange = self::exchangeOf($account);
        $credentials = $account->all_credentials;

        return filled($credentials["{$exchange}_api_key"] ?? null)
            && filled($credentials["{$exchange}_api_secret"] ?? null)
            && (! self::needsPassphrase($exchange) || filled($credentials["{$exchange}_passphrase"] ?? null));
    }

    /** @return array{api_key: string, api_secret: string, passphrase: string|null} */
    public static function stored(Account $account): array
    {
        $exchange = self::exchangeOf($account);
        $credentials = $account->all_credentials;

        return [
            'api_key' => (string) ($credentials["{$exchange}_api_key"] ?? ''),
            'api_secret' => (string) ($credentials["{$exchange}_api_secret"] ?? ''),
            'passphrase' => isset($credentials["{$exchange}_passphrase"])
                ? (string) $credentials["{$exchange}_passphrase"]
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string|null>
     */
    public static function columns(string $exchange, array $credentials): array
    {
        if (! in_array($exchange, ['binance', 'bybit', 'kucoin', 'bitget'], true)) {
            return [];
        }

        $columns = [
            "{$exchange}_api_key" => (string) $credentials['api_key'],
            "{$exchange}_api_secret" => (string) $credentials['api_secret'],
        ];
        if (self::needsPassphrase($exchange)) {
            $columns["{$exchange}_passphrase"] = $credentials['passphrase'] ?? null;
        }

        return $columns;
    }

    /** @param array<string, mixed> $credentials */
    public static function isHeldBy(Account $draft, string $exchange, array $credentials): bool
    {
        $held = $draft->all_credentials;

        foreach (self::columns($exchange, $credentials) as $column => $value) {
            if (($held[$column] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, null> */
    public static function emptyColumns(): array
    {
        return [
            'binance_api_key' => null,
            'binance_api_secret' => null,
            'bybit_api_key' => null,
            'bybit_api_secret' => null,
            'kraken_api_key' => null,
            'kraken_private_key' => null,
            'kucoin_api_key' => null,
            'kucoin_api_secret' => null,
            'kucoin_passphrase' => null,
            'bitget_api_key' => null,
            'bitget_api_secret' => null,
            'bitget_passphrase' => null,
        ];
    }
}
