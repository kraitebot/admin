<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\NewPasswordRequest;
use App\Models\User;
use App\Services\SignInRevoker;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class NewPasswordController extends Controller
{
    public function create(Request $request): View
    {
        return view('auth.reset-password', [
            'request' => $request,
            'requiresName' => NewPasswordRequest::userNeedsName($request->query('email'), $request->route('token')),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public function store(NewPasswordRequest $request): RedirectResponse
    {
        $needsName = $request->needsName();
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user) use ($request, $needsName): void {
                $this->resetPassword($user, $request, $needsName);
            },
        );

        return $this->redirectAfterReset($status, $request);
    }

    public function expired(): View
    {
        return view('auth.reset-password-invalid');
    }

    private function resetPassword(User $user, Request $request, bool $needsName): void
    {
        $attributes = [
            'password' => Hash::make($request->string('password')->toString()),
            'remember_token' => Str::random(60),
        ];

        if ($needsName) {
            $attributes['name'] = trim($request->string('name')->toString());
        }

        DB::transaction(function () use ($user, $attributes): void {
            $user->forceFill($attributes)->save();

            // A reset signs out everything: the new hash ends every browser
            // session, and the phone is signed out here.
            app(SignInRevoker::class)->signOutPhones($user);
        });

        event(new PasswordReset($user));
    }

    private function redirectAfterReset(string $status, Request $request): RedirectResponse
    {
        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with('status', 'Password updated. Please log in.');
        }

        if (in_array($status, [Password::INVALID_TOKEN, Password::INVALID_USER], true)) {
            return redirect()->route('password.expired');
        }

        return back()
            ->withInput($request->only('email', 'name'))
            ->withErrors(['email' => __($status)]);
    }
}
