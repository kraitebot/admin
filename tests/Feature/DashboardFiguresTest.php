<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-08-02 12:00:00'));

    CoreSchema::create('api_systems', 'accounts', 'symbols', 'exchange_symbols', 'exchange_symbol_prices', 'candles', 'positions', 'orders', 'account_balance_history', 'market_regime_snapshots');

    $this->trader = User::factory()->create();
    $apiSystemId = DB::table('api_systems')->insertGetId(['name' => 'Binance', 'canonical' => 'binance']);
    $this->accountId = DB::table('accounts')->insertGetId([
        'user_id' => $this->trader->id,
        'api_system_id' => $apiSystemId,
        'name' => 'Main account',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $symbolId = DB::table('symbols')->insertGetId(['token' => 'TRX', 'name' => 'TRON']);
    $this->exchangeSymbolId = DB::table('exchange_symbols')->insertGetId([
        'symbol_id' => $symbolId,
        'api_system_id' => $apiSystemId,
        'token' => 'TRX',
        'quote' => 'USDT',
        'price_precision' => 4,
        'tick_size' => '1',
    ]);
    DB::table('kraite')->where('id', 1)->update(['timeframes' => json_encode(['1h', '1d'])]);
});

afterEach(function (): void {
    foreach ([
        'market_regime_snapshots', 'account_balance_history', 'orders', 'positions', 'candles',
        'exchange_symbol_prices', 'exchange_symbols', 'symbols', 'accounts', 'api_systems',
    ] as $table) {
        Schema::dropIfExists($table);
    }
});

/** @return array<string, mixed> */
function dashboardData(): array
{
    return test()->actingAs(test()->trader)
        ->getJson(route('dashboard.data', ['account_id' => test()->accountId]))
        ->assertOk()
        ->json();
}

function dashboardPosition(array $attributes = []): int
{
    return DB::table('positions')->insertGetId([
        'account_id' => test()->accountId,
        'exchange_symbol_id' => test()->exchangeSymbolId,
        'parsed_trading_pair' => 'TRXUSDT',
        'status' => 'active',
        'direction' => 'LONG',
        'leverage' => 1,
        'total_limit_orders' => 2,
        'quantity' => '30',
        'opening_price' => '100',
        'opened_at' => now()->subHour(),
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

function dashboardOrder(int $positionId, array $attributes): void
{
    DB::table('orders')->insert([
        'position_id' => $positionId,
        'type' => 'LIMIT',
        'status' => 'FILLED',
        'exchange_order_id' => (string) random_int(1, 999999999),
        'quantity' => '1',
        'price' => '1',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

function dashboardMark(string $price): void
{
    DB::table('exchange_symbol_prices')->insert([
        'exchange_symbol_id' => test()->exchangeSymbolId,
        'mark_price' => $price,
        'mark_price_synced_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function dashboardEvent(array $data, string $kind): array
{
    return collect($data['activity'])->firstWhere('kind', $kind);
}

it('keeps the zeros of whole sizes and prices in the activity feed', function (string $value): void {
    dashboardPosition(['quantity' => $value, 'opening_price' => $value]);

    $open = dashboardEvent(dashboardData(), 'OPEN');

    expect($open['quantity'])->toBe($value)->and($open['price'])->toBe($value);
})->with(['0', '100', '1310', '0.3604']);

it('uses the averaged entry for an averaged close that has no exchange result yet', function (
    string $direction, string $rungPrice, string $close, string $expected,
): void {
    $positionId = dashboardPosition([
        'status' => 'closed',
        'direction' => $direction,
        'quantity' => '30',
        'closing_price' => $close,
        'was_waped' => true,
        'closed_at' => now()->subMinute(),
    ]);
    // 10 at 100 plus 20 more at the rung: the entry is not the first fill.
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '10', 'price' => '100', 'filled_at' => now()->subHour()]);
    dashboardOrder($positionId, ['quantity' => '20', 'price' => $rungPrice, 'filled_at' => now()->subMinutes(30)]);

    expect(dashboardEvent(dashboardData(), 'CLOSE')['pnl'])->toBe($expected);
})->with([
    'winning long' => ['LONG', '85', '92', '60.00'],
    'losing long' => ['LONG', '85', '88', '-60.00'],
    'winning short' => ['SHORT', '115', '108', '60.00'],
    'losing short' => ['SHORT', '115', '112', '-60.00'],
]);

it('shows no result for an averaged close whose ladder fills are unknown', function (): void {
    $positionId = dashboardPosition([
        'status' => 'closed', 'closing_price' => '92', 'was_waped' => true, 'closed_at' => now(),
    ]);
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '10', 'price' => '100']);

    expect(dashboardEvent(dashboardData(), 'CLOSE')['pnl'])->toBeNull();
});

it('keeps the plain price result for a close that never averaged', function (): void {
    dashboardPosition(['status' => 'closed', 'closing_price' => '92', 'closed_at' => now()]);

    expect(dashboardEvent(dashboardData(), 'CLOSE')['pnl'])->toBe('-240.00');
});

it('counts the executed part of a part-filled rung in the average entry, both directions', function (string $direction, string $rungPrice, string $mark, string $wap, string $pnl): void {
    $positionId = dashboardPosition(['direction' => $direction, 'quantity' => '20', 'was_waped' => true]);
    dashboardMark($mark);
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '10', 'price' => '100']);
    dashboardOrder($positionId, ['status' => 'PARTIALLY_FILLED', 'quantity' => '40', 'filled_quantity' => '10', 'price' => $rungPrice]);
    // A row without a usable price must not drag the average down.
    dashboardOrder($positionId, ['quantity' => '50', 'price' => '0']);

    $position = dashboardData()['positions'][0];

    expect($position['wap_price'])->toBe($wap)->and($position['pnl'])->toBe($pnl);
})->with([
    'long' => ['LONG', '80', '95', '90', '100.00'],
    'short' => ['SHORT', '120', '105', '110', '100.00'],
]);

it('keeps cents in the money figures whatever the token tick size is', function (): void {
    $positionId = dashboardPosition(['quantity' => '1', 'max_pain' => '151.79540000']);
    dashboardMark('99.01');
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '1', 'price' => '100']);

    $position = dashboardData()['positions'][0];

    expect($position['pnl'])->toBe('-0.99')->and($position['max_pain_formatted'])->toBe('151.80');
});

it('computes the live result from the last candle when there is no mark price', function (): void {
    $positionId = dashboardPosition(['quantity' => '2']);
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '2', 'price' => '100']);
    DB::table('candles')->insert([
        'exchange_symbol_id' => $this->exchangeSymbolId, 'timeframe' => '1h', 'open' => '101', 'close' => '103', 'timestamp' => now()->timestamp,
    ]);

    expect(dashboardData()['positions'][0]['pnl'])->toBe('6.00');
});

