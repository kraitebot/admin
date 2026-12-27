<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\PasswordStrength;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

beforeEach(function (): void {
});

dataset('passwords', [
    'long passphrase' => ['correct horse battery', true],
    'common word' => ['password', false],
    'common word with capital and digit' => ['Password1', false],
    'short' => ['Ab1', false],
]);

it('scores passwords with the sign-up threshold', function (string $password, bool $accepted): void {
    expect(PasswordStrength::passes($password))->toBe($accepted);
})->with('passwords');

it('applies the sign-up rule when the password is changed on the profile', function (string $password, bool $accepted): void {
    $user = User::factory()->create(['password' => 'Old-Secret-123']);

    $response = $this->actingAs($user)->from('/profile')->put('/password', [
        'current_password' => 'Old-Secret-123',
        'password' => $password,
        'password_confirmation' => $password,
    ]);

    $accepted
        ? $response->assertSessionHasNoErrors()
        : $response->assertSessionHasErrorsIn('updatePassword', 'password');
    expect(Hash::check($password, $user->fresh()->password))->toBe($accepted);
})->with('passwords');

it('applies the sign-up rule on the reset link', function (string $password, bool $accepted): void {
    $user = User::factory()->create(['password' => 'Old-Secret-123']);
    $token = Password::createToken($user);

    $response = $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => $password,
        'password_confirmation' => $password,
    ]);

    $accepted ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('password');
    expect(Hash::check($password, $user->fresh()->password))->toBe($accepted);
})->with('passwords');
