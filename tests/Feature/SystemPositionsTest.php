<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

/*
|--------------------------------------------------------------------------
| Fleet positions — per-account collapsible overview
|--------------------------------------------------------------------------
|
| Core owns the trading tables (excluded from the SQLite suite), so the
| minimal shapes are stubbed. Every query on this page is portable SQL,
| which lets the tests pin the real math: margin ratio, alpha-path bands,
| roll-up, worst-first ordering, and the longs/shorts split.
|
*/

function stubPositionTables(): void
{
    CoreSchema::create('api_systems', 'accounts', 'exchange_symbols', 'positions', 'orders');
    // ExchangeSymbol auto-eager-loads its price history relation.
    CoreSchema::create('exchange_symbol_prices', 'account_balance_history');
}

afterEach(function (): void {
    foreach (['api_systems', 'accounts', 'exchange_symbols', 'exchange_symbol_prices', 'positions', 'orders', 'account_balance_history'] as $table) {
        Schema::dropIfExists($table);
    }
});

/**
 * One account with one open LONG walked 90% down its corridor (red),
 * plus supporting fixtures. Returns [accountId, positionId].
 */
function seedRedAccount(int $userId): array
{
    $ex = DB::table('api_systems')->insertGetId(['name' => 'Binance']);
    $accountId = DB::table('accounts')->insertGetId(['user_id' => $userId, 'api_system_id' => $ex]);
    // Corridor: TP at 100, deepest rung at 80, mark at 82 → (100-82)/(100-80) = 90%.
    $symbol = DB::table('exchange_symbols')->insertGetId(['token' => 'SOL', 'mark_price' => 82, 'price_precision' => 2]);
    $positionId = DB::table('positions')->insertGetId([
        'account_id' => $accountId, 'exchange_symbol_id' => $symbol,
        'parsed_trading_pair' => 'SOLUSDT', 'direction' => 'LONG', 'status' => 'active',
        'first_profit_price' => 100, 'opening_price' => 95, 'quantity' => 2,
        'total_limit_orders' => 4, 'created_at' => now(),
    ]);
    // Deepest rung = largest quantity live LIMIT (price 80); 2 of 4 rungs filled.
    DB::table('orders')->insert([
        ['position_id' => $positionId, 'type' => 'LIMIT', 'status' => 'FILLED', 'exchange_order_id' => 'x1', 'quantity' => 2, 'price' => 92],
        ['position_id' => $positionId, 'type' => 'LIMIT', 'status' => 'FILLED', 'exchange_order_id' => 'x2', 'quantity' => 4, 'price' => 88],
        ['position_id' => $positionId, 'type' => 'LIMIT', 'status' => 'NEW', 'exchange_order_id' => 'x3', 'quantity' => 8, 'price' => 84],
        ['position_id' => $positionId, 'type' => 'LIMIT', 'status' => 'NEW', 'exchange_order_id' => 'x4', 'quantity' => 16, 'price' => 80],
        // TP orders (never rungs): the ORIGINAL one cancelled by the WAP
        // recalculation, the live one moved deeper (100 -> 96). Ladder must
        // pick the live one and place it at 20% of the corridor.
        ['position_id' => $positionId, 'type' => 'PROFIT-LIMIT', 'status' => 'CANCELLED', 'exchange_order_id' => 'x5', 'quantity' => 2, 'price' => 100],
        ['position_id' => $positionId, 'type' => 'PROFIT-LIMIT', 'status' => 'NEW', 'exchange_order_id' => 'x6', 'quantity' => 6, 'price' => 96],
        ['position_id' => $positionId, 'type' => 'LIMIT', 'status' => 'NEW', 'exchange_order_id' => null, 'quantity' => 32, 'price' => 60],
    ]);
    // Margin ratio 5%: maintenance 50 over balance 1000; PnL −26.
    DB::table('account_balance_history')->insert([
        'account_id' => $accountId, 'total_maintenance_margin' => 50,
        'total_margin_balance' => 1000, 'total_unrealized_profit' => -26, 'created_at' => now(),
    ]);

    return [$accountId, $positionId];
}

it('gates the positions surfaces to sysadmins', function (): void {
    $this->get('https://admin.kraite.test/system/positions')->assertRedirect();

    $trader = User::factory()->create(['is_admin' => false]);
    $this->actingAs($trader)->get('https://admin.kraite.test/system/positions')->assertForbidden();
    $this->actingAs($trader)->get('https://admin.kraite.test/system/positions/data')->assertForbidden();
});

