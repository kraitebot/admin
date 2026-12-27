<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\User;
use Kraite\Core\Models\WalletTransaction;

beforeEach(function (): void {
    prepareCoreBillingSchema();

    $engine = Kraite::findOrFail(1);
    $engine->nowpayments_ipn_secret = 'database-ipn-secret';
    $engine->save();
});

/** @param array<string, mixed> $attributes */
function safetyWebhookUser(array $attributes = [], float $rate = 100): User
{
    $plan = Subscription::create([
        'name' => 'Safety plan',
        'canonical' => 'safety-'.uniqid(),
        'monthly_rate_usdt' => $rate,
        'trial_days' => 7,
        'max_accounts' => null,
        'is_active' => true,
    ]);

    return User::create(array_merge([
        'name' => 'Safety User',
        'email' => 'safety-'.uniqid().'@example.test',
        'password' => bcrypt('password'),
        'status' => 'active',
        'is_active' => true,
        'subscription_id' => $plan->id,
        'wallet_balance_usdt' => 0,
        'trial_started_at' => now()->subDays(30),
        'subscription_renews_at' => now()->subDay(),
    ], $attributes));
}

function safetyWebhookPayment(User $user, ?string $orderId = null): Payment
{
    return Payment::create([
        'user_id' => $user->id,
        'order_id' => $orderId ?? 'order-'.uniqid(),
        'price_amount' => 75,
        'outcome_currency' => 'usdttrc20',
        'status' => Payment::STATUS_PENDING,
    ]);
}

/** Send a body exactly as written, with the given signature header. */
function sendRawWebhook(string $body, ?string $signature, string $query = '', string $contentType = 'application/json'): TestResponse
{
    $server = ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== null) {
        $server['HTTP_X_NOWPAYMENTS_SIG'] = $signature;
    }

    return test()->call('POST', route('webhooks.payments').$query, [], [], [], $server, $body);
}

/** @param array<string, mixed> $payload keys are sorted before signing */
function sendSignedWebhook(array $payload): TestResponse
{
    ksort($payload);
    $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);

    return sendRawWebhook($body, hash_hmac('sha512', $body, 'database-ipn-secret'));
}

it('accepts a notice signed with the JavaScript recipe of the gateway', function (): void {
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    safetyWebhookPayment($user, 'order-js-vector');

    sendRawWebhook(<<<'JSON'
{"payment_id":5045067890,"order_id":"order-js-vector","payment_status":"finished","pay_currency":"btc","pay_amount":0.00079,"outcome_currency":"usdttrc20","outcome_amount":75,"order_description":"Kraite wallet top-up · trader@example.test","fee":{"serviceFee":0.00000395,"depositFee":1e-7,"big":1e+21,"currency":"btc"},"price_amount":75,"extra":{},"note":"a/b c","list":[3,1,2,10,9,8,7,6,5,4,11]}
JSON, 'f4e15ea43e077d640800f7290899222839788ab73772f521193f4ed43f853b37cf77d3013da1ad2672be21dc641edf54ebbf44a751f00698d4ff2857db3acc41')->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(75.0);
});

it('refuses a missing, wrong or unverifiable signature without crediting', function (): void {
    $user = safetyWebhookUser();
    $payment = safetyWebhookPayment($user);
    $body = (string) json_encode([
        'order_id' => $payment->order_id,
        'outcome_amount' => 50,
        'payment_id' => 'np-1',
        'payment_status' => 'finished',
    ]);
    $good = hash_hmac('sha512', $body, 'database-ipn-secret');

    sendRawWebhook($body, null)->assertUnauthorized();
    sendRawWebhook($body, hash_hmac('sha512', $body, 'another-secret'))->assertUnauthorized();
    sendRawWebhook(str_replace('50', '5000', $body), $good)->assertUnauthorized();
    sendRawWebhook('[1,2]', hash_hmac('sha512', '[1,2]', 'database-ipn-secret'))->assertStatus(400);
    sendRawWebhook('not json', $good)->assertStatus(400);

    $engine = Kraite::findOrFail(1);
    $engine->nowpayments_ipn_secret = null;
    $engine->save();

    sendRawWebhook($body, $good)->assertStatus(503);

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(0.0)
        ->and(WalletTransaction::count())->toBe(0);
});

it('accepts a signed notice with nested objects', function (): void {
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);
    $body = '{"payment_id":"np-n","order_id":"'.$payment->order_id.'","payment_status":"finished","outcome_amount":10,"fee":{"z":1,"a":2}}';
    $sorted = '{"fee":{"a":2,"z":1},"order_id":"'.$payment->order_id.'","outcome_amount":10,"payment_id":"np-n","payment_status":"finished"}';

    sendRawWebhook($body, hash_hmac('sha512', $sorted, 'database-ipn-secret'))->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(10.0);
});

it('takes nothing from the query string, whatever the content type', function (string $contentType): void {
    $user = safetyWebhookUser();
    $payment = safetyWebhookPayment($user);
    $body = '{"ping":1}';

    sendRawWebhook(
        $body,
        hash_hmac('sha512', $body, 'database-ipn-secret'),
        '?order_id='.$payment->order_id.'&payment_id=atk-1&payment_status=finished&outcome_amount=1000',
        $contentType,
    )->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(0.0)
        ->and(WalletTransaction::count())->toBe(0);
})->with(['application/json', 'text/plain']);

