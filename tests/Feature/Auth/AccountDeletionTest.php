<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kraite\Core\Models\Account;

beforeEach(function (): void {
    prepareAccountDeletionSchema();
});

function deleteOwnAccount(User $user): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->from('/profile')->delete('/profile', ['password' => 'password']);
}

function seedAccountFor(User $user): int
{
    return (int) DB::table('accounts')->insertGetId([
        'name' => 'Main Binance',
        'user_id' => $user->id,
        'binance_api_key' => 'cipher-key',
        'binance_api_secret' => 'cipher-secret',
        'bitget_passphrase' => 'cipher-pass',
        'can_trade' => true,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function seedSignInArtifacts(User $user): void
{
    $user->passkeys()->create(['name' => 'iPhone', 'credential_id' => 'cred-'.$user->id, 'credential' => []]);
    $user->createToken('phone');
    DB::table('app_push_devices')->insert([
        'user_id' => $user->id,
        'expo_push_token' => 'ExponentPushToken[x]',
        'token_hash' => hash('sha256', 'x'.$user->id),
        'device_name' => 'iPhone',
        'last_registered_at' => now(),
    ]);
}

function logAccountAttribute(int $accountId, string $attribute, string $value): void
{
    DB::table('model_logs')->insert([
        'loggable_type' => Account::class,
        'loggable_id' => $accountId,
        'event_type' => 'attribute_changed',
        'attribute_name' => $attribute,
        'new_value' => $value,
    ]);
}

it('removes the login, passkeys, tokens, push devices and keys and hard deletes a user with no money history', function (): void {
    $user = User::factory()->create();
    seedSignInArtifacts($user);
    $accountId = seedAccountFor($user);
    logAccountAttribute($accountId, 'binance_api_secret', 'cipher-secret');
    logAccountAttribute($accountId, 'can_trade', '1');

    // A connectivity draft that was already force deleted leaves only its log.
    logAccountAttribute(999, 'user_id', (string) $user->id);
    logAccountAttribute(999, 'binance_api_key', 'cipher-draft');

    deleteOwnAccount($user)->assertSessionHasNoErrors()->assertRedirect('/');

    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['id' => $user->id]);
    $this->assertDatabaseMissing('passkeys', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
    $this->assertDatabaseMissing('app_push_devices', ['user_id' => $user->id]);

    $account = DB::table('accounts')->find($accountId);
    expect($account->binance_api_key)->toBeNull()
        ->and($account->binance_api_secret)->toBeNull()
        ->and($account->bitget_passphrase)->toBeNull()
        ->and((bool) $account->can_trade)->toBeFalse()
        ->and((bool) $account->is_active)->toBeFalse()
        ->and($account->deleted_at)->not->toBeNull()
        ->and($account->name)->toBe('Deleted account '.$accountId);

    expect(DB::table('model_logs')->whereIn('attribute_name', ['binance_api_key', 'binance_api_secret'])->count())->toBe(0)
        ->and(DB::table('model_logs')->where('attribute_name', 'can_trade')->count())->toBe(1);
});

it('keeps payment and wallet rows without name or email and leaves an unusable anonymous user', function (): void {
    $user = User::factory()->create(['name' => 'Jane Trader', 'email' => 'jane@kraite.test']);
    DB::table('users')->where('id', $user->id)->update(['subscription_id' => 1, 'subscription_renews_at' => now()->addMonth()]);
    seedSignInArtifacts($user);

    $paymentId = (int) DB::table('payments')->insertGetId([
        'user_id' => $user->id,
        'order_id' => 'x',
        'price_amount' => 50,
        'status' => 'finished',
    ]);
    $orderId = 'order-'.Str::slug('jane@kraite.test').'-'.$paymentId;
    DB::table('payments')->where('id', $paymentId)->update([
        'order_id' => $orderId,
        'raw_payload' => json_encode(['order_id' => $orderId, 'order_description' => 'Kraite wallet top-up · jane@kraite.test', 'payment_status' => 'finished']),
    ]);
    DB::table('wallet_transactions')->insert([
        'user_id' => $user->id,
        'type' => 'credit_topup',
        'amount_usdt' => 50,
        'balance_after' => 50,
        'description' => 'NOWPayments top-up #'.$orderId.' for Jane Trader <jane@kraite.test>',
        'meta' => json_encode(['note' => 'jane@kraite.test', 'payment_id' => $paymentId]),
    ]);

    deleteOwnAccount($user)->assertSessionHasNoErrors()->assertRedirect('/');

    $this->assertGuest();

    $dump = json_encode([
        DB::table('users')->where('id', $user->id)->get(),
        DB::table('payments')->get(),
        DB::table('wallet_transactions')->get(),
    ]);
    expect(Str::lower($dump))->not->toContain('jane');

    $row = DB::table('users')->find($user->id);
    expect((bool) $row->is_active)->toBeFalse()
        ->and((bool) $row->can_trade)->toBeFalse()
        ->and($row->status)->toBe('deleted')
        ->and($row->subscription_id)->toBeNull()
        ->and($row->remember_token)->toBeNull();

    expect((float) DB::table('payments')->find($paymentId)->price_amount)->toBe(50.0)
        ->and(DB::table('wallet_transactions')->where('user_id', $user->id)->count())->toBe(1);
    $this->assertDatabaseMissing('passkeys', ['user_id' => $user->id]);

    $this->post('/login', ['email' => 'jane@kraite.test', 'password' => 'password']);
    $this->assertGuest();
});

it('changes nothing and keeps the trader signed in when the removal fails half way', function (): void {
    $user = User::factory()->create();
    seedSignInArtifacts($user);
    $accountId = seedAccountFor($user);
    DB::statement('create trigger block_user_delete before delete on users begin select raise(abort, \'blocked\'); end');

    deleteOwnAccount($user)
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseHas('passkeys', ['user_id' => $user->id]);
    $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id]);
    expect(DB::table('accounts')->find($accountId)->binance_api_key)->toBe('cipher-key');
});

it('still finds the payment of a deleted trader when the gateway reports it later, without taking the email back', function (): void {
    $user = User::factory()->create(['email' => 'jane@kraite.test']);
    $paymentId = (int) DB::table('payments')->insertGetId(['user_id' => $user->id, 'order_id' => 'x', 'price_amount' => 50]);
    $orderId = 'order-janekraitetest-'.$paymentId;
    DB::table('payments')->where('id', $paymentId)->update(['order_id' => $orderId]);

    deleteOwnAccount($user);

    $payment = \App\Services\AccountDeletion::anonymisedPayment($orderId);
    expect($payment?->getKey())->toBe($paymentId)
        ->and(\App\Services\AccountDeletion::withoutIdentity($payment, ['order_id' => $orderId, 'order_description' => 'jane@kraite.test', 'payment_status' => 'finished']))
        ->toBe(['order_id' => 'order-deleted-'.$paymentId, 'payment_status' => 'finished'])
        ->and(\App\Services\AccountDeletion::anonymisedPayment('order-janekraitetest-'.($paymentId + 1)))->toBeNull();
});

it('credits a late top-up of a deleted trader without bringing the email or the old order id back', function (): void {
    $user = User::factory()->create(['email' => 'jane@kraite.test']);
    $paymentId = (int) DB::table('payments')->insertGetId(['user_id' => $user->id, 'order_id' => 'x', 'price_amount' => 50, 'status' => 'waiting']);
    $orderId = 'order-janekraitetest-'.$paymentId;
    DB::table('payments')->where('id', $paymentId)->update(['order_id' => $orderId]);

    deleteOwnAccount($user);

    app(\App\Services\Billing\NowPaymentsWebhookProcessor::class)->process([
        'payment_id' => 'gateway-1',
        'order_id' => $orderId,
        'order_description' => 'Kraite wallet top-up · jane@kraite.test',
        'customer_email' => 'jane@kraite.test',
        'payment_status' => 'finished',
        'outcome_amount' => 50,
        'outcome_currency' => 'usdttrc20',
    ]);

    expect((float) DB::table('users')->where('id', $user->id)->value('wallet_balance_usdt'))->toBe(50.0)
        ->and((string) json_encode([DB::table('payments')->get(), DB::table('wallet_transactions')->get()]))
        ->not->toContain('jane');
});

it('cuts a scrubbed wallet description back to what the column holds', function (): void {
    $user = User::factory()->create(['name' => 'Bob']);
    DB::table('wallet_transactions')->insert([
        'user_id' => $user->id,
        'type' => 'credit_admin',
        'amount_usdt' => 1,
        'balance_after' => 1,
        'description' => str_repeat('Bob ', 63),
    ]);

    deleteOwnAccount($user)->assertSessionHasNoErrors();

    $description = (string) DB::table('wallet_transactions')->where('user_id', $user->id)->value('description');
    expect($description)->toStartWith('deleted user ')
        ->and(mb_strlen($description))->toBeLessThanOrEqual(255);
});

it('leaves no trial behind that a late top-up could try to renew', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['trial_started_at' => now()]);
    DB::table('payments')->insert(['user_id' => $user->id, 'order_id' => 'order-trial', 'price_amount' => 50]);

    deleteOwnAccount($user);

    expect(DB::table('users')->where('id', $user->id)->value('trial_started_at'))->toBeNull();
});

it('locks payments before the user row, in the order a payment notice takes them', function (): void {
    $user = User::factory()->create();
    DB::table('payments')->insert(['user_id' => $user->id, 'order_id' => 'order-lock-order', 'price_amount' => 50]);

    $reads = [];
    DB::listen(function ($query) use (&$reads): void {
        if (preg_match('/\Aselect .* from "(users|payments)"/', $query->sql, $match) === 1) {
            $reads[] = $match[1];
        }
    });

    app(\App\Services\AccountDeletion::class)->delete($user);

    expect($reads[0] ?? null)->toBe('payments');
});

it('refuses a list instead of a password', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->from('/profile')->delete('/profile', ['password' => ['password']])
        ->assertSessionHasErrorsIn('userDeletion', 'password');

    expect($user->fresh())->not->toBeNull();
});

it('says on the profile page that payment records are kept and open positions must be closed first', function (): void {
    $this->actingAs(User::factory()->create())->get('/profile')
        ->assertOk()
        ->assertSee('Payment and wallet records are kept without your name or email')
        ->assertSee('an account with open positions cannot be deleted')
        ->assertDontSee('configuration and history are removed');
});
