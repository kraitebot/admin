<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Models\Account;

beforeEach(function (): void {
    prepareCoreBillingSchema();
});

it('shows the name field to a nameless user with a valid link and saves what they type', function (): void {
    $user = User::factory()->create(['name' => '']);
    $token = Password::createToken($user);

    $this->get('/reset-password/'.$token.'?email='.urlencode($user->email))
        ->assertOk()
        ->assertSee('name="name"', false);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'name' => 'Sky River',
        'password' => 'Brand-new-Secret-9',
        'password_confirmation' => 'Brand-new-Secret-9',
    ])->assertRedirect(route('login'));

    expect($user->fresh()->name)->toBe('Sky River');
});

it('hides the name field for a named user and for a link that is not valid', function (): void {
    $named = User::factory()->create(['name' => 'Pat']);
    $this->get('/reset-password/'.Password::createToken($named).'?email='.urlencode($named->email))
        ->assertOk()->assertDontSee('name="name"', false);

    $nameless = User::factory()->create(['name' => '']);
    $this->get('/reset-password/made-up?email='.urlencode($nameless->email))
        ->assertOk()->assertDontSee('name="name"', false);
});

it('answers a list instead of text without a server error', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->from('/confirm-password')->post('/confirm-password', ['password' => ['x']])
        ->assertSessionHasErrors('password');
    $this->from('/profile')->put('/password', ['current_password' => ['x'], 'password' => ['y']])
        ->assertSessionHasErrorsIn('updatePassword', ['current_password', 'password']);
});

it('answers a list on the reset endpoints without a server error', function (): void {
    $this->post('/reset-password', ['token' => ['x'], 'email' => ['y'], 'password' => ['z']])
        ->assertSessionHasErrors(['token', 'email', 'password']);
    $this->get('/reset-password/abc?email[]=x')->assertOk();
});

it('accepts every boolean spelling of an accepted day basis and needs an offset for it', function (mixed $accept): void {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/profile/day-basis-hint', ['country_code' => 'PT', 'accept' => $accept])
        ->assertUnprocessable()->assertJsonValidationErrors('utc_offset_minutes');
})->with([true, 1, '1']);

it('declines a day basis with a null offset even when the stored offset is no longer offered', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['utc_offset_minutes' => 37]);

    $this->actingAs($user->fresh())->postJson('/profile/day-basis-hint', ['country_code' => 'PT', 'accept' => false, 'utc_offset_minutes' => null])
        ->assertOk();

    expect($user->fresh()->basis_hint_country)->toBe('PT');
});

it('refuses a country code that is not two letters', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson('/profile/day-basis-hint', ['country_code' => '12', 'accept' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('country_code');
});

it('drops the previous trader session when a handoff link signs another trader in', function (): void {
    $first = User::factory()->create();
    $token = str_repeat('g', 64);
    $second = User::factory()->create(['status' => 'active', 'remember_token' => hash('sha256', $token)]);

    $this->actingAs($first)->withSession(['auth.password_confirmed_at' => time(), 'url.intended' => '/profile'])
        ->get('https://admin.kraite.test/register-handoff/'.$token)
        ->assertRedirect(route('dashboard', absolute: false))
        ->assertSessionMissing('auth.password_confirmed_at')
        ->assertSessionMissing('url.intended');

    $this->assertAuthenticatedAs($second);
});

it('clears the mail bounce mark when the address changes and keeps it otherwise', function (): void {
    if (! Schema::hasColumn('users', 'behaviours')) {
    }
    $user = User::factory()->create(['name' => 'Pat']);
    DB::table('users')->where('id', $user->id)->update(['behaviours' => json_encode(['should_announce_bounced_email' => true, 'other' => 1])]);

    $this->actingAs($user->fresh())->patch('/profile', ['name' => 'Pat B', 'email' => $user->email])->assertSessionHasNoErrors();
    expect(json_decode(DB::table('users')->find($user->id)->behaviours, true))->toHaveKey('should_announce_bounced_email');

    $this->actingAs($user->fresh())->patch('/profile', ['name' => 'Pat B', 'email' => 'fresh@kraite.test'])->assertSessionHasNoErrors();
    expect(json_decode(DB::table('users')->find($user->id)->behaviours, true))->toBe(['other' => 1]);
});

it('does not send a trader to a sysadmin page after confirming a password or an email address', function (string $route): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)->withSession(['url.intended' => 'https://admin.kraite.test/system/dashboard']);
    $response = $route === 'confirm'
        ? $this->post('/confirm-password', ['password' => 'password'])
        : ($route === 'prompt' ? $this->get('/verify-email') : $this->post('/email/verification-notification'));

    $response->assertRedirect(route('dashboard', absolute: false));
})->with(['confirm', 'prompt', 'resend']);

it('still returns a trader to their own intended page after confirming a password', function (): void {
    $this->actingAs(User::factory()->create())
        ->withSession(['url.intended' => 'https://admin.kraite.test/profile'])
        ->post('/confirm-password', ['password' => 'password'])
        ->assertRedirect('https://admin.kraite.test/profile');
});

it('answers the mobile API in JSON without a JSON header', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);
    Laravel\Sanctum\Sanctum::actingAs($admin, ['dashboard:read']);

    $this->get('https://'.config('domains.api').'/v1/dashboard', ['Accept' => '*/*'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Trader access required.');
});

it('answers a guest on the mobile API in JSON without a JSON header', function (): void {
    $this->get('https://'.config('domains.api').'/v1/dashboard', ['Accept' => '*/*'])
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);
});

it('limits where forms can be sent to the site and the payment page', function (): void {
    $policy = $this->get('/login')->headers->get('Content-Security-Policy');

    expect($policy)->toContain("form-action 'self' https://nowpayments.io https://*.nowpayments.io;")
        ->not->toContain('fonts.googleapis.com')
        ->not->toContain('fonts.gstatic.com');
});

it('checks a password hash even when no account has that address', function (): void {
    $hasher = Mockery::mock(app('hash'));
    $hasher->shouldReceive('check')->once()->andReturnFalse();
    Hash::swap($hasher);

    $this->postJson('https://'.config('domains.api').'/v1/auth/token', ['email' => 'nobody@kraite.test', 'password' => 'whatever'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('never writes exchange keys into the change log', function (): void {
    foreach (['binance_api_key', 'binance_api_secret', 'credentials'] as $column) {
        if (! Schema::hasColumn('accounts', $column)) {
        }
    }
    $account = Account::query()->create(['name' => 'Keys', 'user_id' => 1, 'binance_api_key' => 'plain-key-one', 'can_trade' => false]);
    $account->binance_api_key = 'plain-key-two';
    $account->binance_api_secret = 'plain-secret';
    $account->save();

    $logs = DB::table('model_logs')->whereIn('attribute_name', ['binance_api_key', 'binance_api_secret'])->get();
    $stored = DB::table('accounts')->find($account->id);

    expect($logs)->not->toBeEmpty()
        ->and(json_encode($logs))->not->toContain($stored->binance_api_key)
        ->not->toContain($stored->binance_api_secret)
        ->and($logs->pluck('new_value')->unique()->all())->toBe(['[redacted]'])
        ->and(DB::table('model_logs')->where('attribute_name', 'name')->value('new_value'))->toBe('Keys');
});
