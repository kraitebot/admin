<?php

declare(strict_types=1);

use App\Services\Dashboard\DashboardPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Models\Account;
use Tests\Support\CoreSchema;

/**
 * The trader dashboard's "Open positions" heading states how many positions are
 * active and how long ago the account last closed one. The timestamp comes from
 * the shared payload, so both the browser dashboard and the mobile app read the
 * same value.
 */
beforeEach(function (): void {
    CoreSchema::create('positions');
});

afterEach(function (): void {
    Schema::dropIfExists('positions');
});

function lastClosedFor(int $accountId): ?string
{
    $account = new Account;
    $account->id = $accountId;

    return app(DashboardPayload::class)->lastPositionClosedAt($account);
}

it('reports the most recent close on the account', function (): void {
    DB::table('positions')->insert([
        ['id' => 1, 'account_id' => 7, 'status' => 'closed', 'closed_at' => '2026-07-25 09:00:00'],
        ['id' => 2, 'account_id' => 7, 'status' => 'closed', 'closed_at' => '2026-07-25 14:30:00'],
        ['id' => 3, 'account_id' => 7, 'status' => 'active', 'closed_at' => null],
        ['id' => 4, 'account_id' => 9, 'status' => 'closed', 'closed_at' => '2026-07-25 23:00:00'],
    ]);

    expect(lastClosedFor(7))->toStartWith('2026-07-25T14:30:00');
});

it('reports nothing when the account has never closed a position', function (): void {
    DB::table('positions')->insert([
        ['id' => 1, 'account_id' => 7, 'status' => 'active', 'closed_at' => null],
    ]);

    expect(lastClosedFor(7))->toBeNull();
});

it('ignores a closed position that never recorded when it closed', function (): void {
    DB::table('positions')->insert([
        ['id' => 1, 'account_id' => 7, 'status' => 'closed', 'closed_at' => null],
    ]);

    expect(lastClosedFor(7))->toBeNull();
});
