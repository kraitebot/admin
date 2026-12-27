<?php

use App\Http\Controllers\Accounts\AccountController;
use App\Http\Controllers\Accounts\PositionsController;
use App\Http\Controllers\Auth\RegistrationHandoffController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BscsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NowPaymentsWebhookController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectionsController;
use App\Http\Middleware\VerifyNowPaymentsSignature;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Shared routes (any host)
|--------------------------------------------------------------------------
| Root redirect, auth (required at the bottom), and the NOWPayments
| webhook stay host-agnostic: login must work on both surfaces, and the
| webhook URL must keep answering regardless of which host the provider
| was configured with.
*/

Route::get('/', function () {
    return redirect()->route('login');
});

// NOWPayments IPN webhook — public, signature-verified, CSRF-exempt.
Route::post('/webhooks/payments', [NowPaymentsWebhookController::class, 'handle'])
    ->middleware(VerifyNowPaymentsSignature::class)
    // A machine call: no session or cookies to create for it.
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('webhooks.payments');

/*
|--------------------------------------------------------------------------
| Trader surface — admin domain
|--------------------------------------------------------------------------
| The client product. Everything a trader can see lives here; the
| sysadmin surface is role-separated under /system (see
| routes/console-web.php). Sysadmins never enter this route group.
*/

Route::domain(config('domains.admin'))->group(function () {

    // One-time auto-login handoff from the kraite.com registration wizard.
    Route::get('/register-handoff/{token}', RegistrationHandoffController::class)
        ->middleware('throttle:10,1')
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('register.handoff');

    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'trader', 'verified'])->name('dashboard');

    Route::middleware(['auth', 'trader'])->group(function () {
        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
        // Answer to the "you appear to be in <country>" offer. Both answers
        // are recorded, so a declined suggestion stays declined.
        Route::post('/profile/day-basis-hint', [ProfileController::class, 'resolveDayBasisHint'])
            ->name('profile.day-basis-hint');
        Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

        // Dashboard data feed
        Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');

        // Server-connectivity check for the dashboard card — starts the
        // engine's per-server workflow on one of the caller's own accounts.
        // Status polling reuses accounts.connectivity.status.
        Route::post('/dashboard/connectivity/test', [DashboardController::class, 'startConnectivity'])
            ->middleware('throttle:6,1,dashboard-connectivity-test')
            ->name('dashboard.connectivity.test');

        // Projections
        Route::get('/projections', [ProjectionsController::class, 'index'])->name('projections');
        Route::get('/projections/data', [ProjectionsController::class, 'data'])->name('projections.data');
        Route::get('/projections/yearly', [ProjectionsController::class, 'yearly'])->name('projections.yearly');
        Route::get('/projections/yearly/data', [ProjectionsController::class, 'yearlyData'])->name('projections.yearly.data');

        // BSCS — Black Swan Composite Score: regime detection feature page.
        // Read surface for signed-in traders (educational + status).
        Route::get('/bscs', [BscsController::class, 'index'])->name('bscs');
        Route::get('/bscs/data', [BscsController::class, 'data'])->name('bscs.data');

        // Accounts
        Route::get('/accounts/positions', [PositionsController::class, 'index'])->name('accounts.positions');
        Route::get('/accounts/positions/data', [PositionsController::class, 'data'])->name('accounts.positions.data');
        Route::get('/accounts/positions/history', [PositionsController::class, 'history'])->name('accounts.positions.history');

        Route::get('/accounts/edit', [AccountController::class, 'edit'])->name('accounts.edit');
        Route::get('/accounts/edit/quotes', [AccountController::class, 'quotes'])
            ->middleware('throttle:30,1,accounts-quotes')
            ->name('accounts.quotes');
        Route::patch('/accounts/edit', [AccountController::class, 'update'])->name('accounts.update');
        Route::patch('/accounts/trading/disable', [AccountController::class, 'disableTrading'])->name('accounts.trading.disable');
        Route::patch('/accounts/connectivity/credentials', [AccountController::class, 'saveCredentials'])->name('accounts.connectivity.credentials');
        Route::post('/accounts/connectivity/test', [AccountController::class, 'testConnectivity'])->middleware('throttle:10,1,accounts-connectivity-test')->name('accounts.connectivity.test');
        Route::get('/accounts/connectivity/{blockUuid}', [AccountController::class, 'connectivityStatus'])
            ->middleware('throttle:60,1,accounts-connectivity')
            ->whereUuid('blockUuid')
            ->name('accounts.connectivity.status');

        // User-facing billing area — own balance, plan switcher, top-up,
        // wallet history, and start-trading trigger.
        Route::get('/billing', [BillingController::class, 'index'])->name('billing');
        Route::post('/billing/start-trading', [BillingController::class, 'startTrading'])->name('billing.start-trading');
        Route::post('/billing/subscription', [BillingController::class, 'changeSubscription'])->name('billing.subscription');
        Route::post('/billing/topup', [BillingController::class, 'topUp'])->middleware('throttle:10,1,billing-topup')->name('billing.topup');
        Route::get('/billing/min-amount', [BillingController::class, 'minAmount'])->middleware('throttle:30,1,billing-min-amount')->name('billing.min-amount');
        Route::get('/billing/wallet-status', [BillingController::class, 'walletStatus'])->middleware('throttle:60,1,billing-wallet-status')->name('billing.wallet-status');
    });

    // Signed shortcut from email — pre-fills amount + coin from the last
    // payment so the user doesn't retype anything. Bypasses the auth gate
    // because the signed URL itself is the authentication.
    Route::get('/billing/quick-topup', [BillingController::class, 'quickTopUp'])
        ->middleware(['signed', 'throttle:10,1,quick-topup-open'])
        ->name('billing.quick-topup');
    Route::post('/billing/quick-topup', [BillingController::class, 'createQuickTopUp'])
        ->middleware(['signed', 'throttle:5,1,quick-topup-create'])
        ->name('billing.quick-topup.create');
});

require __DIR__.'/console-web.php';
require __DIR__.'/auth.php';
