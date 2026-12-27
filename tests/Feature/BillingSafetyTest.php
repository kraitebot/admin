<?php

declare(strict_types=1);

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\Subscription;
use Kraite\Core\Models\TopUpCoin;
use Kraite\Core\Models\User;
use Kraite\Core\Models\WalletTransaction;

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    prepareCoreBillingSchema();
    Cache::flush();
    Http::preventStrayRequests();

    $engine = Kraite::findOrFail(1);
    $engine->nowpayments_api_key = 'test-api-key';
    $engine->save();
});

/** @param array<string, mixed> $attributes */
function safetyPlan(float $rate, array $attributes = []): Subscription
{
    return Subscription::create(array_merge([
        'name' => 'Plan '.$rate,
        'canonical' => 'plan-'.uniqid(),
        'monthly_rate_usdt' => $rate,
        'trial_days' => 7,
        'max_accounts' => null,
        'is_active' => true,
    ], $attributes));
}

/** @param array<string, mixed> $attributes */
function safetyTrader(Subscription $plan, array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Trader',
        'email' => 'safety-trader'.uniqid().'@example.test',
        'password' => bcrypt('password'),
        'status' => 'active',
        'is_active' => true,
        'subscription_id' => $plan->id,
    ], $attributes));
}

function safetyCoin(string $canonical = 'btc'): TopUpCoin
{
    return TopUpCoin::create(['canonical' => $canonical, 'display_name' => strtoupper($canonical), 'is_active' => true]);
}

/** @return array<string, mixed> */
function fakeInvoiceGateway(string $url = 'https://nowpayments.test/invoice-1', float $minimum = 0.0001): void
{
    Http::fake([
        '*/min-amount*' => Http::response(['min_amount' => $minimum]),
        '*/estimate*' => Http::response(['estimated_amount' => 10]),
        '*/invoice' => Http::response(['id' => 'invoice-1', 'invoice_url' => $url]),
    ]);
}

function quickTopUpUrl(User $user, float $amount): string
{
    return URL::temporarySignedRoute('billing.quick-topup', now()->addHour(), [
        'user' => $user->id,
        'amount' => $amount,
        'coin' => 'btc',
    ]);
}

it('switches plan for free before the trial has started', function (float $newRate): void {
    $user = safetyTrader(safetyPlan(30), ['wallet_balance_usdt' => 100]);
    $newPlan = safetyPlan($newRate);

    $this->actingAs($user)
        ->post(route('billing.subscription'), ['subscription_id' => $newPlan->id])
        ->assertSessionHas('status', 'Plan updated.');

    $user->refresh();

    expect($user->subscription_id)->toBe($newPlan->id)
        ->and((float) $user->wallet_balance_usdt)->toBe(100.0)
        ->and($user->subscription_renews_at)->toBeNull()
        ->and(WalletTransaction::count())->toBe(0);
})->with([60.0, 500.0]);

/** The charge that opened the running cycle, as the renewal writes it. */
function safetyCharge(User $user, float $amount, ?\Carbon\CarbonInterface $at = null): void
{
    WalletTransaction::create([
        // The database stamps this column itself, on its own clock.
        'created_at' => $at ?? now(),
        'user_id' => $user->id,
        'type' => WalletTransaction::TYPE_DEBIT_SUBSCRIPTION,
        'amount_usdt' => -$amount,
        'balance_after' => 0,
        'description' => 'Monthly renewal',
    ]);
}

it('pays nothing back for trial days that were never charged', function (float $newRate, float $walletAfter): void {
    $this->travelTo(now()->startOfSecond());

    // The plan's trial was cut from 14 to 7 days while this trader was on it.
    $user = safetyTrader(safetyPlan(30), [
        'wallet_balance_usdt' => 100,
        'trial_started_at' => now()->subDays(8),
        'subscription_renews_at' => now()->addDays(6),
    ]);
    safetyCharge($user, 30, now()->subDays(20)); // An older charge says nothing about this cycle.

    $this->actingAs($user)->get(route('billing'))
        ->assertViewHas('billingCfg', fn (array $cfg): bool => $cfg['prorationRefund'] === 0.0);
    $this->actingAs($user)
        ->post(route('billing.subscription'), ['subscription_id' => safetyPlan($newRate)->id])
        ->assertSessionHas('status', 'Plan updated.');

    expect((float) $user->fresh()->wallet_balance_usdt)->toBe($walletAfter)
        ->and(WalletTransaction::where('type', WalletTransaction::TYPE_CREDIT_PRORATE_REFUND)->count())->toBe(0);
})->with(['to a paid plan' => [60.0, 40.0], 'to a free plan' => [0.0, 100.0]]);