it('lists only accounts holding open positions, with exact margin ratio, pnl and red roll-up', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true, 'email' => 'pos-admin@kraite.test']);
    $owner = User::factory()->create(['name' => 'Sample Trader', 'email' => 'pos-owner@kraite.test']);
    [$accountId] = seedRedAccount($owner->id);

    // Idle account (no open positions) must NOT appear.
    $idle = DB::table('accounts')->insertGetId(['user_id' => $owner->id, 'api_system_id' => DB::table('api_systems')->insertGetId(['name' => 'Bybit'])]);
    DB::table('positions')->insert(['account_id' => $idle, 'direction' => 'LONG', 'status' => 'closed', 'created_at' => now()]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/positions/data')
        ->assertSuccessful();

    $response->assertJsonCount(1, 'accounts')
        ->assertJsonPath('accounts.0.id', $accountId)
        ->assertJsonPath('accounts.0.owner', 'Sample Trader')
        ->assertJsonPath('accounts.0.exchange', 'Binance')
        ->assertJsonPath('accounts.0.positions', 1)
        ->assertJsonPath('accounts.0.margin_ratio', 5)
        ->assertJsonPath('accounts.0.pnl', -26)
        // Corridor math: TP 100 → deepest 80, mark 82 = 90% walked → red.
        ->assertJsonPath('accounts.0.worst_alpha_pct', 90)
        ->assertJsonPath('accounts.0.band', 'red');
});

it('estimates margin ratio from leverage brackets when the snapshot has no maintenance margin', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true, 'email' => 'pos-mm@kraite.test']);
    $owner = User::factory()->create(['email' => 'pos-mm-owner@kraite.test']);
    seedRedAccount($owner->id);

    // Binance-style snapshot: maintenance margin absent (stored as 0).
    DB::table('account_balance_history')->update(['total_maintenance_margin' => 0]);
    // Bracket table on the symbol: notional 2 × 82 = 164 lands in bracket 1
    // → 164 × 0.004 − 0 = 0.656 maintenance over 1000 balance = 0.07%.
    DB::table('exchange_symbols')->update(['leverage_brackets' => json_encode([
        ['bracket' => 1, 'notionalFloor' => 0, 'notionalCap' => 300000, 'maintMarginRatio' => 0.004, 'cum' => 0],
        ['bracket' => 2, 'notionalFloor' => 300000, 'notionalCap' => 800000, 'maintMarginRatio' => 0.005, 'cum' => 300],
    ])]);

    $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/positions/data')
        ->assertSuccessful()
        ->assertJsonPath('accounts.0.margin_ratio', 0.07);
});

