<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Billing\ChangeSubscriptionRequest;
use App\Http\Requests\Billing\QuickTopUpRequest;
use App\Http\Requests\Billing\TopUpRequest;
use App\Services\Billing\BillingNotice;
use App\Services\Billing\BillingPageData;
use App\Services\Billing\SubscriptionPlanSwitcher;
use App\Services\Billing\TopUpInvoices;
use App\Services\Billing\TopUpMinimums;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\TopUpCoin;
use Kraite\Core\Models\User as KraiteUser;

/**
 * User-facing billing area.
 *
 * Renewal-anchored self-service surface. Top-ups go through the
 * NOWPayments gateway — the user is redirected to a hosted invoice
 * page for payment, and the IPN webhook credits the wallet.
 */
final class BillingController extends Controller
{
    private const INVOICE_FAILED = 'Could not create payment invoice. Please try again or contact admin.';

    public function __construct(
        private readonly TopUpMinimums $minimums,
        private readonly TopUpInvoices $invoices,
    ) {}

    public function index(Request $request, BillingPageData $page): View
    {
        return view('billing', $page->viewData($this->kraiteUser($request)));
    }

    public function startTrading(Request $request, SubscriptionPlanSwitcher $plans): RedirectResponse
    {
        return $this->backToBilling($plans->startTrading($this->kraiteUser($request)));
    }

    public function changeSubscription(ChangeSubscriptionRequest $request, SubscriptionPlanSwitcher $plans): RedirectResponse
    {
        $data = $request->validated();

        return $this->backToBilling($plans->change(
            $this->kraiteUser($request),
            Subscription::findOrFail((int) $data['subscription_id']),
            isset($data['active_account_id']) ? (int) $data['active_account_id'] : null,
        ));
    }

    public function walletStatus(Request $request, BillingPageData $page): JsonResponse
    {
        $user = $this->kraiteUser($request);

        return response()->json([
            'wallet_balance_usdt' => (float) $user->wallet_balance_usdt,
            'last_credit_at' => Payment::where('user_id', $user->id)
                ->whereNotNull('credited_at')
                ->orderByDesc('credited_at')
                ->orderByDesc('id')
                ->first()?->credited_at?->toIso8601String(),
            'billing' => $page->state($user),
        ]);
    }

    public function minAmount(Request $request): JsonResponse
    {
        $coin = $this->activeTopUpCoin((string) $request->query('coin', ''));

        if ($coin === null) {
            return response()->json([
                'error' => 'Unknown or inactive coin.',
            ], 422);
        }

        return response()->json($this->minimums->payload($this->kraiteUser($request), $coin));
    }

    public function topUp(TopUpRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $user = $this->kraiteUser($request);
        $payCurrency = isset($data['pay_currency']) ? (string) $data['pay_currency'] : null;
        $coin = $this->activeTopUpCoin($payCurrency);

        if ($payCurrency !== null && $coin === null) {
            return $this->backToBilling(BillingNotice::error('The selected coin is not available. Pick another option.'));
        }

        $amount = (float) $data['amount_usdt'];
        $refusal = $this->minimums->refusal($user, $coin, $amount);

        if ($refusal !== null) {
            return $this->backToBilling(BillingNotice::error($refusal));
        }

        $url = $this->invoices->open($user, $coin, $amount);

        return $url === null
            ? $this->backToBilling(BillingNotice::error(self::INVOICE_FAILED))
            : redirect()->away($url);
    }

    /**
     * The e-mail link. Opening it creates nothing, so mail scanners and link
     * previews cannot open invoices; the page posts itself for a real visit.
     */
    public function quickTopUp(QuickTopUpRequest $request): View|RedirectResponse
    {
        [, $coin, $amount] = $this->quickTopUpTarget($request);

        if ($coin === null) {
            return $this->quickTopUpRefusal($request, 'The coin from your last payment is no longer available. Pick another option below.');
        }

        return view('billing-quick-topup', [
            'action' => $request->fullUrl(),
            'amount' => $amount,
            'coin' => $coin->display_name,
        ]);
    }

    public function createQuickTopUp(QuickTopUpRequest $request): RedirectResponse
    {
        [$user, $coin, $amount] = $this->quickTopUpTarget($request);

        if ($coin === null) {
            return $this->quickTopUpRefusal($request, 'The coin from your last payment is no longer available. Pick another option below.');
        }

        $refusal = $this->minimums->refusal($user, $coin, $amount);

        if ($refusal !== null) {
            return $this->quickTopUpRefusal($request, $refusal);
        }

        $url = $this->invoices->openOnce((string) $request->query('signature'), $user, $coin, $amount);

        return $url === null
            ? $this->quickTopUpRefusal($request, self::INVOICE_FAILED)
            : redirect()->away($url);
    }

    /** @return array{KraiteUser, TopUpCoin|null, float} */
    private function quickTopUpTarget(QuickTopUpRequest $request): array
    {
        $data = $request->validated();
        $user = KraiteUser::with('subscription')->findOrFail((int) $data['user']);

        if ($request->user()?->is_admin || $user->is_admin) {
            abort(403, 'Trader access required.');
        }

        if (! $user->is_active) {
            abort(403, 'User is not active.');
        }

        return [$user, $this->activeTopUpCoin((string) $data['coin']), (float) $data['amount']];
    }

    /** A signed-out visitor cannot open the billing page, so say it on sign-in. */
    private function quickTopUpRefusal(Request $request, string $message): RedirectResponse
    {
        return $request->user() === null
            ? redirect()->route('login')->with('error', $message)
            : $this->backToBilling(BillingNotice::error($message));
    }

    private function backToBilling(BillingNotice $notice): RedirectResponse
    {
        return redirect()->route('billing')->with($notice->key, $notice->message);
    }

    private function activeTopUpCoin(?string $canonical): ?TopUpCoin
    {
        if ($canonical === null) {
            return null;
        }

        return TopUpCoin::query()
            ->where('canonical', $canonical)
            ->where('is_active', true)
            ->first();
    }

    private function kraiteUser(Request $request): KraiteUser
    {
        return KraiteUser::with('subscription')->findOrFail($request->user()->id);
    }
}