it('never refunds more than one month on a cycle longer than thirty days', function (): void {
    $this->travelTo(now()->startOfSecond());

    $user = safetyTrader(safetyPlan(150), [
        'trial_started_at' => now()->subDays(60),
        'subscription_renews_at' => now()->addDays(31),
    ]);
    safetyCharge($user, 150);
    $newPlan = safetyPlan(150);

    $this->actingAs($user)->post(route('billing.subscription'), ['subscription_id' => $newPlan->id]);

    expect((float) WalletTransaction::where('type', WalletTransaction::TYPE_CREDIT_PRORATE_REFUND)->sole()->amount_usdt)
        ->toBe(150.0)
        ->and((float) $user->fresh()->wallet_balance_usdt)->toBe(0.0);
});

it('shows the same capped refund it will pay', function (): void {
    $this->travelTo(now()->startOfSecond());

    $user = safetyTrader(safetyPlan(150), [
        'trial_started_at' => now()->subDays(60),
        'subscription_renews_at' => now()->addDays(31),
    ]);
    safetyCharge($user, 150);

    $this->actingAs($user)->get(route('billing'))
        ->assertViewHas('billingCfg', fn (array $cfg): bool => $cfg['prorationRefund'] === 150.0
            && $cfg['freeSwitch'] === false);
});

it('keeps a paused account read-only and undebited', function (): void {
    $plan = safetyPlan(30);
    $user = safetyTrader($plan, ['wallet_balance_usdt' => 100, 'subscription_paused_at' => now()->subDay()]);

    $this->actingAs($user)
        ->post(route('billing.subscription'), ['subscription_id' => safetyPlan(60)->id])
        ->assertSessionHas('error');
    $this->actingAs($user)->post(route('billing.start-trading'))->assertSessionHas('error');

    $user->refresh();

    expect($user->subscription_id)->toBe($plan->id)
        ->and((float) $user->wallet_balance_usdt)->toBe(100.0)
        ->and($user->trial_started_at)->toBeNull()
        ->and(WalletTransaction::count())->toBe(0);
});

it('keeps a running paid cycle when a trader without a trial presses start trading', function (): void {
    $this->travelTo(now()->startOfSecond());

    $renewsAt = now()->addDays(25);
    $user = safetyTrader(safetyPlan(30), ['subscription_renews_at' => $renewsAt]);

    $this->actingAs($user)->get(route('billing'))
        ->assertViewHas('billingCfg', fn (array $cfg): bool => $cfg['view'] === 'active');

    $this->actingAs($user)
        ->post(route('billing.start-trading'))
        ->assertSessionHas('status', 'Your paid cycle is already running. Nothing changed.');

    expect($user->fresh()->subscription_renews_at->equalTo($renewsAt))->toBeTrue()
        ->and($user->fresh()->trial_started_at)->toBeNull();
});

it('refuses to keep an account that was removed after the page was opened', function (): void {
    $user = safetyTrader(safetyPlan(30), ['wallet_balance_usdt' => 500]);
    $oneAccount = safetyPlan(60, ['max_accounts' => 1]);
    Account::create(['name' => 'First', 'user_id' => $user->id]);
    Account::create(['name' => 'Second', 'user_id' => $user->id]);
    $removed = Account::create(['name' => 'Removed', 'user_id' => $user->id]);
    $removed->delete();

    $this->actingAs($user)
        ->post(route('billing.subscription'), ['subscription_id' => $oneAccount->id, 'active_account_id' => $removed->id])
        ->assertSessionHas('error', 'Pick which account stays active under the new plan.');

    expect($user->fresh()->subscription_id)->not->toBe($oneAccount->id)
        ->and($user->fresh()->active_account_id)->toBeNull();
});

it('prorates a switch during a paid cycle of a trader who never started a trial', function (): void {
    $this->travelTo(now()->startOfSecond());

    $user = safetyTrader(safetyPlan(30), ['wallet_balance_usdt' => 100, 'subscription_renews_at' => now()->addDays(15)]);

    $this->actingAs($user)->post(route('billing.subscription'), ['subscription_id' => safetyPlan(60)->id]);

    // 100 + 15 unused days of 30 USDT - one month of 60 USDT.
    expect((float) $user->fresh()->wallet_balance_usdt)->toBe(55.0);
});

it('refuses the e-mail link of an account that is switched off', function (): void {
    fakeInvoiceGateway();
    safetyCoin();
    $user = safetyTrader(safetyPlan(30), ['is_active' => false]);

    $this->post(quickTopUpUrl($user, 40))->assertForbidden();

    expect(Payment::count())->toBe(0);
});

it('words the start-trading answer after what really happened', function (): void {
    $user = safetyTrader(safetyPlan(30));

    $this->actingAs($user)->post(route('billing.start-trading'))
        ->assertSessionHas('status', 'Trial started. Enjoy your free days!');
    $this->actingAs($user)->post(route('billing.start-trading'))
        ->assertSessionHas('status', 'Your free trial is already running.');

    $this->travel(8)->days();

    $this->actingAs($user)->post(route('billing.start-trading'))
        ->assertSessionHas('status', 'Your free trial has already ended.');
});

