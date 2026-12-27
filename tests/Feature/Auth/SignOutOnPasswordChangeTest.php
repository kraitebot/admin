<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

beforeEach(function (): void {
});

function sessionHashFor(string $passwordHash): array
{
    return ['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($passwordHash)];
}

function givePhoneTo(User $user): void
{
    $user->createToken('phone');
    DB::table('app_push_devices')->insert([
        'user_id' => $user->id,
        'expo_push_token' => 'ExponentPushToken[y]',
        'token_hash' => hash('sha256', 'y'.$user->id),
        'device_name' => 'iPhone',
        'last_registered_at' => now(),
    ]);
}

function expectPhoneSignedOut(User $user): void
{
    expect($user->tokens()->count())->toBe(0)
        ->and(DB::table('app_push_devices')->where('user_id', $user->id)->whereNull('disabled_at')->count())->toBe(0);
}

it('keeps the browser that changed the password and signs out every other browser and the phone', function (): void {
    $user = User::factory()->create();
    $oldHash = $user->password;
    givePhoneTo($user);

    $this->actingAs($user)->get('/profile')->assertOk();

    $this->from('/profile')->put('/password', [
        'current_password' => 'password',
        'password' => 'Brand-new-Secret-9',
        'password_confirmation' => 'Brand-new-Secret-9',
    ])->assertSessionHasNoErrors();

    $this->get('/profile')->assertOk();
    $this->assertAuthenticatedAs($user);
    expectPhoneSignedOut($user);

    // A second browser still carries the old password's fingerprint.
    $this->flushSession();
    Auth::forgetGuards();
    $this->actingAs($user->fresh())->withSession(sessionHashFor($oldHash))->get('/profile')
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

it('signs out every browser and the phone on a reset through the email link', function (): void {
    $user = User::factory()->create();
    $oldHash = $user->password;
    givePhoneTo($user);
    $token = Password::createToken($user);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'Brand-new-Secret-9',
        'password_confirmation' => 'Brand-new-Secret-9',
    ])->assertRedirect(route('login'));

    expectPhoneSignedOut($user);

    $this->actingAs($user->fresh())->withSession(sessionHashFor($oldHash))->get('/profile')
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

it('leaves another trader signed in', function (): void {
    $other = User::factory()->create();
    givePhoneTo($other);
    $user = User::factory()->create();
    $token = Password::createToken($user);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'Brand-new-Secret-9',
        'password_confirmation' => 'Brand-new-Secret-9',
    ]);

    expect($other->tokens()->count())->toBe(1);
});
