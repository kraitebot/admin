<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Services\SignInRevoker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(UpdatePasswordRequest $request, SignInRevoker $signIns): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($request, $signIns, $validated): void {
            $request->user()->update([
                'password' => Hash::make($validated['password']),
            ]);

            $signIns->signOutPhones($request->user());
        });

        // This browser stays signed in, and its "remember me" cookie follows
        // the new password; every other one stops matching.
        Auth::logoutOtherDevices($validated['password']);

        return back()->with('status', 'password-updated');
    }
}
