<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Consumes the one-time login token minted by the kraite.com
 * registration wizard on completion, logging the freshly-created
 * trader straight into their dashboard with a welcome popup.
 * The token is single-use: cleared on consumption.
 */
final class RegistrationHandoffController extends Controller
{
    public function __invoke(Request $request, string $token): RedirectResponse
    {
        if ($request->user()?->is_admin) {
            return redirect()->route('system.dashboard');
        }

        $tokenHash = hash('sha256', $token);
        $user = User::query()
            ->where('remember_token', $tokenHash)
            ->where('status', 'active')
            ->where('is_admin', false)
            ->first();

        if ($user === null) {
            return redirect()->route('login');
        }

        // Claimed in one conditional write: a second request for the same
        // link (a double click, a link scanner) finds nothing left to claim.
        $claimed = User::query()
            ->whereKey($user->getKey())
            ->where('remember_token', $tokenHash)
            ->update(['remember_token' => null]);

        if ($claimed !== 1) {
            return redirect()->route('login');
        }

        // Nothing of an earlier visitor's session (confirmed password,
        // intended page, "remember me") carries over to the new trader.
        if ($request->user() !== null) {
            Auth::logoutCurrentDevice();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $user->setRememberToken(null);

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->flash('registration_welcome', true);

        return redirect()->route('dashboard');
    }
}
