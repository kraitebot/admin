<?php

use App\Http\Controllers\System\BacktrackingController;
use App\Http\Controllers\System\DashboardController as SystemDashboardController;
use App\Http\Controllers\System\EngineController;
use App\Http\Controllers\System\InfraController;
use App\Http\Controllers\System\PositionsController as SystemPositionsController;
use App\Http\Controllers\System\SettingsController;
use App\Http\Controllers\System\SqlQueryController;
use App\Http\Controllers\System\StepDispatcherController;
use App\Http\Controllers\System\UiComponentsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Console surface — sysadmin (role-gated, same host)
|--------------------------------------------------------------------------
| The sysadmin console lives on the SAME admin host as the trader product,
| under a `/system` URL prefix and behind `auth` + `admin` — so a non-admin
| can't reach any of it even by typing the URL. The surface a page belongs
| to is the route group, not the host: rail / top-bar / layout switch to
| staff-mode whenever the current route matches `system.*`. Route names keep
| the `system.` prefix (controllers, redirects, and the rail reference them).
*/

Route::domain(config('domains.admin'))->middleware(['auth', 'admin'])->prefix('system')->group(function () {

    Route::get('/dashboard', [SystemDashboardController::class, 'index'])->name('system.dashboard');
    Route::get('/dashboard/data', [SystemDashboardController::class, 'data'])->name('system.dashboard.data');
    Route::get('/dashboard/health', [SystemDashboardController::class, 'health'])->name('system.dashboard.health');

    // Sysadmin rail surfaces whose pages aren't built yet. Honest
    // placeholders keep the design's nav fully navigable; each gets its
    // real page in a later phase. (SQL → system.sql-query already has a
    // real page below.)
    // Positions — fleet-wide per-account position picture. Collapsed
    // account rows poll globally; each expanded account fetches its own
    // longs/shorts on demand (sync scoped to what's visible).
    Route::get('/positions', [SystemPositionsController::class, 'index'])->name('system.positions');
    Route::get('/positions/data', [SystemPositionsController::class, 'data'])->name('system.positions.data');
    Route::get('/positions/{account}/positions', [SystemPositionsController::class, 'positions'])->name('system.positions.account');

    // Engine — dispatcher performance: health gauges, per-fleet pivots
    // (reuses system.steps.{prefix}.data), failures triage with AI verdicts.
    Route::get('/engine', [EngineController::class, 'index'])->name('system.engine');
    Route::get('/engine/data', [EngineController::class, 'data'])->name('system.engine.data');
    Route::get('/engine/failures', [EngineController::class, 'failures'])->name('system.engine.failures');
    Route::post('/engine/failures/troubleshoot', [EngineController::class, 'troubleshoot'])
        ->middleware('throttle:10,1,engine-failures-troubleshoot')
        ->name('system.engine.troubleshoot');
    Route::post('/engine/failures/resolve', [EngineController::class, 'resolve'])->name('system.engine.resolve');
    Route::post('/engine/failures/resolve-all', [EngineController::class, 'resolveAll'])->name('system.engine.resolve-all');
    Route::get('/infra', [InfraController::class, 'index'])->name('system.infra');
    Route::get('/infra/data', [InfraController::class, 'data'])->name('system.infra.data');
    Route::get('/settings', [SettingsController::class, 'index'])->name('system.settings');
    Route::patch('/settings', [SettingsController::class, 'update'])->name('system.settings.update');

    Route::get('/sql-query', [SqlQueryController::class, 'index'])->name('system.sql-query');
    Route::post('/sql-query', [SqlQueryController::class, 'execute'])->name('system.sql-query.execute');

    // Per-fleet step pivots for the Engine page. `default` = `steps_*`
    // tables (calculation churn); `trading` = `trading_steps_*`
    // (trade-critical workflow).
    Route::get('/steps/{prefix}/data', [StepDispatcherController::class, 'data'])
        ->whereIn('prefix', ['default', 'trading'])
        ->name('system.steps.data');

    // Backtesting — historical-candle ladder backtester.
    Route::get('/backtesting', [BacktrackingController::class, 'index'])->name('system.backtesting');
    Route::post('/backtesting/fetch-candles', [BacktrackingController::class, 'fetchCandles'])->name('system.backtesting.fetch-candles');
    Route::post('/backtesting/verify-coverage', [BacktrackingController::class, 'verifyCoverage'])->name('system.backtesting.verify-coverage');
    Route::post('/backtesting/ensure-coverage', [BacktrackingController::class, 'ensureCoverage'])->name('system.backtesting.ensure-coverage');
    Route::get('/backtesting/coverage-status', [BacktrackingController::class, 'coverageStatus'])->name('system.backtesting.coverage-status');
    Route::post('/backtesting/run', [BacktrackingController::class, 'run'])->name('system.backtesting.run');
    Route::post('/backtesting/suggest-adjustment', [BacktrackingController::class, 'suggestAdjustment'])->name('system.backtesting.suggest-adjustment');
    Route::post('/backtesting/toggle-approval', [BacktrackingController::class, 'toggleApproval'])->name('system.backtesting.toggle-approval');
    Route::post('/backtesting/ai-insights', [BacktrackingController::class, 'aiInsights'])
        ->middleware('throttle:10,1,backtesting-ai-insights')
        ->name('system.backtesting.ai-insights');

    // UI Components showcase — dev-only surface, never reachable in prod.
    if (! app()->isProduction()) {
        Route::get('/ui-components', [UiComponentsController::class, 'index'])->name('system.ui-components');
    }
});
