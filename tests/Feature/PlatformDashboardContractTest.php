<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CoreSchema;

/** What the browser dashboard and the phone dashboard are each sent. */
beforeEach(function (): void {
    CoreSchema::create('api_systems', 'accounts', 'symbols', 'exchange_symbols', 'exchange_symbol_prices', 'candles', 'positions', 'orders', 'account_balance_history', 'market_regime_snapshots');

    $this->trader = User::factory()->create(['utc_offset_minutes' => 120]);
    $this->accountId = DB::table('accounts')->insertGetId([
        'user_id' => $this->trader->id,
        'api_system_id' => DB::table('api_systems')->insertGetId(['name' => 'Binance', 'canonical' => 'binance']),
        'name' => 'Main',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('positions')->insert([
        'account_id' => $this->accountId, 'direction' => 'LONG', 'status' => 'closed',
        'closed_at' => '2026-07-25 14:30:00', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(function (): void {
    foreach (['market_regime_snapshots', 'account_balance_history', 'orders', 'positions', 'candles', 'exchange_symbol_prices', 'exchange_symbols', 'symbols', 'accounts', 'api_systems'] as $table) {
        Schema::dropIfExists($table);
    }
});

it('sends the browser the last close, the country offer and the disaster totals', function (): void {
    $data = $this->actingAs($this->trader)
        ->getJson(route('dashboard.data', ['account_id' => $this->accountId]), ['CF-IPCountry' => 'PT'])
        ->assertOk()
        ->json();

    expect($data['last_position_closed_at'])->toStartWith('2026-07-25T14:30:00')
        ->and($data['day_basis_hint']['country_code'])->toBe('PT')
        ->and($data['kpis'])->toHaveKeys(['open_long_max_pain_total', 'open_short_max_pain_total', 'open_positions_pnl']);
});

it('sends the phone the last close and the country offer without the browser-only totals', function (): void {
    Sanctum::actingAs($this->trader, ['dashboard:read']);

    $data = $this->getJson('https://api.kraite.com/v1/dashboard?account_id='.$this->accountId, ['CF-IPCountry' => 'PT'])
        ->assertOk()
        ->json('data.dashboard');

    expect($data['last_position_closed_at'])->toStartWith('2026-07-25T14:30:00')
        ->and($data['day_basis_hint']['country_code'])->toBe('PT')
        ->and($data['kpis'])->not->toHaveKey('open_long_max_pain_total')
        ->not->toHaveKey('open_positions_pnl');
});
