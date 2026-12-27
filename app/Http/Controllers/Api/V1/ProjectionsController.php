<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProjectionsRequest;
use App\Services\MobileAccounts;
use App\Services\ProjectionsPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Kraite\Core\Support\Financial\ReportingDay;

final class ProjectionsController extends Controller
{
    public function __invoke(
        ProjectionsRequest $request,
        ProjectionsPresenter $presenter,
        MobileAccounts $mobileAccounts,
    ): JsonResponse {
        $validated = $request->validated();
        $now = CarbonImmutable::now();
        $accounts = $mobileAccounts->ownedBy($request->user()->id);
        $selected = $mobileAccounts->selected($accounts, $validated['account_id'] ?? null);

        // With no month asked for, open the one the trader is in.
        $dayBasis = ReportingDay::forUser($request->user());
        $today = $dayBasis->startOfLocalDay($now);
        $year = (int) ($validated['year'] ?? $today->year);
        $month = (int) ($validated['month'] ?? $today->month);

        return response()->json([
            'data' => [
                'accounts' => $mobileAccounts->payload($accounts),
                'selected_account_id' => $selected?->id,
                'calendar' => $selected
                    ? $presenter->calendar($selected, $year, $month, $now)
                    : null,
                'yearly' => $presenter->yearly($accounts, $dayBasis, $now, years: 7),
            ],
        ]);
    }
}
