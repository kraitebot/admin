<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/** Routes are bound to a host, so a missing one would answer every page with 404. */
final class SurfaceDomains
{
    /**
     * Console commands are let through: a deploy installs packages before the
     * settings are necessarily in place.
     *
     * @param  array<string, string|null>  $domains
     */
    public static function ensureConfigured(array $domains, bool $production, bool $console): void
    {
        if (! $production || $console) {
            return;
        }

        foreach (['admin' => 'ADMIN_DOMAIN', 'api' => 'API_DOMAIN'] as $surface => $setting) {
            if (blank($domains[$surface] ?? null)) {
                throw new RuntimeException("Set {$setting}: the {$surface} host is not configured.");
            }
        }
    }
}
