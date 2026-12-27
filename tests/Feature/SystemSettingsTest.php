<?php

declare(strict_types=1);

use App\Models\User;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\ModelLog;

function settingsAdmin(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'email' => 'settings-admin-'.str()->uuid().'@example.test',
        'is_admin' => true,
    ], $attributes));
}

/** The hidden page state an admin's settings form carries at this moment. */
function loadedSettings($test, User $admin): string
{
    return $test->actingAs($admin)->get(route('system.settings'))->viewData('loadedSettings');
}

/** @return array<string, mixed> a complete valid form post */
function settingsForm(string $loaded, array $overrides = []): array
{
    return array_merge([
        'loaded_settings' => $loaded,
        'allow_opening_positions' => 0,
        'can_trade' => 'inherit',
        'notifications_enabled' => 0,
        'td_correlation_type' => 'inherit',
        'corr_enabled' => 'inherit',
        'elast_enabled' => 'inherit',
        'trail_retention_hours' => null,
        'bscs_freshness_max_seconds' => 6900,
        'bscs_cooldown_hours' => 'inherit',
    ], $overrides);
}

it('shows database-backed runtime controls and read-only engine state to admins', function (): void {
    $admin = settingsAdmin();

    $this->actingAs($admin)
        ->get(route('system.settings'))
        ->assertOk()
        ->assertSee('Runtime settings')
        ->assertSee('Master trading')
        ->assertSee('BSCS score')
        ->assertSee('role="switch"', false)
        ->assertSee('@click="enabled = ! enabled"', false)
        ->assertSee('1 hour 55 minutes — default')
        ->assertSee('Use configured default — 4 hours')
        ->assertDontSee('name="bscs_freshness_max_seconds" type="number"', false)
        ->assertDontSee('name="bscs_cooldown_hours" type="number"', false)
        ->assertSee('0 purges immediately')
        ->assertSee(route('system.settings.update'), false);
});

it('renders labels without replacing numeric option values in the shared dropdown', function (): void {
    $numericOptions = $this->blade(
        '<x-form.select name="cooldown" value="4" :options="$options" />',
        ['options' => [4 => '4 hours', 6 => '6 hours']],
    );

    $numericOptions
        ->assertSee('\\u00224\\u0022:\\u00224 hours\\u0022', false)
        ->assertSee('@click="selected = \'4\'; open = false; $refs.trigger.focus()"', false)
        ->assertDontSee('@click="selected = \'4 hours\'; open = false', false);

    $plainList = $this->blade(
        '<x-form.select model="quote" :options="$options" />',
        ['options' => ['USDT', 'USDC']],
    );

    $plainList
        ->assertSee('@click="quote = \'USDT\'; open = false; $refs.trigger.focus()"', false)
        ->assertSee('@click="quote = \'USDC\'; open = false; $refs.trigger.focus()"', false);
});

it('prevents guests and traders from changing runtime settings', function (): void {
    $before = Kraite::findOrFail(1)->getRawOriginal();
    $payload = [
        'allow_opening_positions' => 1,
        'can_trade' => 1,
        'notifications_enabled' => 1,
        'td_correlation_type' => 'rolling',
        'corr_enabled' => 1,
        'elast_enabled' => 1,
        'trail_retention_hours' => 24,
        'bscs_freshness_max_seconds' => 6900,
    ];

    $this->patch(route('system.settings.update'), $payload)
        ->assertRedirect();

    expect(Kraite::findOrFail(1)->getRawOriginal())->toBe($before);

    $trader = User::factory()->create([
        'email' => 'settings-trader-'.str()->uuid().'@example.test',
        'is_admin' => false,
    ]);

    $this->actingAs($trader)
        ->patch(route('system.settings.update'), $payload)
        ->assertForbidden();

    expect(Kraite::findOrFail(1)->getRawOriginal())->toBe($before);
});

