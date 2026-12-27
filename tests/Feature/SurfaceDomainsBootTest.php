<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;

it('runs the surface host check while the application starts a web request', function (): void {
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $was = $console->getValue(app());

    try {
        $console->setValue(app(), false);
        app()['env'] = 'production';
        config()->set('domains.api', null);

        $provider = new AppServiceProvider(app());

        expect(function () use ($provider): void {
            $provider->register();
            $provider->boot();
        })->toThrow(RuntimeException::class, 'API_DOMAIN');
    } finally {
        $console->setValue(app(), $was);
        app()['env'] = 'testing';
    }
});