it('names why the account is read-only', function (array $state, string $reason): void {
    $user = safetyTrader(safetyPlan(30), $state + ['trial_started_at' => now()->subDays(60)]);

    $this->actingAs($user)->get(route('billing'))
        ->assertViewHas('billingCfg', fn (array $cfg): bool => $cfg['view'] === 'read-only'
            && $cfg['readOnlyReason'] === $reason);
})->with([
    'failed renewal' => [fn (): array => ['subscription_renews_at' => now()->subDay()], 'shortfall'],
    'covered but not yet renewed' => [fn (): array => ['subscription_renews_at' => now()->subDay(), 'wallet_balance_usdt' => 90], 'pending'],
    'paused with a covered wallet' => [fn (): array => ['subscription_paused_at' => now(), 'wallet_balance_usdt' => 90], 'paused'],
    'paused during the trial' => [fn (): array => ['subscription_paused_at' => now(), 'trial_started_at' => now()], 'paused'],
]);

it('lists movements saved in the same second newest first', function (): void {
    $this->travelTo(now()->startOfSecond());
    $user = safetyTrader(safetyPlan(30));

    foreach (['first' => 75, 'second' => 0] as $description => $balance) {
        WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CREDIT_TOPUP,
            'amount_usdt' => 75,
            'balance_after' => $balance,
            'description' => $description,
        ]);
    }

    $this->actingAs($user)->get(route('billing'))
        ->assertViewHas('billingCfg', fn (array $cfg): bool => array_column($cfg['ledger'], 'desc') === ['second', 'first']);
});

it('returns the live wallet state the page polls for', function (): void {
    $user = safetyTrader(safetyPlan(30), ['wallet_balance_usdt' => 12]);

    $this->actingAs($user)->getJson(route('billing.wallet-status'))
        ->assertOk()
        ->assertJsonPath('wallet_balance_usdt', 12)
        ->assertJsonPath('billing.wallet', 12)
        ->assertJsonPath('billing.minimumTopUp', 18)
        ->assertJsonPath('billing.ledger', []);
});

it('asks the gateway again after a failed minimum lookup', function (): void {
    safetyCoin();
    Http::fake([
        '*/min-amount*' => Http::sequence()->pushStatus(500)->pushStatus(500)->pushStatus(500)->push(['min_amount' => 1]),
        '*/estimate*' => Http::response(['estimated_amount' => 42]),
    ]);
    $user = safetyTrader(safetyPlan(30));

    $this->actingAs($user)->getJson(route('billing.min-amount', ['coin' => 'btc']))
        ->assertJsonPath('gateway_min_usdt', 0);
    $this->actingAs($user)->getJson(route('billing.min-amount', ['coin' => 'btc']))
        ->assertJsonPath('gateway_min_usdt', 42);
});

it('creates nothing when the e-mail link is only opened', function (): void {
    safetyCoin();
    fakeInvoiceGateway();
    $user = safetyTrader(safetyPlan(30));

    $this->get(quickTopUpUrl($user, 30))
        ->assertOk()
        ->assertSee('method="POST"', false);

    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

it('creates one invoice per e-mail link and reuses it while it is open', function (): void {
    safetyCoin();
    fakeInvoiceGateway();
    $user = safetyTrader(safetyPlan(30));
    $url = quickTopUpUrl($user, 30);

    $this->post($url)->assertRedirect('https://nowpayments.test/invoice-1');
    $this->post($url)->assertRedirect('https://nowpayments.test/invoice-1');

    expect(Payment::count())->toBe(1);

    Payment::query()->update(['status' => Payment::STATUS_FINISHED]);
    $this->post($url)->assertRedirect('https://nowpayments.test/invoice-1');

    expect(Payment::count())->toBe(2);
});

it('holds the e-mail link to the normal minimum and tells a signed-out trader', function (): void {
    safetyCoin();
    fakeInvoiceGateway();
    $user = safetyTrader(safetyPlan(30));

    $this->post(quickTopUpUrl($user, 2))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', 'Minimum top-up for BTC is 30.00 USDT.');

    expect(Payment::count())->toBe(0);
});

it('shows a flashed error on the sign-in page', function (): void {
    $this->withSession(['error' => 'Something about your top-up.'])
        ->get(route('login'))
        ->assertSee('Something about your top-up.');
});

it('refuses an invoice address that is not secure', function (): void {
    fakeInvoiceGateway('javascript:alert(1)');
    $user = safetyTrader(safetyPlan(30));

    $this->actingAs($user)->post(route('billing.topup'), ['amount_usdt' => 75])
        ->assertRedirect(route('billing'))
        ->assertSessionHas('error');

    expect(Payment::sole()->status)->toBe(Payment::STATUS_FAILED)
        ->and(Payment::sole()->invoice_url)->toBeNull();
});

it('keeps the e-mail address out of the order id', function (): void {
    fakeInvoiceGateway();
    $user = safetyTrader(safetyPlan(30), ['email' => 'private.person@example.test']);

    $this->actingAs($user)->post(route('billing.topup'), ['amount_usdt' => 75]);

    expect(Payment::sole()->order_id)->toMatch('/^order-[0-9a-f]{16}-'.Payment::sole()->id.'$/');
});