it('reports an unknown live result instead of zero when there is no price at all', function (): void {
    $positionId = dashboardPosition(['quantity' => '2']);
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '2', 'price' => '100']);

    $data = dashboardData();

    expect($data['positions'][0]['pnl'])->toBeNull()->and($data['kpis']['open_positions_pnl'])->toBeNull();
});

it('takes the freshest candle from the shortest timeframe when two share a start', function (): void {
    dashboardPosition();
    foreach (['1d' => '90', '1h' => '95'] as $timeframe => $close) {
        DB::table('candles')->insert([
            'exchange_symbol_id' => $this->exchangeSymbolId, 'timeframe' => $timeframe, 'open' => $close, 'close' => $close, 'timestamp' => now()->timestamp,
        ]);
    }

    expect(dashboardData()['positions'][0]['current_price'])->toBe('95');
});

it('skips rejected and never-placed rungs when naming the next limit', function (): void {
    $positionId = dashboardPosition();
    dashboardOrder($positionId, ['status' => 'REJECTED', 'quantity' => '1', 'price' => '99']);
    dashboardOrder($positionId, ['status' => 'NEW', 'quantity' => '2', 'price' => '98', 'exchange_order_id' => null]);
    dashboardOrder($positionId, ['status' => 'NEW', 'quantity' => '3', 'price' => '97']);

    expect(dashboardData()['positions'][0]['next_limit_price'])->toBe('97');
});

