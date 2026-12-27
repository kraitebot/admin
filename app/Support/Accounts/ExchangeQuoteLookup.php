<?php

declare(strict_types=1);

namespace App\Support\Accounts;

use Illuminate\Support\Facades\Cache;
use Kraite\Core\Models\Account;
use Kraite\Core\Support\ValueObjects\ApiResponse;
use Throwable;

/**
 * The quote currencies the trader holds on the account's exchange, for the
 * quote pickers. A failed lookup is reported as failed and never cached.
 */
class ExchangeQuoteLookup
{
    public static function cacheKey(int $accountId): string
    {
        return "account.{$accountId}.available-quotes";
    }

    /** @return array<int, string>|null Null when the exchange could not be read. */
    public function assets(Account $account): ?array
    {
        if (! AccountCredentials::isComplete($account)) {
            return [];
        }

        $cached = Cache::get(self::cacheKey($account->id));
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $assets = AccountCredentials::exchangeOf($account) === 'binance'
                ? $this->binanceAssets($account)
                : $this->quotedAssets($account);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($assets !== null) {
            Cache::put(self::cacheKey($account->id), $assets, 60);
        }

        return $assets;
    }

    protected function queryBalance(Account $account): ApiResponse
    {
        return $account->apiQueryBalance();
    }

    /**
     * Binance answers with one record per asset.
     *
     * @return array<int, string>|null
     */
    private function binanceAssets(Account $account): ?array
    {
        $body = (string) ($this->queryBalance($account)->response?->getBody() ?? '');
        $rows = $body !== '' ? json_decode($body, true) : null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        return collect($rows)
            ->filter(static fn (mixed $row): bool => is_array($row)
                && isset($row['asset'], $row['balance'])
                && is_numeric($row['balance'])
                && (float) $row['balance'] > 0)
            ->pluck('asset')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The other exchanges answer per quote currency, so each supported one is
     * asked in turn through the exchange's own balance mapping.
     *
     * @return array<int, string>|null
     */
    private function quotedAssets(Account $account): ?array
    {
        $assets = [];

        foreach (['USDT', 'USDC'] as $quote) {
            $quoted = clone $account;
            $quoted->forceFill(['portfolio_quote' => $quote, 'trading_quote' => $quote]);
            $balance = $this->queryBalance($quoted)->result['total-wallet-balance'] ?? null;
            if (! is_numeric($balance)) {
                return null;
            }
            if ((float) $balance > 0) {
                $assets[] = $quote;
            }
        }

        return $assets;
    }
}
