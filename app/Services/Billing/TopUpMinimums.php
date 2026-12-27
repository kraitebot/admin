<?php

declare(strict_types=1);

namespace App\Services\Billing;

use Illuminate\Support\Facades\Cache;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\TopUpCoin;
use Kraite\Core\Models\User;
use Kraite\Core\Support\Billing\NowPaymentsClient;
use Throwable;

/** The smallest top-up: the billing rule and the gateway's own floor per coin. */
final class TopUpMinimums
{
    public function ruleMinimum(User $user): float
    {
        if (! config('kraite.billing.enforce_minimum_for_renewal', true)) {
            return 0.0;
        }

        $monthlyRate = (float) ($user->subscription?->monthly_rate_usdt ?? 0);
        $wallet = (float) $user->wallet_balance_usdt;

        if ($wallet < $monthlyRate) {
            return max(0.0, $monthlyRate - $wallet);
        }

        return (float) (Kraite::find(1)?->top_up_minimum_when_covered_usdt ?? 20);
    }

    /** The message refusing this amount, or null when it is large enough. */
    public function refusal(User $user, ?TopUpCoin $coin, float $amount): ?string
    {
        $minimum = max($this->ruleMinimum($user), $coin === null ? 0.0 : $this->gatewayMinimum($coin));

        if ($amount + 0.0001 >= $minimum) {
            return null;
        }

        return sprintf(
            'Minimum top-up for %s is %s USDT.',
            $coin?->display_name ?? 'this payment',
            number_format($minimum, 2),
        );
    }

    /** @return array<string, mixed> */
    public function payload(User $user, TopUpCoin $coin): array
    {
        $ruleMinimum = $this->ruleMinimum($user);
        $gatewayMinimum = $this->gatewayMinimum($coin);
        $minimum = max($ruleMinimum, $gatewayMinimum);

        return [
            'coin' => [
                'canonical' => $coin->canonical,
                'display_name' => $coin->display_name,
            ],
            'wallet_balance_usdt' => (float) $user->wallet_balance_usdt,
            'monthly_rate_usdt' => (float) ($user->subscription?->monthly_rate_usdt ?? 0),
            'rule_min_usdt' => round($ruleMinimum, 4),
            'gateway_min_usdt' => round($gatewayMinimum, 4),
            'effective_min_usdt' => round($minimum, 4),
            'enforce_coverage' => (bool) config('kraite.billing.enforce_minimum_for_renewal', true),
            'button_label' => sprintf('Top up %s USDT', number_format($minimum, 2)),
        ];
    }

    /**
     * The gateway floor (or override) for a coin in USDT terms. NOWPayments
     * returns the floor in coin units; /estimate converts it to USDT. A known
     * answer is kept 5 minutes; a failed lookup is asked again next time.
     */
    private function gatewayMinimum(TopUpCoin $coin): float
    {
        $override = $coin->min_amount_override;
        $key = 'nowpayments.min_amount_usdt.'.sha1($coin->canonical.'|'.($override ?? 'gateway'));
        $known = Cache::get($key);

        if ($known !== null) {
            return (float) $known;
        }

        $minimum = $this->lookUp($coin->canonical, $override);

        if ($minimum !== null) {
            Cache::put($key, $minimum, now()->addMinutes(5));
        }

        return $minimum ?? 0.0;
    }

    private function lookUp(string $canonical, ?string $override): ?float
    {
        if ($override !== null && (float) $override <= 0) {
            return 0.0;
        }

        try {
            $client = NowPaymentsClient::fromConfig();
            $inCoin = $override !== null ? (float) $override : $client->minimumAmount($canonical);

            if ($inCoin > 0 && $canonical !== 'usdttrc20') {
                $inCoin = $client->estimate($inCoin, $canonical);
            }

            return $inCoin > 0 ? $inCoin : null;
        } catch (Throwable) {
            return null;
        }
    }
}
