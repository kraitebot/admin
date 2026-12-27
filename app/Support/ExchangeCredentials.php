<?php

declare(strict_types=1);

namespace App\Support;

use Kraite\Core\Models\Account;
use Kraite\Core\Models\ModelLog;

/** The account columns that hold exchange keys. */
final class ExchangeCredentials
{
    public const COLUMNS = [
        'binance_api_key',
        'binance_api_secret',
        'bybit_api_key',
        'bybit_api_secret',
        'kraken_api_key',
        'kraken_private_key',
        'kucoin_api_key',
        'kucoin_api_secret',
        'kucoin_passphrase',
        'bitget_api_key',
        'bitget_api_secret',
        'bitget_passphrase',
        'credentials',
        'credentials_testing',
    ];

    /**
     * The change log records that a key changed, never its value: a logged
     * ciphertext would outlive the key and the account it belonged to.
     */
    public static function redact(ModelLog $log): void
    {
        if ($log->loggable_type !== Account::class || ! in_array($log->attribute_name, self::COLUMNS, true)) {
            return;
        }

        foreach (['previous_value', 'new_value'] as $value) {
            if ($log->getAttributes()[$value] ?? null) {
                $log->setAttribute($value, '[redacted]');
            }
        }

        $log->message = "Attribute \"{$log->attribute_name}\" changed";
    }
}
