<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Kraite\Core\Notifications\AlertNotification;
use Tests\Support\CoreSchema;

/**
 * Closure for Notification::assertSentTo/Times callbacks that only matches
 * AlertNotifications carrying the password-reset canonical — so unrelated
 * AlertNotifications fired during the same request (e.g. observers, log
 * listeners) don't accidentally satisfy these assertions.
 */
function isPasswordResetNotification(): Closure
{
    return fn (AlertNotification $notification): bool => $notification->canonical === 'password_reset';
}

beforeEach(function () {
    Notification::fake();

    // The message builder looks up the sending server's public address.
    Http::fake(['api.ipify.org*' => Http::response('8.8.8.8')]);

    // The array cache store persists for the whole PHPUnit process, so
    // rate-limiter hits accumulate ACROSS tests — whether two tests share
    // a limiter minute-bucket then depends on wall-clock time, making the
    // throttle-adjacent tests flaky by time of day. Reset per test.
    Cache::flush();


    // The message builder names the sending host, so a send needs this table.
    CoreSchema::create('servers');
});

/**
 * Build a user + valid reset token in one shot, returning [User, token].
 *
 * @return array{0: User, 1: string}
 */
function makeUserWithToken(array $overrides = []): array
{
    $user = User::factory()->create($overrides);
    $token = Password::createToken($user);

    return [$user, $token];
}

describe('forgot-password POST — silent success + per-email rate limit', function () {
    it('returns the neutral status for an unknown email and sends nothing', function () {
        $unknown = 'ghost-'.uniqid().'@kraite.test';

        $this->post('/forgot-password', ['email' => $unknown])
            ->assertRedirect()
            ->assertSessionHas('status', 'If your email is part of our system, you will receive a reset link shortly.');

        Notification::assertNothingSent();
        expect(User::where('email', $unknown)->exists())->toBeFalse();
    });

    it('does not leak which addresses are registered (identical flash message)', function () {
        $known = User::factory()->create(['email' => 'known-'.uniqid().'@kraite.test']);
        $unknown = 'ghost-'.uniqid().'@kraite.test';

        $a = $this->post('/forgot-password', ['email' => $known->email])->getSession()->get('status');
        $b = $this->post('/forgot-password', ['email' => $unknown])->getSession()->get('status');

        expect($a)->toBe($b);
    });

    it('sends the reset e-mail to a registered address', function () {
        DB::table('kraite')->update(['notifications_enabled' => true]);
        $known = User::factory()->create(['email' => 'known-'.uniqid().'@kraite.test']);

        $this->post('/forgot-password', ['email' => $known->email]);

        Notification::assertSentToTimes($known, AlertNotification::class, 1);
        Notification::assertSentTo($known, AlertNotification::class, isPasswordResetNotification());
    });

    it('stops sending after five requests for one address within the minute', function () {
        DB::table('kraite')->update(['notifications_enabled' => true]);
        $known = User::factory()->create(['email' => 'known-'.uniqid().'@kraite.test']);

        // Each request comes from another address, so only the per-email limit
        // can stop the sixth one.
        foreach (range(1, 6) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$attempt])
                ->post('/forgot-password', ['email' => $known->email])
                ->assertSessionHas('status', 'If your email is part of our system, you will receive a reset link shortly.');
        }

        Notification::assertSentToTimes($known, AlertNotification::class, 5);
    });

});