it('credits a notice repeated with more decimals than the wallet keeps only once', function (string $amount): void {
    $this->travelTo(now()->startOfSecond());

    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);
    $payload = [
        'payment_id' => 'np-precise',
        'order_id' => $payment->order_id,
        'payment_status' => 'partially_paid',
        'outcome_amount' => $amount,
    ];

    sendSignedWebhook($payload)->assertNoContent();
    $creditedAt = $payment->fresh()->credited_at;

    $this->travel(1)->minute();
    sendSignedWebhook($payload)->assertNoContent();

    expect(WalletTransaction::where('user_id', $user->id)->count())->toBe(1)
        ->and($payment->fresh()->credited_at->equalTo($creditedAt))->toBeTrue();
})->with(['25.123441', '25.123449']);

it('does not credit an outcome paid in another coin and reports it', function (): void {
    Log::spy();
    $user = safetyWebhookUser();
    $payment = safetyWebhookPayment($user);

    sendSignedWebhook([
        'payment_id' => 'np-coin',
        'order_id' => $payment->order_id,
        'payment_status' => 'finished',
        'outcome_currency' => 'btc',
        'outcome_amount' => 0.5,
    ])->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(0.0)
        ->and($payment->fresh()->status)->toBe('finished');
    Log::shouldHaveReceived('error')->once();
});

it('keeps the credit after a refund notice and reports it', function (): void {
    Log::spy();
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);
    $payload = ['payment_id' => 'np-refund', 'order_id' => $payment->order_id, 'outcome_amount' => 40];

    sendSignedWebhook($payload + ['payment_status' => 'finished'])->assertNoContent();
    Log::shouldNotHaveReceived('error');

    sendSignedWebhook($payload + ['payment_status' => 'refunded'])->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(40.0)
        ->and($payment->fresh()->status)->toBe('refunded');
    Log::shouldHaveReceived('error')->once();
});

it('does not let a failed or expired repeat deposit rewrite the paid invoice', function (string $status): void {
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);

    sendSignedWebhook([
        'payment_id' => 'np-first',
        'order_id' => $payment->order_id,
        'payment_status' => 'partially_paid',
        'pay_currency' => 'btc',
        'outcome_amount' => 20,
    ])->assertNoContent();

    sendSignedWebhook([
        'payment_id' => 'np-child',
        'parent_payment_id' => 'np-first',
        'order_id' => $payment->order_id,
        'payment_status' => $status,
        'pay_currency' => 'eth',
    ])->assertNoContent();

    expect($payment->fresh()->status)->toBe('partially_paid')
        ->and($payment->fresh()->pay_currency)->toBe('btc');
})->with(['expired', 'failed']);

it('never debits a paused account or an unstarted trial after a top-up', function (Closure $state): void {
    $user = safetyWebhookUser($state(), rate: 30);
    $payment = safetyWebhookPayment($user);

    sendSignedWebhook([
        'payment_id' => 'np-hold',
        'order_id' => $payment->order_id,
        'payment_status' => 'finished',
        'outcome_amount' => 75,
    ])->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(75.0)
        ->and(WalletTransaction::where('type', WalletTransaction::TYPE_DEBIT_SUBSCRIPTION)->count())->toBe(0);
})->with([
    'paused' => [fn (): array => ['subscription_paused_at' => now()->subDay(), 'subscription_renews_at' => null]],
    'trial not started' => [fn (): array => ['trial_started_at' => null, 'subscription_renews_at' => null]],
]);

it('credits the first deposit in full when a repeat deposit was reported before it', function (): void {
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);
    $notice = ['order_id' => $payment->order_id, 'outcome_currency' => 'usdttrc20', 'payment_status' => 'finished'];

    sendSignedWebhook($notice + ['payment_id' => 222, 'parent_payment_id' => 111, 'outcome_amount' => 10])->assertNoContent();
    sendSignedWebhook($notice + ['payment_id' => 111, 'outcome_amount' => 75])->assertNoContent();
    sendSignedWebhook($notice + ['payment_id' => 111, 'outcome_amount' => 75])->assertNoContent();

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(85.0)
        ->and((float) $payment->fresh()->credited_amount)->toBe(85.0);
});

it('credits a late notice for a removed trader without storing the e-mail again', function (): void {
    $user = safetyWebhookUser(['subscription_renews_at' => now()->addDays(5)]);
    $payment = safetyWebhookPayment($user);
    $payment->order_id = 'order-deleted-'.$payment->id;
    $payment->save();

    sendSignedWebhook([
        'order_description' => 'Kraite wallet top-up · gone@example.test',
        'order_id' => 'order-goneexampletest-'.$payment->id,
        'outcome_amount' => 40,
        'outcome_currency' => 'usdttrc20',
        'payment_id' => 'np-late',
        'payment_status' => 'finished',
    ])->assertNoContent();

    expect((float) $payment->fresh()->credited_amount)->toBe(40.0)
        ->and(json_encode($payment->fresh()->raw_payload))->not->toContain('gone');
});

it('answers a notice without starting a session or setting cookies', function (): void {
    $response = sendSignedWebhook(['ping' => 1]);

    $response->assertNoContent();
    expect($response->headers->getCookies())->toBe([]);
});
