<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * Where each role lands: sysadmins on the console, everyone else on the
 * trader dashboard. An intended page that belongs to the other role is
 * dropped, so nobody is bounced into a wall after signing in or confirming.
 */
final class RoleHome
{
    public static function path(bool $isAdmin): string
    {
        return route($isAdmin ? 'system.dashboard' : 'dashboard', absolute: false);
    }

    public static function redirectIntended(Request $request, bool $isAdmin, ?string $fallback = null): RedirectResponse
    {
        self::forgetForeignIntended($request, $isAdmin);

        return redirect()->intended($fallback ?? self::path($isAdmin));
    }

    public static function forgetForeignIntended(Request $request, bool $isAdmin): void
    {
        $intended = $request->session()->get('url.intended');

        if (is_string($intended) && $intended !== '' && self::belongsToOtherRole($intended, $isAdmin)) {
            $request->session()->forget('url.intended');
        }
    }

    /**
     * Resolved from route middleware so future role-specific routes are
     * covered without maintaining a path list.
     */
    private static function belongsToOtherRole(string $intended, bool $isAdmin): bool
    {
        // Matched without binding the route: this is a read-only question
        // asked mid-request, and binding would hand the shared route objects
        // the parameters of a fabricated request.
        $probe = Request::create(url($intended));
        $match = collect(Route::getRoutes())->first(fn (RoutingRoute $route): bool => $route->matches($probe));

        if ($match !== null) {
            return in_array($isAdmin ? 'trader' : 'admin', $match->gatherMiddleware(), true);
        }

        return ! $isAdmin && str_starts_with((string) parse_url($intended, PHP_URL_PATH), '/system');
    }
}
