<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ExchangeCredentials;
use App\Support\SurfaceDomains;
use Illuminate\Support\ServiceProvider;
use Kraite\Core\Models\ModelLog;
use Laravel\Passkeys\Passkeys;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passkeys::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        SurfaceDomains::ensureConfigured((array) config('domains'), $this->app->isProduction(), $this->app->runningInConsole());

        ModelLog::creating(ExchangeCredentials::redact(...));
    }
}
