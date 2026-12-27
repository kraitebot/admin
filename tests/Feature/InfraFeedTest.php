<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Support\Fleet\FleetMetricsRepository;
use Tests\Support\CoreSchema;

/**
 * The Infra page needs only the fleet heartbeat and the health strip, so it
 * polls its own small feed and arrives already filled.
 */
beforeEach(function (): void {
    CoreSchema::create('servers');

    $this->admin = User::factory()->create(['is_admin' => true]);
});

afterEach(function (): void {
    Schema::dropIfExists('servers');
});

function fakeFleet(Closure $all): void
{
    // The repository is final, so a stand-in object takes its place.
    app()->instance(FleetMetricsRepository::class, new class($all)
    {
        public function __construct(private readonly Closure $rows) {}

        public function all(): array
        {
            return ($this->rows)();
        }
    });
}

it('serves only the fleet to the infra poll, without running the overview queries', function (): void {
    fakeFleet(fn (): array => [['hostname' => 'athena', 'status' => 'online']]);
    DB::enableQueryLog();

    $response = $this->actingAs($this->admin)
        ->getJson('https://admin.kraite.test/system/infra/data')
        ->assertSuccessful()
        ->assertJsonPath('fleet.0.hostname', 'athena');

    expect(array_keys($response->json()))->toBe(['fleet'])
        ->and(DB::getQueryLog())->toBe([]);
});

it('keeps the feed behind sysadmin access', function (): void {
    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->getJson('https://admin.kraite.test/system/infra/data')
        ->assertForbidden();
});

it('reports an unreadable fleet as unreadable, not as no servers', function (): void {
    fakeFleet(fn () => throw new RuntimeException('redis down'));

    $this->actingAs($this->admin)
        ->getJson('https://admin.kraite.test/system/infra/data')
        ->assertSuccessful()
        ->assertJsonPath('fleet', null);
});

it('seeds the page with the fleet and the health strip', function (): void {
    fakeFleet(fn (): array => [['hostname' => 'seeded-node', 'status' => 'online']]);

    $response = $this->actingAs($this->admin)
        ->get('https://admin.kraite.test/system/infra')
        ->assertSuccessful()
        ->assertViewHas('initial', fn (array $initial): bool => $initial['fleet'][0]['hostname'] === 'seeded-node'
            && array_key_exists('step_dispatcher', $initial['control']));

    $response->assertSee('seeded-node', false)->assertSee('infra\/data', false);
});
