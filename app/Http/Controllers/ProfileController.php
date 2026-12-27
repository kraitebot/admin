<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\OpenPositionsRemain;
use App\Http\Requests\DayBasisHintRequest;
use App\Http\Requests\DeleteProfileRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Services\AccountDeletion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Kraite\Core\Support\Financial\ReportingDay;
use Throwable;

final class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
            'dayBasisOptions' => ReportingDay::selectableOffsets(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Answer the "you appear to be in <country>" offer.
     *
     * Accepting moves the trading day basis to the country's offset; declining
     * changes nothing. Either way the country is recorded as answered, so the
     * suggestion does not follow the trader around the app.
     */
    public function resolveDayBasisHint(DayBasisHintRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = $request->user();

        if ($validated['accept']) {
            $user->utc_offset_minutes = (int) $validated['utc_offset_minutes'];
        }

        $user->basis_hint_country = strtoupper($validated['country_code']);
        $user->save();

        return response()->json([
            'utc_offset_minutes' => (int) $user->utc_offset_minutes,
            'day_basis_label' => ReportingDay::forUser($user)->label(),
        ]);
    }

    /**
     * Delete the user's account.
     */
    public function destroy(DeleteProfileRequest $request, AccountDeletion $deletion): RedirectResponse
    {
        try {
            $deletion->delete($request->user());
        } catch (OpenPositionsRemain $refusal) {
            return back()->withErrors(['password' => $refusal->getMessage()], 'userDeletion');
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'password' => 'Your account could not be deleted and nothing was changed. Please try again or contact support.',
            ], 'userDeletion');
        }

        // Signed out only now that the removal is done. Not logout(): that
        // saves the user again to renew its "remember me" token.
        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