describe('reset password POST — happy path', function () {
    it('updates the password, redirects to /login, sets the status flash, fires PasswordReset event', function () {
        Event::fake([PasswordReset::class]);
        [$user, $token] = makeUserWithToken(['name' => 'Pat Smith']);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'GoodPass1',
            'password_confirmation' => 'GoodPass1',
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Password updated. Please log in.')
            ->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        expect(Hash::check('GoodPass1', $fresh->password))->toBeTrue();
        expect($fresh->name)->toBe('Pat Smith');
        Event::assertDispatched(PasswordReset::class, fn ($e) => $e->user->is($user));
    });

    it('captures the name when the user record has no name', function () {
        [$user, $token] = makeUserWithToken(['name' => '']);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'name' => 'Sky River',
            'password' => 'GoodPass1',
            'password_confirmation' => 'GoodPass1',
        ])->assertRedirect(route('login'));

        expect($user->fresh()->name)->toBe('Sky River');
    });

    it('does NOT overwrite an existing name even if a name field is submitted', function () {
        [$user, $token] = makeUserWithToken(['name' => 'Original Name']);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'name' => 'Hijacker Name',
            'password' => 'GoodPass1',
            'password_confirmation' => 'GoodPass1',
        ])->assertRedirect(route('login'));

        expect($user->fresh()->name)->toBe('Original Name');
    });
});

describe('reset password POST — validation', function () {
    it('rejects passwords shorter than 8 characters', function () {
        [$user, $token] = makeUserWithToken();

        $this->from('/reset-password/'.$token)
            ->post('/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => 'Ab1',
                'password_confirmation' => 'Ab1',
            ])
            ->assertSessionHasErrors('password');

        expect(Hash::check('Ab1', $user->fresh()->password))->toBeFalse();
    });

    it('rejects a password that scores below the sign-up threshold', function (string $weak) {
        [$user, $token] = makeUserWithToken(['password' => 'Old-Secret-123']);

        $this->from('/reset-password/'.$token)
            ->post('/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => $weak,
                'password_confirmation' => $weak,
            ])
            ->assertSessionHasErrors('password');

        expect(Hash::check($weak, $user->fresh()->password))->toBeFalse();
    })->with(['UPPER123', 'password', 'Password1', 'aaaaaaaaaaaa']);

    it('rejects mismatched password confirmation', function () {
        [$user, $token] = makeUserWithToken();

        $this->from('/reset-password/'.$token)
            ->post('/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => 'GoodPass1',
                'password_confirmation' => 'GoodPass2',
            ])
            ->assertSessionHasErrors('password');
    });

    it('requires the name field when the user record has no name', function () {
        [$user, $token] = makeUserWithToken(['name' => '']);

        $this->from('/reset-password/'.$token)
            ->post('/reset-password', [
                'token' => $token,
                'email' => $user->email,
                // name omitted on purpose
                'password' => 'GoodPass1',
                'password_confirmation' => 'GoodPass1',
            ])
            ->assertSessionHasErrors('name');

        expect($user->fresh()->name ?? '')->toBe('');
    });
});

describe('reset password POST — invalid token paths', function () {
    it('redirects to the expired page when the token never existed', function () {
        $user = User::factory()->create();

        $this->post('/reset-password', [
            'token' => 'never-was-a-token',
            'email' => $user->email,
            'password' => 'GoodPass1',
            'password_confirmation' => 'GoodPass1',
        ])->assertRedirect(route('password.expired'));

        expect(Hash::check('GoodPass1', $user->fresh()->password))->toBeFalse();
    });

    it('rejects the second attempt with a single-use token (single-use enforcement)', function () {
        [$user, $token] = makeUserWithToken();

        // First use succeeds.
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'FirstPass1',
            'password_confirmation' => 'FirstPass1',
        ])->assertRedirect(route('login'));

        // Second use of the same token is rejected.
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SecondPass1',
            'password_confirmation' => 'SecondPass1',
        ])->assertRedirect(route('password.expired'));

        // Password must be the FIRST one — second attempt cannot have flipped it.
        expect(Hash::check('FirstPass1', $user->fresh()->password))->toBeTrue();
        expect(Hash::check('SecondPass1', $user->fresh()->password))->toBeFalse();
    });

    it('rejects a token older than the 15-minute window', function () {
        [$user, $token] = makeUserWithToken();

        // Backdate the token by 16 minutes.
        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(16)]);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'GoodPass1',
            'password_confirmation' => 'GoodPass1',
        ])->assertRedirect(route('password.expired'));

        expect(Hash::check('GoodPass1', $user->fresh()->password))->toBeFalse();
    });

});
