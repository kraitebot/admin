<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\User;

beforeEach(function (): void {
    prepareCoreBillingSchema();
    Cache::flush();
    Http::preventStrayRequests();
});

function guardTrader(): User
{
    return User::create([
        'name' => 'Trader',
        'email' => 'guard-trader@example.test',
        'password' => bcrypt('password'),
        'status' => 'active',
        'is_active' => true,
    ]);
}

function guardLink(User $user, int $minutes = 60): string
{
    return URL::temporarySignedRoute('billing.quick-topup', now()->addMinutes($minutes), [
        'user' => $user->id,
        'amount' => 30,
        'coin' => 'btc',
    ]);
}

it('refuses an e-mail top-up link that was changed or has expired', function (string $method): void {
    $user = guardTrader();
    $changed = str_replace('amount=30', 'amount=900', guardLink($user));
    $expired = guardLink($user, 1);

    $this->{$method}($changed)->assertForbidden();
    $this->travel(2)->minutes();
    $this->{$method}($expired)->assertForbidden();

    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
})->with(['get', 'post']);

it('refuses a top-up amount that is not a positive number', function (mixed $amount): void {
    $this->actingAs(guardTrader())
        ->post(route('billing.topup'), ['amount_usdt' => $amount])
        ->assertSessionHasErrors('amount_usdt');

    expect(Payment::count())->toBe(0);
    Http::assertNothingSent();
})->with(['missing' => [null], 'zero' => [0], 'negative' => [-5], 'text' => ['lots']]);

it('stops the eleventh top-up attempt within a minute', function (): void {
    $this->actingAs(guardTrader());

    foreach (range(1, 10) as $attempt) {
        $this->post(route('billing.topup'), ['amount_usdt' => 0])->assertRedirect();
    }

    $this->post(route('billing.topup'), ['amount_usdt' => 0])->assertTooManyRequests();
});
