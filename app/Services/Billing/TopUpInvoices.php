<?php

declare(strict_types=1);

namespace App\Services\Billing;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\TopUpCoin;
use Kraite\Core\Models\User;
use Kraite\Core\Support\Billing\NowPaymentsClient;
use RuntimeException;
use Throwable;

/** Opens hosted NOWPayments invoices for wallet top-ups. */
final class TopUpInvoices
{
    private const REUSE_MINUTES = 30;

    private const CLOSED_STATUSES = [
        Payment::STATUS_FINISHED,
        Payment::STATUS_FAILED,
        Payment::STATUS_EXPIRED,
        Payment::STATUS_REFUNDED,
    ];

    /** The checkout address, or null when the gateway gave no usable invoice. */
    public function open(User $user, ?TopUpCoin $coin, float $amount): ?string
    {
        return $this->create($user, $coin, $amount)->invoice_url;
    }

    /**
     * One invoice per e-mail link while that invoice is still open, however
     * often the link is used.
     */
    public function openOnce(string $link, User $user, TopUpCoin $coin, float $amount): ?string
    {
        $key = 'billing.quick-topup.'.sha1($link);

        try {
            return Cache::lock($key.':lock', 60)->block(20, function () use ($key, $user, $coin, $amount): ?string {
                $earlier = Payment::query()->where('user_id', $user->id)->find((int) Cache::get($key));

                if ($earlier?->invoice_url !== null && ! in_array($earlier->status, self::CLOSED_STATUSES, true)) {
                    return $earlier->invoice_url;
                }

                $payment = $this->create($user, $coin, $amount);

                if ($payment->invoice_url !== null) {
                    Cache::put($key, $payment->id, now()->addMinutes(self::REUSE_MINUTES));
                }

                return $payment->invoice_url;
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    private function create(User $user, ?TopUpCoin $coin, float $amount): Payment
    {
        $payment = Payment::create([
            'user_id' => $user->id,
            'order_id' => 'pending-'.bin2hex(random_bytes(8)),
            'price_amount' => $amount,
            'pay_currency' => $coin?->canonical,
            'outcome_currency' => 'usdttrc20',
            'status' => Payment::STATUS_PENDING,
        ]);

        $payment->order_id = 'order-'.bin2hex(random_bytes(8)).'-'.$payment->id;
        $payment->save();

        try {
            $payment->invoice_url = $this->requestInvoice($user, $coin, $amount, $payment->order_id);
        } catch (Throwable $e) {
            Log::error('[NOWPayments] invoice creation failed', [
                'user_id' => $user->id,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            $payment->status = Payment::STATUS_FAILED;
        }

        $payment->save();

        return $payment;
    }

    private function requestInvoice(User $user, ?TopUpCoin $coin, float $amount, string $orderId): string
    {
        $url = NowPaymentsClient::fromConfig()->createInvoice(
            priceAmount: $amount,
            orderId: $orderId,
            ipnCallbackUrl: $this->configuredUrl('services.nowpayments.ipn_callback_url', 'webhooks.payments'),
            successUrl: $this->configuredUrl('services.nowpayments.success_url', 'billing'),
            cancelUrl: $this->configuredUrl('services.nowpayments.cancel_url', 'billing'),
            priceCurrency: 'usdttrc20',
            orderDescription: sprintf('Kraite wallet top-up · %s', $user->email),
            customerEmail: $user->email,
            payCurrency: $coin?->canonical,
        )['invoice_url'];

        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('NOWPayments returned an invoice address that is not https.');
        }

        return $url;
    }

    private function configuredUrl(string $configKey, string $fallbackRoute): string
    {
        $configuredUrl = (string) config($configKey);

        if ($configuredUrl !== '' && $configuredUrl !== '0') {
            return $configuredUrl;
        }

        return (string) route($fallbackRoute);
    }
}
