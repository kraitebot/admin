<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Route;

it('no longer serves the removed commands, lifecycle and steps pages', function (string $method, string $uri): void {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->json($method, 'https://admin.kraite.test'.$uri)
        ->assertNotFound();
})->with([
    ['GET', '/system/commands'],
    ['GET', '/system/commands/details'],
    ['POST', '/system/commands/execute'],
    ['GET', '/system/lifecycle'],
    ['GET', '/system/lifecycle/create'],
    ['POST', '/system/lifecycle'],
    ['GET', '/system/lifecycle/1'],
    ['GET', '/system/lifecycle/1/data'],
    ['DELETE', '/system/lifecycle/1'],
    ['GET', '/system/steps/cooling-down'],
    ['POST', '/system/steps/trading/toggle-cooling-down'],
    ['GET', '/system/steps/default'],
    ['GET', '/system/steps/default/blocks'],
    ['GET', '/system/steps/default/block-steps'],
]);

it('keeps the step data feed the engine page reads', function (): void {
    expect(Route::has('system.steps.data'))->toBeTrue()
        ->and(route('system.steps.data', 'trading'))->toEndWith('/system/steps/trading/data');
});
