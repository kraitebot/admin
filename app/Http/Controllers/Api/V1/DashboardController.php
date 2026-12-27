<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DashboardRequest;
use App\Models\User;
use App\Services\Dashboard\DashboardPayload;
use App\Services\MobileAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Kraite\Core\Models\Account;

final class DashboardController extends Controller
{
    public function __invoke(DashboardRequest $request, DashboardPayload $dashboard, MobileAccounts $mobileAccounts): JsonResponse
    {
        $validated = $request->validated();

        $accounts = $mobileAccounts->ownedBy($request->user()->id);
        $selected = $mobileAccounts->selected($accounts, $validated['account_id'] ?? null);

        return response()->json([
            'data' => [
                'accounts' => $mobileAccounts->payload($accounts),
                'selected_account_id' => $selected?->id,
                'dashboard' => $selected
                    ? $this->dashboardPayload($dashboard, $selected, $request->user())
                    : null,
            ],
        ]);
    }

    /**
     * The market and position figures are cached for a few seconds. The
     * country offer is not: it belongs to this request and disappears the
     * moment the trader answers it. The key follows the trader's day basis and
     * the account's own settings, so a change to either shows at once.
     *
     * @return array<string, mixed>
     */
    private function dashboardPayload(DashboardPayload $dashboard, Account $account, User $user): array
    {
        $key = implode(':', [
            'mobile-dashboard:account', $account->id, (int) $user->utc_offset_minutes,
            $account->updated_at?->getTimestamp(), $account->total_positions_long, $account->total_positions_short,
        ]);

        return [
            ...Cache::remember($key, 5, fn (): array => $dashboard->mobile($account)),
            'day_basis_hint' => $dashboard->dayBasisHint(),
        ];
    }
}
