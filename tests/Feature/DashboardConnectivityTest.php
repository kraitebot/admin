<?php

declare(strict_types=1);

use App\Services\Dashboard\DashboardPayload;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

/**
 * The trader dashboard's Server connectivity card lists the apiable fleet in
 * its idle state and fans the on-demand check out through the engine's
 * existing connectivity workflow (core API endpoints). These tests pin the
 * roster shaping: only API-calling, whitelist-needing hosts appear.
 */
beforeEach(function (): void {
    CoreSchema::create('servers');
});

afterEach(function (): void {
    Schema::dropIfExists('servers');
});

function buildConnectivityServers(): array
{
    $method = new ReflectionMethod(DashboardPayload::class, 'connectivityServers');

    return $method->invoke(app(DashboardPayload::class));
}

it('lists only apiable whitelist-needing servers for the connectivity card', function (): void {
    DB::table('servers')->insert([
        ['hostname' => 'eos', 'ip_address' => '204.168.137.153', 'is_apiable' => true, 'needs_whitelisting' => true, 'type' => 'worker'],
        ['hostname' => 'athena', 'ip_address' => '37.27.243.164', 'is_apiable' => true, 'needs_whitelisting' => true, 'type' => 'ingestion'],
        // Never tested: non-apiable web host, and an apiable host that
        // doesn't need exchange-side whitelisting.
        ['hostname' => 'pheme', 'ip_address' => '62.238.38.113', 'is_apiable' => false, 'needs_whitelisting' => false, 'type' => 'web'],
        ['hostname' => 'tyche', 'ip_address' => '204.168.135.246', 'is_apiable' => true, 'needs_whitelisting' => false, 'type' => 'worker'],
    ]);

    $rows = buildConnectivityServers();

    expect(array_column($rows, 'hostname'))->toBe(['athena', 'eos'])
        ->and($rows[0]['ip_address'])->toBe('37.27.243.164');
});

it('degrades to an empty roster when the servers table is unavailable', function (): void {
    Schema::dropIfExists('servers');

    expect(buildConnectivityServers())->toBe([]);
});

it('gates the connectivity start endpoint to the account owner', function (): void {
    CoreSchema::create('accounts');

    $owner = User::factory()->create(['email' => 'conn-owner@kraite.test']);
    $intruder = User::factory()->create(['email' => 'conn-intruder@kraite.test', 'is_admin' => false]);
    $accountId = DB::table('accounts')->insertGetId(['user_id' => $owner->id]);

    // Guests never reach it.
    $this->post('https://admin.kraite.test/dashboard/connectivity/test', ['account_id' => $accountId])
        ->assertRedirect();

    // Another user's account reads as nonexistent — same 404 surface as the
    // data feed, so account existence isn't leaked.
    $this->actingAs($intruder)
        ->post('https://admin.kraite.test/dashboard/connectivity/test', ['account_id' => $accountId])
        ->assertNotFound();

    Schema::dropIfExists('accounts');
});
