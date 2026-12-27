<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Whether a request reached one of this app's mobile API routes. Those answer
 * in JSON whatever the caller's Accept header says.
 */
final class MobileApiRequest
{
    public static function matches(Request $request): bool
    {
        return in_array('api', (array) $request->route()?->middleware(), true);
    }
}