it('persists every editable runtime setting including explicit false values', function (): void {
    $admin = settingsAdmin();
    $before = Kraite::findOrFail(1);

    expect($before->allow_opening_positions)->toBeFalse()
        ->and($before->can_trade)->toBeNull()
        ->and($before->td_correlation_type)->toBeNull()
        ->and($before->bscs_block_threshold)->toBe(80);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), [
            'loaded_settings' => loadedSettings($this, $admin),
            'allow_opening_positions' => 0,
            'can_trade' => 0,
            'notifications_enabled' => 0,
            'td_correlation_type' => 'spearman',
            'corr_enabled' => 0,
            'elast_enabled' => 1,
            'trail_retention_hours' => 48,
            'bscs_freshness_max_seconds' => 7200,
            'bscs_cooldown_hours' => 12,
        ])
        ->assertRedirect(route('system.settings'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Runtime settings saved.');

    $engine = Kraite::findOrFail(1);

    expect($engine->allow_opening_positions)->toBeFalse()
        ->and($engine->can_trade)->toBeFalse()
        ->and($engine->notifications_enabled)->toBeFalse()
        ->and($engine->td_correlation_type)->toBe('spearman')
        ->and($engine->corr_enabled)->toBeFalse()
        ->and($engine->elast_enabled)->toBeTrue()
        ->and($engine->trail_retention_hours)->toBe(48)
        ->and($engine->bscs_freshness_max_seconds)->toBe(7200)
        ->and($engine->bscs_cooldown_hours)->toBe(12)
        ->and(Kraite::canTrade())->toBeFalse()
        ->and(Kraite::notificationsEnabled())->toBeFalse()
        ->and(Kraite::correlationType())->toBe('spearman');
});

it('persists the enabled new-position switch value', function (): void {
    $admin = settingsAdmin();

    expect(Kraite::findOrFail(1)->allow_opening_positions)->toBeFalse();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), [
            'loaded_settings' => loadedSettings($this, $admin),
            'allow_opening_positions' => 1,
            'can_trade' => 'inherit',
            'notifications_enabled' => 'inherit',
            'td_correlation_type' => 'inherit',
            'corr_enabled' => 'inherit',
            'elast_enabled' => 'inherit',
            'trail_retention_hours' => null,
            'bscs_freshness_max_seconds' => 6900,
            'bscs_cooldown_hours' => 4,
        ])
        ->assertSessionHasNoErrors();

    expect(Kraite::findOrFail(1)->allow_opening_positions)->toBeTrue();
});

it('preserves inherited defaults as null overrides', function (): void {
    $admin = settingsAdmin();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), [
            'loaded_settings' => loadedSettings($this, $admin),
            'allow_opening_positions' => 1,
            'can_trade' => 'inherit',
            'notifications_enabled' => 'inherit',
            'td_correlation_type' => 'inherit',
            'corr_enabled' => 'inherit',
            'elast_enabled' => 'inherit',
            'trail_retention_hours' => null,
            'bscs_freshness_max_seconds' => 6900,
            'bscs_cooldown_hours' => 'inherit',
        ])
        ->assertSessionHasNoErrors();

    $engine = Kraite::findOrFail(1);

    expect($engine->can_trade)->toBeNull()
        ->and($engine->notifications_enabled)->toBeNull()
        ->and($engine->td_correlation_type)->toBeNull()
        ->and($engine->corr_enabled)->toBeNull()
        ->and($engine->elast_enabled)->toBeNull()
        ->and($engine->trail_retention_hours)->toBeNull()
        ->and($engine->bscs_cooldown_hours)->toBeNull();
});

