<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

/**
 * The market-regime feed any signed-in trader can read, run against the shared
 * engine columns only (the manual-override columns no longer exist there).
 */
beforeEach(function (): void {
    CoreSchema::create('market_regime_snapshots');
});

afterEach(function (): void {
    Schema::dropIfExists('market_regime_snapshots');
});

it('serves the regime reading to a trader without any fleet-wide book figures', function (): void {
    DB::table('market_regime_snapshots')->insert([
        'computed_at' => now(), 'bscs_score' => 67, 'bscs_band' => 'fragile', 'vol_expansion_fired' => true,
    ]);
    DB::table('kraite')->where('id', 1)->update(['bscs_score' => 67, 'bscs_band' => 'fragile', 'bscs_synced_at' => now()]);

    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->get(route('bscs.data'))
        ->assertOk()
        ->assertJsonPath('score', 67)
        ->assertJsonPath('band', 'fragile')
        ->assertJsonPath('is_stale', false)
        ->assertJsonPath('sub_signals.vol_expansion.fired', true)
        ->assertJsonPath('timeline.0.score', 67)
        ->assertJsonPath('timeline.0.signals.vol_expansion.fired', true)
        ->assertJsonMissingPath('portfolio_risk')
        ->assertJsonMissingPath('override_reason');
});

it('has no manual override endpoints', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    foreach (['engage', 'clear'] as $action) {
        $this->actingAs($admin)
            ->post("https://admin.kraite.test/system/bscs/override/{$action}", ['hours' => 4, 'reason' => 'test'])
            ->assertNotFound();
    }

    expect(Route::has('system.bscs.override.engage'))->toBeFalse()
        ->and(Route::has('system.bscs.override.clear'))->toBeFalse();
});
