<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Support\MaintenanceMode;
use Tests\Support\CoreSchema;

/**
 * The Infra console page is scoped to the SERVER layer: it server-renders the
 * egress-IP allowlist straight from the real `servers` table (apiable hosts
 * only) and client-polls the existing dashboard feeds for live node
 * reachability + the console control plane. The `servers` table is core-owned
 * (excluded from the SQLite suite), so stub the minimum shape the egress query
 * selects. These tests pin the access gate, the real-data egress wiring, and
 * the live-feed bootstrap.
 */
beforeEach(function (): void {
    CoreSchema::create('servers');

    DB::table('servers')->insert([
        ['hostname' => 'athena', 'ip_address' => '37.27.243.164', 'is_apiable' => true, 'type' => 'ingestion'],
        ['hostname' => 'eos', 'ip_address' => '204.168.137.153', 'is_apiable' => true, 'type' => 'worker'],
        ['hostname' => 'pheme', 'ip_address' => '62.238.38.113', 'is_apiable' => false, 'type' => 'web'],
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('servers');
});

it('redirects guests on the infra console page to login', function (): void {
    $this->get('https://admin.kraite.test/system/infra')
        ->assertRedirect();
});

it('forbids non-admin users from the infra console page', function (): void {
    $user = User::factory()->create(['is_admin' => false]);

    $this->actingAs($user)
        ->get('https://admin.kraite.test/system/infra')
        ->assertForbidden();
});

it('renders the infra workspace for admins with the live feeds wired', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/infra');

    $response->assertSuccessful();
    $response->assertSee('Infrastructure', false);
    $response->assertSee('infraPage(', false);
    // Both live endpoints the page polls are bootstrapped in (@js escapes the
    // URL slashes, so the rendered path reads `dashboard\/data`).
    $response->assertSee('infra\/data', false);
    $response->assertSee('dashboard\/health', false);
});

it('renders each fleet service issue below its server with unclipped tooltips', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/infra')
        ->assertSuccessful();

    $response->assertSee('serverIssues(node)', false);
    $response->assertSee('unitList(node.units)', false);
    $response->assertSee('card card--flat !overflow-visible relative z-20', false);
    $response->assertSee('z-50 hidden group-hover:block', false);
});

it('serves the control-plane health feed with sections degrading independently', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    // SQLite has neither the dispatcher tables nor slow_queries, and can't
    // parse the MySQL date functions — every DB-backed section must fall
    // back to its honest default instead of 500-ing the whole payload.
    $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/dashboard/health')
        ->assertSuccessful()
        ->assertJsonPath('step_dispatcher.state', 'unavailable')
        ->assertJsonPath('step_dispatcher.running', false)
        ->assertJsonPath('step_dispatcher.last_tick_age_seconds', null)
        ->assertJsonPath('slow_queries.last_hour_count', null)
        ->assertJsonStructure(['server' => ['hostname', 'cpu_percent', 'ram_used_mb', 'ram_total_mb', 'hdd_used_gb', 'hdd_total_gb']]);
});

it('server-renders only the real apiable-host egress IPs from the fleet roster', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/infra');

    $response->assertSuccessful();
    $response->assertViewHas('egressIps', [
        ['id' => 'athena', 'ip' => '37.27.243.164', 'type' => 'ingestion'],
        ['id' => 'eos', 'ip' => '204.168.137.153', 'type' => 'worker'],
    ]);
});

/** @param array<string, int|null> $ticks seconds since the last completed tick, per table */
function seedDispatchers(array $ticks): void
{
    foreach ($ticks as $table => $secondsAgo) {
        CoreSchema::create($table);
        DB::table($table)->insert([
            'last_tick_completed' => $secondsAgo === null ? null : gmdate('Y-m-d H:i:s', time() - $secondsAgo),
        ]);
    }
}

function dispatcherHealth($test): array
{
    return $test->actingAs(User::factory()->create(['is_admin' => true]))
        ->getJson('https://admin.kraite.test/system/dashboard/health')
        ->assertOk()
        ->json('step_dispatcher');
}

it('reports the oldest tick when every fleet is running', function (): void {
    seedDispatchers(['steps_dispatcher' => 3, 'trading_steps_dispatcher' => 60]);

    $health = dispatcherHealth($this);

    expect($health['state'])->toBe('running')
        ->and($health['running'])->toBeTrue()
        ->and($health['last_tick_age_seconds'])->toBeGreaterThanOrEqual(60)->toBeLessThan(90);
});

it('reports the stalled fleet age, never the healthy one', function (): void {
    seedDispatchers(['steps_dispatcher' => 1, 'trading_steps_dispatcher' => 14400]);

    $health = dispatcherHealth($this);

    expect($health['state'])->toBe('stalled')
        ->and($health['running'])->toBeFalse()
        ->and($health['last_tick_age_seconds'])->toBeGreaterThanOrEqual(14400);
});

it('has no tick age when the stalled fleet never ticked', function (): void {
    seedDispatchers(['steps_dispatcher' => 1, 'trading_steps_dispatcher' => null]);

    $health = dispatcherHealth($this);

    expect($health['state'])->toBe('stalled')
        ->and($health['last_tick_age_seconds'])->toBeNull();
});

it('reads a deliberate pause as paused, but a real stall elsewhere still wins', function (): void {
    seedDispatchers(['steps_dispatcher' => 3, 'trading_steps_dispatcher' => 600]);
    MaintenanceMode::pauseStepsDispatch('test pause', 60, 'trading');

    expect(dispatcherHealth($this)['state'])->toBe('paused');

    DB::table('steps_dispatcher')->update(['last_tick_completed' => gmdate('Y-m-d H:i:s', time() - 600)]);

    expect(dispatcherHealth($this)['state'])->toBe('stalled');
});

afterEach(function (): void {
    Schema::dropIfExists('steps_dispatcher');
    Schema::dropIfExists('trading_steps_dispatcher');
    MaintenanceMode::resumeAllStepsDispatch();
});
