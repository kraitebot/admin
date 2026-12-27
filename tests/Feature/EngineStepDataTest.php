<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

/**
 * The Engine page's fleet tabs read only the class rows and the state totals.
 * The health query uses MySQL's TIMESTAMPDIFF(SECOND, ...), so SQLite gets a
 * stand-in column and functions.
 */
beforeEach(function (): void {
    foreach (['steps', 'trading_steps'] as $table) {
        CoreSchema::create($table);
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('SECOND')->nullable());
    }

    DB::connection()->getPdo()->sqliteCreateFunction('NOW', fn (): string => '2026-01-01 00:00:00');
    DB::connection()->getPdo()->sqliteCreateFunction('TIMESTAMPDIFF', fn (): int => 0);
});

afterEach(function (): void {
    Schema::dropIfExists('steps');
    Schema::dropIfExists('trading_steps');
});

it('returns the class rows and state totals of the asked fleet and nothing else', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);

    DB::table('steps')->insert([
        ['class' => 'App\\Jobs\\Alpha', 'state' => 'StepDispatcher\\States\\Pending', 'is_throttled' => false, 'retries' => 1, 'child_block_uuid' => null],
        ['class' => 'App\\Jobs\\Alpha', 'state' => 'StepDispatcher\\States\\Pending', 'is_throttled' => true, 'retries' => 4, 'child_block_uuid' => null],
        ['class' => 'App\\Jobs\\Beta', 'state' => 'StepDispatcher\\States\\Completed', 'is_throttled' => false, 'retries' => 0, 'child_block_uuid' => 'block-1'],
    ]);
    DB::table('trading_steps')->insert(['class' => 'App\\Jobs\\Gamma', 'state' => 'StepDispatcher\\States\\Failed']);

    $response = $this->actingAs($admin)
        ->getJson('https://admin.kraite.test/system/steps/default/data')
        ->assertSuccessful();

    expect(array_keys($response->json()))->toBe(['rows', 'totals'])
        ->and($response->json('totals'))->toEqualCanonicalizing(['Pending' => 1, 'Throttled' => 1, 'Completed' => 1])
        ->and($response->json('rows.*.short_name'))->toBe(['Alpha', 'Beta'])
        ->and($response->json('rows.0.states'))->toEqual(['Pending' => 1, 'Throttled' => 1])
        ->and($response->json('rows.0.max_retries'))->toBe(4)
        ->and($response->json('rows.0.is_parent'))->toBeFalse()
        ->and($response->json('rows.1.is_parent'))->toBeTrue();
});

it('serves the same rows again from the short cache', function (): void {
    $admin = User::factory()->create(['is_admin' => true]);
    DB::table('trading_steps')->insert(['class' => 'App\\Jobs\\Gamma', 'state' => 'StepDispatcher\\States\\Failed', 'retries' => 2]);

    $first = $this->actingAs($admin)->getJson('https://admin.kraite.test/system/steps/trading/data')->assertSuccessful()->json();
    DB::table('trading_steps')->delete();
    $second = $this->actingAs($admin)->getJson('https://admin.kraite.test/system/steps/trading/data')->assertSuccessful()->json();

    expect($second)->toBe($first)
        ->and($second['totals'])->toBe(['Failed' => 1]);
});
