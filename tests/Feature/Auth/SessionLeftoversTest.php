<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    prepareCoreBillingSchema();
});

it('drops the previous visitor\'s remember-me cookie when a sign-up link signs in someone else', function (): void {
    $previous = User::factory()->create(['remember_token' => 'previous-remember-token']);
    $token = str_repeat('d', 64);
    User::factory()->create(['status' => 'active', 'remember_token' => hash('sha256', $token)]);
    $recaller = Auth::guard('web')->getRecallerName();

    $this->actingAs($previous)
        ->withCookie($recaller, $previous->id.'|previous-remember-token|'.$previous->password)
        ->get('https://admin.kraite.test/register-handoff/'.$token)
        ->assertCookieExpired($recaller);
});

it('keeps exchange keys out of the session when a submitted form is refused', function (): void {
    $this->actingAs(User::factory()->create())
        ->from('/accounts')
        ->post(route('accounts.connectivity.test'), [
            'account_id' => 'not-a-number',
            'api_key' => 'typed-api-key',
            'api_secret' => 'typed-api-secret',
            'passphrase' => 'typed-passphrase',
        ])
        ->assertSessionHasErrors('account_id');

    expect(array_keys((array) session('_old_input')))->toBe(['account_id']);
});
