<?php

declare(strict_types=1);

use App\Http\Controllers\Accounts\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PasskeyController;
use App\Http\Controllers\Api\V1\PositionsController;
use App\Http\Controllers\Api\V1\ProjectionsController;
use App\Http\Controllers\Api\V1\PushDeviceController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::domain(config('domains.api'))->group(function (): void {
    Route::get('/.well-known/apple-app-site-association', fn () => response()->json([
        'applinks' => (object) [],
        'webcredentials' => [
            'apps' => ['FWCW3LG29Y.com.kraite.app'],
        ],
        'appclips' => (object) [],
    ]));

    Route::prefix('v1')->group(function (): void {
        Route::post('/auth/token', [AuthController::class, 'store'])
            ->name('api.auth.token.store')
            ->middleware('throttle:10,1');
        Route::get('/auth/passkey/options', [PasskeyController::class, 'authenticationOptions'])
            ->name('api.auth.passkey.options')
            ->middleware('throttle:10,1');
        Route::post('/auth/passkey/token', [PasskeyController::class, 'authenticate'])
            ->name('api.auth.passkey.token')
            ->middleware('throttle:10,1');

        Route::middleware(['auth:sanctum', 'trader', 'ability:dashboard:read'])->group(function (): void {
            Route::delete('/auth/token', [AuthController::class, 'destroy'])
                ->name('api.auth.token.destroy')
                ->middleware('throttle:10,1,api-delete-auth-token');
            Route::get('/dashboard', DashboardController::class)
                ->name('api.dashboard')
                ->middleware('throttle:30,1,api-get-dashboard');
            Route::get('/positions', PositionsController::class)
                ->name('api.positions')
                ->middleware('throttle:30,1,api-get-positions');
            Route::get('/projections', ProjectionsController::class)
                ->name('api.projections')
                ->middleware('throttle:30,1,api-get-projections');
            Route::get('/notifications', NotificationController::class)
                ->name('api.notifications.index')
                ->middleware('throttle:30,1,api-get-notifications');
            Route::patch('/notifications/read', [NotificationController::class, 'markRead'])
                ->name('api.notifications.read')
                ->middleware('throttle:30,1,api-patch-notifications-read');
            Route::put('/push-devices/current', [PushDeviceController::class, 'store'])
                ->name('api.push-devices.current')
                ->middleware('throttle:10,1,api-put-push-devices-current');
            Route::get('/accounts', [AccountController::class, 'mobileData'])
                ->name('api.accounts.index')
                ->middleware('throttle:30,1,api-get-accounts');
            Route::get('/passkeys', [PasskeyController::class, 'index'])
                ->name('api.passkeys.index')
                ->middleware('throttle:30,1,api-get-passkeys');
            Route::get('/passkeys/register/options', [PasskeyController::class, 'registrationOptions'])
                ->name('api.passkeys.register.options')
                ->middleware('throttle:10,1,api-get-passkeys-register-options');
            // Answering the "you appear to be in <country>" offer. A read token
            // is enough: this only records a reporting preference, and refusing
            // it here would leave the phone unable to dismiss its own dialog.
            Route::post('/profile/day-basis-hint', [ProfileController::class, 'resolveDayBasisHint'])
                ->name('api.profile.day-basis-hint')
                ->middleware('throttle:10,1,api-post-profile-day-basis-hint');
            Route::post('/passkeys', [PasskeyController::class, 'store'])
                ->name('api.passkeys.store')
                ->middleware('throttle:10,1,api-post-passkeys');
            Route::delete('/passkeys/{passkey}', [PasskeyController::class, 'destroy'])
                ->name('api.passkeys.destroy')
                ->middleware('throttle:10,1,api-delete-passkeys');

            // Anything that can change live trading configuration sits
            // behind a second ability, so a read-only token issued before
            // the app gained account editing can never mutate an account.
            Route::middleware('ability:accounts:write')->group(function (): void {
                Route::get('/accounts/quotes', [AccountController::class, 'quotes'])
                    ->name('api.accounts.quotes')
                    ->middleware('throttle:10,1,api-get-accounts-quotes');
                Route::patch('/accounts', [AccountController::class, 'update'])
                    ->name('api.accounts.update')
                    ->middleware('throttle:10,1,api-patch-accounts');
                Route::patch('/accounts/trading/disable', [AccountController::class, 'disableTrading'])
                    ->name('api.accounts.trading.disable')
                    ->middleware('throttle:10,1,api-patch-accounts-trading-disable');
            });
        });
    });
});
