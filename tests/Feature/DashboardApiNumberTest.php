<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Dashboard\ExecutedEntries;
use App\Services\Positions\PositionFigures;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CoreSchema;

it('writes every history figure as a plain decimal without losing digits', function (string $input, string $expected): void {
    CoreSchema::create('api_systems', 'accounts', 'positions', 'orders');
    $owner = User::factory()->create();
    $accountId = DB::table('accounts')->insertGetId([
        'user_id' => $owner->id,
        'api_system_id' => DB::table('api_systems')->insertGetId(['name' => 'Binance']),
        'name' => 'Journal',
    ]);
    DB::table('positions')->insert([
        'account_id' => $accountId, 'direction' => 'LONG', 'status' => 'closed', 'quantity' => $input,
        'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    Sanctum::actingAs($owner, ['dashboard:read']);

    $this->getJson('https://api.kraite.com/v1/positions?account_id='.$accountId)
        ->assertOk()
        ->assertJsonPath('data.history.positions.0.quantity', $expected);
})->with([
    'tiny float' => ['1.0E-10', '0.0000000001'],
    'tiny negative float' => ['-2.5E-7', '-0.00000025'],
    'whole number' => ['100', '100'],
    'trailing decimals' => ['12.50000000', '12.5'],
    'zero' => ['0.00000000', '0'],
]);

it('reads the same average entry on the positions page as on the dashboard', function (
    string $direction, string $side, string $positionQuantity, string $status,
): void {
    $order = fn (string $type, string $orderStatus, string $quantity, ?string $filled, string $price): object => (object) [
        'id' => random_int(1, 999999), 'type' => $type, 'status' => $orderStatus, 'side' => $side,
        'quantity' => $quantity, 'filled_quantity' => $filled, 'price' => $price,
    ];
    $orders = collect([
        $order('MARKET', 'FILLED', '10', null, '100'),
        $order('LIMIT', $status, '20', '5', '70'),
    ]);
    $position = (object) ['direction' => $direction, 'quantity' => $positionQuantity, 'opening_price' => '100', 'orders' => $orders];

    expect(app(PositionFigures::class)->entryPrice($position))->toBe('90')
        ->and(ExecutedEntries::averagePrice($orders))->toBe('90.00000000');
})->with([
    'long, size not yet updated' => ['LONG', 'BUY', '10', 'PARTIALLY_FILLED'],
    'short, size updated' => ['SHORT', 'SELL', '15', 'PARTIALLY_FILLED'],
    'long, rung cancelled after part fill' => ['LONG', 'BUY', '15', 'CANCELLED'],
]);
