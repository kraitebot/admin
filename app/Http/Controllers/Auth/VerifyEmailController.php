<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\RoleHome;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;

final class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): RedirectResponse
    {
        $isAdmin = (bool) $request->user()->is_admin;
        $target = RoleHome::path($isAdmin).($isAdmin ? '' : '?verified=1');

        if ($request->user()->hasVerifiedEmail()) {
            return RoleHome::redirectIntended($request, $isAdmin, $target);
        }

        if ($request->user()->markEmailAsVerified()) {
            event(new Verified($request->user()));
        }

        return RoleHome::redirectIntended($request, $isAdmin, $target);
    }
}