it('rejects invalid runtime settings without changing the singleton', function (): void {
    $admin = settingsAdmin();
    $before = Kraite::findOrFail(1)->getRawOriginal();
    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->from(route('system.settings'))
        ->patch(route('system.settings.update'), [
            'loaded_settings' => $loaded,
            'allow_opening_positions' => 1,
            'can_trade' => 'yes',
            'notifications_enabled' => 1,
            'td_correlation_type' => 'invented',
            'corr_enabled' => 'on',
            'elast_enabled' => 1,
            'trail_retention_hours' => -1,
            'bscs_freshness_max_seconds' => 7000,
            'bscs_cooldown_hours' => 3,
        ])
        ->assertRedirect(route('system.settings'))
        ->assertInvalid([
            'can_trade',
            'td_correlation_type',
            'corr_enabled',
            'trail_retention_hours',
            'bscs_freshness_max_seconds',
            'bscs_cooldown_hours',
        ]);

    expect(Kraite::findOrFail(1)->getRawOriginal())->toBe($before);
});

it('does not write an audit event when submitted values do not change', function (): void {
    $admin = settingsAdmin();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), [
            'loaded_settings' => loadedSettings($this, $admin),
            'allow_opening_positions' => 0,
            'can_trade' => 'inherit',
            'notifications_enabled' => 0,
            'td_correlation_type' => 'inherit',
            'corr_enabled' => 'inherit',
            'elast_enabled' => 'inherit',
            'trail_retention_hours' => null,
            'bscs_freshness_max_seconds' => 6900,
        ])
        ->assertSessionHasNoErrors();

    expect(ModelLog::query()
        ->where('event_type', 'runtime_settings_updated')
        ->exists())->toBeFalse();
});

it('audits a sanitized before and after snapshot with the admin actor', function (): void {
    $admin = settingsAdmin(['name' => 'Runtime Operator']);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), [
            'loaded_settings' => loadedSettings($this, $admin),
            'allow_opening_positions' => 1,
            'can_trade' => 1,
            'notifications_enabled' => 0,
            'td_correlation_type' => 'pearson',
            'corr_enabled' => 1,
            'elast_enabled' => 0,
            'trail_retention_hours' => 24,
            'bscs_freshness_max_seconds' => 7200,
        ])
        ->assertSessionHasNoErrors();

    $log = ModelLog::query()
        ->where('event_type', 'runtime_settings_updated')
        ->sole();

    expect($log->relatable_type)->toBe(User::class)
        ->and($log->relatable_id)->toBe($admin->id)
        ->and($log->metadata['actor_id'])->toBe($admin->id)
        ->and($log->metadata['actor_name'])->toBe('Runtime Operator')
        ->and($log->metadata['before'])->toHaveKeys([
            'allow_opening_positions',
            'can_trade',
            'notifications_enabled',
            'td_correlation_type',
            'corr_enabled',
            'elast_enabled',
            'trail_retention_hours',
            'bscs_freshness_max_seconds',
        ])
        ->and($log->metadata['after']['can_trade'])->toBeTrue()
        ->and($log->metadata)->not->toHaveKeys([
            'binance_api_key',
            'resend_api_key',
        ]);
});

it('refuses a save from an outdated page and names what changed elsewhere', function (): void {
    $admin = settingsAdmin();
    $loaded = loadedSettings($this, $admin);

    // Another administrator suspends trading after the page was opened.
    Kraite::findOrFail(1)->forceFill(['can_trade' => false])->save();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['can_trade' => 'inherit', 'corr_enabled' => 0]))
        ->assertRedirect(route('system.settings'))
        ->assertSessionHasErrors(['loaded_settings']);

    expect(Kraite::findOrFail(1)->can_trade)->toBeFalse()
        ->and(Kraite::findOrFail(1)->corr_enabled)->toBeNull()
        ->and(ModelLog::query()->where('event_type', 'runtime_settings_updated')->exists())->toBeFalse()
        ->and(session('errors')->first('loaded_settings'))->toContain('Master trading')
        ->and(session()->getOldInput())->toBe([]);
});

it('saves from a current page while unrelated engine fields keep moving', function (): void {
    $admin = settingsAdmin();
    $loaded = loadedSettings($this, $admin);

    Kraite::findOrFail(1)->forceFill(['bscs_score' => 55, 'bscs_synced_at' => now()])->save();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['corr_enabled' => 0]))
        ->assertSessionHasNoErrors();

    expect(Kraite::findOrFail(1)->corr_enabled)->toBeFalse();
});

