<?php

declare(strict_types=1);

use App\Support\SurfaceDomains;

it('stops a production web request when a surface host is missing', function (array $domains, string $setting): void {
    expect(fn () => SurfaceDomains::ensureConfigured($domains, production: true, console: false))
        ->toThrow(RuntimeException::class, $setting);
})->with([
    'admin host' => [['admin' => null, 'api' => 'api.example.test'], 'ADMIN_DOMAIN'],
    'api host' => [['admin' => 'admin.example.test', 'api' => ''], 'API_DOMAIN'],
]);

it('lets local work, console commands and a configured production start', function (bool $production, bool $console, ?string $admin): void {
    SurfaceDomains::ensureConfigured(['admin' => $admin, 'api' => 'api.example.test'], $production, $console);

    expect(true)->toBeTrue();
})->with([
    'local without a host' => [false, false, null],
    'production console without a host' => [true, true, null],
    'production with both hosts' => [true, false, 'admin.example.test'],
]);

it('defaults to local hosts outside production and to none in production', function (): void {
    $source = (string) file_get_contents(config_path('domains.php'));

    expect($source)->toContain("'admin.kraite.test'")->toContain("'api.kraite.test'")->not->toContain('kraite.com\')');
});

it('names in the example file every setting a fresh setup has to decide', function (): void {
    $example = (string) file_get_contents(base_path('.env.example'));

    foreach (['ADMIN_DOMAIN', 'API_DOMAIN', 'STEP_TRIAGE_MODEL', 'NOWPAYMENTS_API_KEY', 'NOWPAYMENTS_IPN_SECRET', 'RESEND_API_KEY', 'KRAITE_WEBSITE_URL', 'HORIZON_ENV'] as $setting) {
        expect($example)->toMatch('/^(# )?'.$setting.'=/m');
    }

    expect($example)->toContain('APP_URL=https://admin.kraite.test')
        ->not->toContain('PRISM_REQUEST_TIMEOUT');
});