it('reads the newest recorded wallet and ignores snapshots without one', function (): void {
    foreach ([
        ['2026-08-02 11:00:00', '2000'],
        ['2026-08-01 10:00:00', '1000'],
        ['2026-08-02 11:30:00', null],
    ] as [$at, $wallet]) {
        DB::table('account_balance_history')->insert([
            'account_id' => $this->accountId, 'total_wallet_balance' => $wallet, 'total_margin_balance' => $wallet, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    $data = dashboardData();

    expect($data['kpis']['balance'])->toBe('2000.00')
        ->and($data['kpis']['balance_spark'])->toEqual([1000, 2000])
        ->and($data['metrics']['balance'])->toBe('2000.00');
});

it('measures drawdown only as a fall after a peak', function (array $balances, string $expected): void {
    foreach ($balances as $index => $balance) {
        $at = now()->subDays(10 - $index);
        DB::table('account_balance_history')->insert([
            'account_id' => $this->accountId, 'total_wallet_balance' => $balance, 'total_margin_balance' => $balance, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    expect(dashboardData()['metrics']['drawdown_pct'])->toBe($expected);
})->with([
    'steady growth' => [['1000', '2000', '4000'], '0.00'],
    'fall then recovery' => [['1000', '800', '4000'], '20.00'],
    'fall from a later peak' => [['1000', '2000', '1500', '1900'], '25.00'],
]);

it('names the stored source of an active market cooldown', function (?string $source, int $score, string $expected): void {
    DB::table('kraite')->where('id', 1)->update([
        'allow_opening_positions' => true,
        'bscs_score' => $score,
        'bscs_synced_at' => now(),
        'bscs_block_threshold' => 80,
        'bscs_cooldown_until' => now()->addHours(10),
        'bscs_cooldown_source' => $source,
    ]);

    expect(dashboardData()['bscs']['pause_reason'])->toBe($expected);
})->with([
    'regime hold after the score dropped' => ['bscs', 60, 'regime'],
    'shock hold while the score is high' => ['market_shock', 90, 'shock'],
    'unknown source, high score' => [null, 90, 'regime'],
    'unknown source, low score' => [null, 60, 'shock'],
]);

it('runs the same number of queries however many positions are open', function (bool $withMark): void {
    $count = function (): int {
        cache()->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        dashboardData();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // An account holds one open position per token and side, so each gets its own.
    $open = function () use ($withMark): void {
        static $opened = 0;
        $opened++;
        $symbol = (array) DB::table('exchange_symbols')->find(test()->exchangeSymbolId);
        unset($symbol['id']);
        $symbol['token'] = 'T'.$opened;
        $symbolId = DB::table('exchange_symbols')->insertGetId($symbol);
        if ($withMark) {
            DB::table('exchange_symbol_prices')->insert([
                'exchange_symbol_id' => $symbolId, 'mark_price' => '100', 'mark_price_synced_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $id = dashboardPosition(['exchange_symbol_id' => $symbolId]);
        dashboardOrder($id, ['type' => 'MARKET', 'price' => '100']);
    };

    $open();
    // The first request of a process also fills framework-level caches.
    $count();
    $one = $count();
    foreach (range(1, 9) as $ignored) {
        $open();
    }

    expect($count())->toBe($one);
})->with(['with a mark price' => [true], 'valued from candles' => [false]]);

it('states only the free trial the trader really has when welcoming them', function (int $days): void {
    if (! Schema::hasColumn('users', 'trial_days_override')) {
    }
    DB::table('users')->where('id', $this->trader->id)->update(['trial_days_override' => $days]);

    $page = $this->actingAs($this->trader)
        ->withSession(['registration_welcome' => true])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('engine picks you up on its next trading cycle', false)
        ->assertDontSee('7-day')
        ->assertDontSee('error-storm monitor tripped')
        ->assertDontSee('Runtime Settings');

    $days > 0
        ? $page->assertSee('Your 14-day free trial is running', false)
        : $page->assertDontSee('free trial is running');
})->with([14, 0]);

it('computes a result on a very low priced token from the whole average entry, not a cut one', function (string $status): void {
    $positionId = dashboardPosition([
        'status' => $status,
        'quantity' => '3000000',
        'opening_price' => '0.0001',
        'closing_price' => $status === 'closed' ? '0.00012' : null,
        'was_waped' => true,
        'closed_at' => $status === 'closed' ? now()->subMinute() : null,
    ]);
    dashboardOrder($positionId, ['type' => 'MARKET', 'quantity' => '1000000', 'price' => '0.0001']);
    dashboardOrder($positionId, ['quantity' => '2000000', 'price' => '0.00011']);
    dashboardMark('0.00012');

    $data = dashboardData();
    $pnl = $status === 'closed' ? dashboardEvent($data, 'CLOSE')['pnl'] : $data['positions'][0]['pnl'];

    // 3m bought for 320, worth 360 at 0.00012.
    expect((float) $pnl)->toBe(40.0);
})->with(['closed', 'active']);