it('labels the inherit choices with the configured values, not the stored overrides', function (): void {
    config([
        'kraite.positions.trail_retention_hours' => 0,
        'kraite.notifications_enabled' => true,
        'kraite.correlation.enabled' => true,
        'kraite.token_discovery.correlation_type' => 'rolling',
        'kraite.market_regime.cooldown.hours' => 4,
    ]);
    Kraite::findOrFail(1)->forceFill([
        'trail_retention_hours' => 48,
        'notifications_enabled' => false,
        'corr_enabled' => false,
        'td_correlation_type' => 'spearman',
        'bscs_cooldown_hours' => 72,
    ])->save();

    $this->actingAs(settingsAdmin())
        ->get(route('system.settings'))
        ->assertOk()
        ->assertViewHas('defaults', fn (array $defaults): bool => $defaults['trail_retention_hours'] === 0
            && $defaults['notifications_enabled'] === true
            && $defaults['corr_enabled'] === true
            && $defaults['td_correlation_type'] === 'rolling'
            && $defaults['bscs_cooldown_hours'] === 4)
        ->assertSee('Blank inherits 0h')
        ->assertSee('Use configured default — rolling')
        ->assertDontSee('Blank inherits 48h');
});

it('keeps stored values outside the lists saveable without offering them as new choices', function (): void {
    $admin = settingsAdmin();
    Kraite::findOrFail(1)->forceFill(['bscs_freshness_max_seconds' => 600, 'bscs_cooldown_hours' => 3])->save();

    $this->actingAs($admin)
        ->get(route('system.settings'))
        ->assertSee('600 seconds — stored value')
        ->assertSee('3 hours — stored value');

    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, [
            'allow_opening_positions' => 1,
            'bscs_freshness_max_seconds' => '600',
            'bscs_cooldown_hours' => '3',
        ]))
        ->assertSessionHasNoErrors();

    expect(Kraite::findOrFail(1)->allow_opening_positions)->toBeTrue()
        ->and((int) Kraite::findOrFail(1)->bscs_freshness_max_seconds)->toBe(600);

    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['bscs_freshness_max_seconds' => 601, 'bscs_cooldown_hours' => 5]))
        ->assertSessionHasErrors(['bscs_freshness_max_seconds', 'bscs_cooldown_hours']);
});

it('writes no history when a stored cooldown is resubmitted unchanged, and lists real changes', function (): void {
    $admin = settingsAdmin();
    Kraite::findOrFail(1)->forceFill(['bscs_cooldown_hours' => 12])->save();
    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['bscs_cooldown_hours' => '12']))
        ->assertSessionHasNoErrors();

    expect(ModelLog::query()->where('event_type', 'runtime_settings_updated')->exists())->toBeFalse();

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['can_trade' => 0, 'bscs_cooldown_hours' => '24']))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->get(route('system.settings'))
        ->assertSee('Master trading: default → off')
        ->assertSee('Cooldown window: 12 h → 24 h')
        ->assertDontSee('Correlation series: ');
});

it('keeps a stored cooldown of zero saveable', function (): void {
    $admin = settingsAdmin();
    Kraite::findOrFail(1)->forceFill(['bscs_cooldown_hours' => 0])->save();
    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, [
            'allow_opening_positions' => 1,
            'bscs_cooldown_hours' => '0',
        ]))
        ->assertSessionHasNoErrors();

    expect(Kraite::findOrFail(1)->allow_opening_positions)->toBeTrue()
        ->and((int) Kraite::findOrFail(1)->bscs_cooldown_hours)->toBe(0);
});

it('does not offer zero as a new cooldown choice', function (): void {
    $admin = settingsAdmin();
    $loaded = loadedSettings($this, $admin);

    $this->actingAs($admin)
        ->patch(route('system.settings.update'), settingsForm($loaded, ['bscs_cooldown_hours' => '0']))
        ->assertSessionHasErrors(['bscs_cooldown_hours']);
});
