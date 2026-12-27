<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Laravel keys `throttle:N,1` by the signed-in user alone, so every limit
 * without its own name shares one counter. Each action keeps its own.
 */
it('gives every signed-in limit its own counter', function (): void {
    $names = [];

    foreach (Route::getRoutes() as $route) {
        // The engine package declares its own routes.
        if (str_starts_with((string) $route->getActionName(), 'Kraite\\Core\\')) {
            continue;
        }

        $middleware = $route->gatherMiddleware();
        if (! collect($middleware)->contains(fn ($entry): bool => is_string($entry) && preg_match('/^(auth|verified|admin|trader)/', $entry) === 1)) {
            continue;
        }

        foreach ($middleware as $entry) {
            if (! is_string($entry) || ! str_starts_with($entry, 'throttle:')) {
                continue;
            }

            $prefix = explode(',', $entry)[2] ?? '';
            // Sign-in routes belong to the auth screens and stay as they were.
            if ($prefix === '' && str_starts_with((string) $route->getActionName(), 'App\\Http\\Controllers\\Auth\\')) {
                continue;
            }

            expect($prefix)->not->toBe('', $route->uri());
            $names[] = $prefix;
        }
    }

    expect($names)->not->toBeEmpty()->toBe(array_values(array_unique($names)));
});

it('does not let status polling use up the connectivity test allowance', function (): void {
    $trader = User::factory()->create(['is_admin' => false]);

    foreach (range(1, 20) as $ignored) {
        $this->actingAs($trader)->getJson(route('accounts.connectivity.status', (string) str()->uuid()));
    }

    expect($this->actingAs($trader)->postJson(route('accounts.connectivity.test'))->getStatusCode())->not->toBe(429)
        ->and($this->actingAs($trader)->postJson(route('dashboard.connectivity.test'))->getStatusCode())->not->toBe(429)
        ->and($this->actingAs($trader)->postJson(route('billing.topup'))->getStatusCode())->not->toBe(429);
});