it('splits an expanded account into longs and shorts with exact rung and alpha figures', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true, 'email' => 'pos-exp@kraite.test']);
    $owner = User::factory()->create(['email' => 'pos-exp-owner@kraite.test']);
    [$accountId, $positionId] = seedRedAccount($owner->id);

    // A healthy SHORT on the same account: TP 50, deepest rung 70, mark 54
    // → (50-54)/(50-70) = 20% → green. One of three rungs filled.
    $symbol = DB::table('exchange_symbols')->insertGetId(['token' => 'ETH', 'mark_price' => 54, 'price_precision' => 2]);
    $shortId = DB::table('positions')->insertGetId([
        'account_id' => $accountId, 'exchange_symbol_id' => $symbol,
        'parsed_trading_pair' => 'ETHUSDT', 'direction' => 'SHORT', 'status' => 'active',
        'first_profit_price' => 50, 'opening_price' => 55, 'quantity' => 1,
        'total_limit_orders' => 3, 'created_at' => now(),
    ]);
    DB::table('orders')->insert([
        ['position_id' => $shortId, 'type' => 'LIMIT', 'status' => 'FILLED', 'exchange_order_id' => 's1', 'quantity' => 1, 'price' => 58],
        ['position_id' => $shortId, 'type' => 'LIMIT', 'status' => 'NEW', 'exchange_order_id' => 's2', 'quantity' => 4, 'price' => 70],
    ]);
    // Foreign position on ANOTHER account must never leak in.
    $foreign = DB::table('accounts')->insertGetId(['user_id' => $owner->id, 'api_system_id' => 1]);
    DB::table('positions')->insert(['account_id' => $foreign, 'direction' => 'SHORT', 'status' => 'active', 'created_at' => now()]);

    $response = $this->actingAs($admin)
        ->get("https://admin.kraite.test/system/positions/{$accountId}/positions")
        ->assertSuccessful();

    $response->assertJsonCount(1, 'longs')->assertJsonCount(1, 'shorts')
        ->assertJsonPath('longs.0.id', $positionId)
        ->assertJsonPath('longs.0.symbol', 'SOLUSDT')
        ->assertJsonPath('longs.0.rungs_filled', 2)
        ->assertJsonPath('longs.0.rungs_total', 4)
        ->assertJsonPath('longs.0.alpha_pct', 90)
        ->assertJsonPath('longs.0.band', 'red')
        // Engine PnL: weighted entry (92×2 + 88×4)/6 = 89.3333; LONG
        // qty 2 × (mark 82 − 89.3333) = −14.666…, TRUNCATED (not rounded)
        // to the symbol's 2-dp precision by the engine's price formatter.
        ->assertJsonPath('longs.0.pnl', -14.66)
        // LONG next pending rung (qty-asc) sits at 84, ABOVE mark 82 —
        // already reached, so distance clamps to 0.
        ->assertJsonPath('longs.0.alpha_limit_pct', 0)
        ->assertJsonPath('shorts.0.symbol', 'ETHUSDT')
        ->assertJsonPath('shorts.0.rungs_filled', 1)
        ->assertJsonPath('shorts.0.rungs_total', 3)
        ->assertJsonPath('shorts.0.alpha_pct', 20)
        ->assertJsonPath('shorts.0.band', 'green')
        // Engine PnL: weighted entry 58 (single fill); SHORT qty 1 ×
        // (58 − mark 54) = +4.
        ->assertJsonPath('shorts.0.pnl', 4)
        // SHORT next pending rung 70 vs mark 54: (70−54)/54 = 29.6%.
        ->assertJsonPath('shorts.0.alpha_limit_pct', 29.6)
        // Ladder drawing geometry (LONG corridor 100 → 80): rungs at
        // 92/88/84/80 map to 40/60/80/100% of the corridor; the unplaced
        // rung (no exchange id) never draws; fills flag the first two.
        ->assertJsonPath('longs.0.ladder.tp_price', 100)
        ->assertJsonPath('longs.0.ladder.deepest_price', 80)
        ->assertJsonPath('longs.0.ladder.price_pct', 90)
        ->assertJsonPath('longs.0.ladder.live_tp_price', 96)
        ->assertJsonPath('longs.0.ladder.live_tp_pct', 20)
        ->assertJsonCount(4, 'longs.0.ladder.rungs')
        ->assertJsonPath('longs.0.ladder.rungs.0.pct', 40)
        ->assertJsonPath('longs.0.ladder.rungs.0.filled', true)
        ->assertJsonPath('longs.0.ladder.rungs.1.pct', 60)
        ->assertJsonPath('longs.0.ladder.rungs.1.filled', true)
        ->assertJsonPath('longs.0.ladder.rungs.2.filled', false)
        ->assertJsonPath('longs.0.ladder.rungs.3.pct', 100);
});

it('orders accounts worst-first by roll-up depth', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true, 'email' => 'pos-sort@kraite.test']);
    $owner = User::factory()->create(['email' => 'pos-sort-owner@kraite.test']);
    [$redAccount] = seedRedAccount($owner->id);

    // A green account: LONG barely into its corridor (TP 200, deep 100, mark 190 → 10%).
    $ex = DB::table('api_systems')->insertGetId(['name' => 'KuCoin']);
    $greenAccount = DB::table('accounts')->insertGetId(['user_id' => $owner->id, 'api_system_id' => $ex]);
    $symbol = DB::table('exchange_symbols')->insertGetId(['token' => 'BTC', 'mark_price' => 190]);
    $pid = DB::table('positions')->insertGetId([
        'account_id' => $greenAccount, 'exchange_symbol_id' => $symbol,
        'direction' => 'LONG', 'status' => 'active', 'first_profit_price' => 200,
        'opening_price' => 195, 'quantity' => 1, 'total_limit_orders' => 2, 'created_at' => now(),
    ]);
    DB::table('orders')->insert(['position_id' => $pid, 'type' => 'LIMIT', 'status' => 'NEW', 'exchange_order_id' => 'g1', 'quantity' => 2, 'price' => 100]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/positions/data')
        ->assertSuccessful();

    $response->assertJsonCount(2, 'accounts')
        ->assertJsonPath('accounts.0.id', $redAccount)
        ->assertJsonPath('accounts.1.id', $greenAccount)
        ->assertJsonPath('accounts.1.band', 'green');
});

it('renders the positions page for admins with the live state seeded', function (): void {
    $admin = User::factory()->create(['is_admin' => true, 'email' => 'pos-page@kraite.test']);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/positions')
        ->assertSuccessful();

    $response->assertSee('Fleet positions', false);
    $response->assertSee('positionsPage(', false);
    $response->assertSee('Auto-sync', false);
});

it('drops a filled rung from the ladder and names the pending-rung distance alpha limit', function (): void {
    $view = (string) $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->get('https://admin.kraite.test/system/positions')
        ->assertSuccessful()
        ->getContent();

    expect($view)
        // A filled rung is no longer a target, so it leaves the corridor.
        ->toContain('x-for="rung in pos.ladder.rungs.filter(r => ! r.filled)"')
        ->not->toContain("rung.filled ? 'text-fg-1' : 'text-fg-3'")
        ->not->toContain("rung.filled ? 'background: var(--accent)'")
        // Bruno's vocabulary: alpha path and alpha limit, never "next rung".
        ->toContain('<span>Alpha limit <span class="text-fg-1 font-bold tabular-nums"')
        ->toContain('<span>Alpha path <span class="font-bold tabular-nums"')
        ->not->toContain('Next rung');
});

it('reports a failed read as an error instead of an empty book', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true]);
    [$accountId] = seedRedAccount(User::factory()->create()->id);
    Schema::drop('account_balance_history');

    $this->actingAs($admin)->getJson('https://admin.kraite.test/system/positions/data')->assertStatus(500);

    $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/positions')
        ->assertOk()
        ->assertViewHas('positions', ['accounts' => null])
        ->assertSee('Positions could not be loaded.');

    Schema::drop('orders');

    $this->actingAs($admin)
        ->getJson("https://admin.kraite.test/system/positions/{$accountId}/positions")
        ->assertStatus(500);
});

it('leaves out positions of deleted accounts and dates the profit figure', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true]);
    [$accountId] = seedRedAccount(User::factory()->create()->id);
    [$deletedId] = seedRedAccount(User::factory()->create()->id);
    DB::table('accounts')->where('id', $deletedId)->update(['deleted_at' => now()]);
    DB::table('account_balance_history')->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 3600)]);

    $response = $this->actingAs($admin)
        ->getJson('https://admin.kraite.test/system/positions/data')
        ->assertOk()
        ->assertJsonCount(1, 'accounts')
        ->assertJsonPath('accounts.0.id', $accountId);

    expect($response->json('accounts.0.pnl_age_seconds'))->toBeGreaterThanOrEqual(3600)->toBeLessThan(3660);
});

it('reads the mark prices of all open positions in one query', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true]);
    foreach (range(1, 3) as $ignored) {
        seedRedAccount(User::factory()->create()->id);
    }

    DB::enableQueryLog();
    $this->actingAs($admin)->getJson('https://admin.kraite.test/system/positions/data')->assertOk();
    $priceQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'exchange_symbol_prices'));

    expect($priceQueries)->toHaveCount(1);
});

it('shows the mark price of a position that has no ladder yet', function (): void {
    stubPositionTables();
    $admin = User::factory()->create(['is_admin' => true]);
    $exchange = DB::table('api_systems')->insertGetId(['name' => 'Binance']);
    $account = DB::table('accounts')->insertGetId(['user_id' => $admin->id, 'api_system_id' => $exchange]);
    $symbol = DB::table('exchange_symbols')->insertGetId(['token' => 'SOL', 'mark_price' => 82, 'price_precision' => 2]);
    DB::table('positions')->insert(['account_id' => $account, 'exchange_symbol_id' => $symbol, 'direction' => 'LONG', 'status' => 'active', 'created_at' => now()]);

    $response = $this->actingAs($admin)
        ->getJson("https://admin.kraite.test/system/positions/{$account}/positions")
        ->assertSuccessful()
        ->assertJsonPath('longs.0.ladder', null)
        ->assertJsonPath('longs.0.mark_price', 82);

    expect($response->json('longs'))->toHaveCount(1);
    $this->actingAs($admin)->get('https://admin.kraite.test/system/positions')->assertSee('fmtPrice(pos.mark_price)', false);
});

it('tells assistive technology which account and side are open', function (): void {
    stubPositionTables();

    $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->get('https://admin.kraite.test/system/positions')
        ->assertSee(':aria-expanded="!! expanded[acc.id]"', false)
        ->assertSee(':aria-pressed="expanded[acc.id]?.tab === t"', false);
});