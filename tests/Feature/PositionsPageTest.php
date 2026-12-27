<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Models\Account;
use Tests\Support\CoreSchema;

/**
 * The signed-in trader's Positions page and its reconcile request, rendered
 * end to end on the test database. Exchange state comes from saved snapshots.
 */
beforeEach(function (): void {
    CoreSchema::create('api_systems', 'accounts', 'symbols', 'exchange_symbols', 'exchange_symbol_prices', 'positions', 'orders', 'api_snapshots');

    // MySQL hands a decimal back as exact text, SQLite as a float that turns a
    // very small quantity into "1.0E-8", so these are stored as text here.
    foreach (['positions' => ['quantity'], 'orders' => ['quantity', 'reference_quantity']] as $table => $columns) {
        Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable()->change();
            }
        });
    }
});

afterEach(function (): void {
    foreach (['api_snapshots', 'orders', 'positions', 'exchange_symbol_prices', 'exchange_symbols', 'symbols', 'accounts', 'api_systems'] as $table) {
        Schema::dropIfExists($table);
    }
});

/** @return array{0: User, 1: int} */
function posPageAccount(string $canonical = 'binance'): array
{
    $owner = User::factory()->create();
    $system = DB::table('api_systems')->insertGetId(['name' => ucfirst($canonical), 'canonical' => $canonical]);
    $account = DB::table('accounts')->insertGetId([
        'user_id' => $owner->id, 'api_system_id' => $system,
        'name' => 'Main', 'margin_mode' => 'CROSSED', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$owner, $account];
}

function posPageSymbol(string $token, ?string $mark): int
{
    $symbol = DB::table('symbols')->insertGetId(['token' => $token, 'name' => $token.' coin']);

    return DB::table('exchange_symbols')->insertGetId([
        'symbol_id' => $symbol,
        'api_system_id' => DB::table('api_systems')->value('id'),
        'token' => $token,
        'quote' => 'USDT',
        'mark_price' => $mark,
    ]);
}

/** @param array<string, mixed> $overrides */
function posPagePosition(int $account, array $overrides = []): int
{
    return DB::table('positions')->insertGetId($overrides + [
        'account_id' => $account, 'parsed_trading_pair' => 'HYPEUSDT', 'direction' => 'LONG',
        'status' => 'active', 'quantity' => '2', 'opening_price' => 100, 'leverage' => 10, 'margin' => 20,
        'opened_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now(),
    ]);
}

/** @param array<string, mixed> $overrides */
function posPageOrder(int $position, array $overrides = []): int
{
    return DB::table('orders')->insertGetId($overrides + [
        'position_id' => $position, 'type' => 'LIMIT', 'status' => 'NEW', 'side' => 'BUY',
        'quantity' => '1', 'price' => '90', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
}

function posPageSnapshot(int $account, string $canonical, array $payload, int $minutesAgo = 1): void
{
    DB::table('api_snapshots')->insert([
        'responsable_type' => Account::class, 'responsable_id' => $account, 'canonical' => $canonical,
        'api_response' => json_encode($payload),
        'created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo),
    ]);
}

function posPageHtml(mixed $test, User $owner): string
{
    return $test->actingAs($owner)->get('https://admin.kraite.test/accounts/positions')->assertOk()->getContent();
}

/** @return array<string, mixed> */
function posPageCompare(mixed $test, User $owner, int $account): array
{
    return $test->actingAs($owner)
        ->getJson("https://admin.kraite.test/accounts/positions/data?account_id={$account}")
        ->assertOk()
        ->json();
}

/** The table row of one position, from its opening tag to the end of its block. */
function posPageBlock(string $html, int $position): string
{
    $start = strpos($html, 'data-pid="'.$position.'"');
    expect($start)->not->toBeFalse();

    return substr($html, $start, strpos($html, '</tbody>\n                    ', $start + 1) ?: null);
}

it('renders open and closed positions on the test database', function (): void {
    [$owner, $account] = posPageAccount();
    $open = posPagePosition($account);
    $closed = posPagePosition($account, [
        'parsed_trading_pair' => 'SOLUSDT', 'status' => 'closed', 'closing_price' => 110, 'pnl' => 20,
        'closed_at' => now()->subHour(),
    ]);

    $html = posPageHtml($this, $owner);

    expect($html)->toContain('data-pid="'.$open.'"')->toContain('data-pid="'.$closed.'"')->toContain('closed 1h ago');
});

it('lists only the closes of the last 48 hours', function (): void {
    [$owner, $account] = posPageAccount();
    $ids = [];
    foreach ([1, 47, 49] as $hours) {
        $ids[$hours] = posPagePosition($account, [
            'status' => 'closed', 'closing_price' => 110, 'pnl' => 20,
            'opened_at' => now()->subHours($hours + 1), 'closed_at' => now()->subHours($hours),
        ]);
    }

    $html = posPageHtml($this, $owner);

    expect($html)->toContain('data-pid="'.$ids[1].'"')
        ->toContain('data-pid="'.$ids[47].'"')
        ->not->toContain('data-pid="'.$ids[49].'"')
        ->toContain('2 CLOSED · 48H WINDOW');
});

it('opens rows by position, so two rows of one token stay independent', function (): void {
    [$owner, $account] = posPageAccount();
    $symbol = posPageSymbol('HYPE', '101');
    $long = posPagePosition($account, ['exchange_symbol_id' => $symbol]);
    $short = posPagePosition($account, ['exchange_symbol_id' => $symbol, 'direction' => 'SHORT']);
    $closed = posPagePosition($account, [
        'exchange_symbol_id' => $symbol, 'status' => 'closed', 'closing_price' => 110, 'pnl' => 20,
        'closed_at' => now()->subHour(),
    ]);

    $html = posPageHtml($this, $owner);

    expect($html)->toContain("toggle({$long})")->toContain("toggle({$short})")->toContain("toggle({$closed})")
        ->toContain("open === {$long}")
        ->not->toContain("toggle('HYPE')")
        ->not->toContain("open === 'HYPE'");
});

it('shows an unknown result as a dash and leaves it out of no total', function (): void {
    [$owner, $account] = posPageAccount();
    // No mark price: the open result cannot be known.
    $open = posPagePosition($account, ['exchange_symbol_id' => posPageSymbol('HYPE', null)]);

    $html = posPageHtml($this, $owner);

    expect(posPageBlock($html, $open))->toContain('data-s-pnl=""')->toContain('data-s-roe=""')
        ->not->toContain('+$0.00')->not->toContain('+0.00%');
    expect($html)->not->toContain('+$0.00');
});

it('keeps a true zero result as zero', function (): void {
    [$owner, $account] = posPageAccount();
    $open = posPagePosition($account, ['exchange_symbol_id' => posPageSymbol('HYPE', '100')]);

    expect(posPageBlock(posPageHtml($this, $owner), $open))->toContain('data-s-pnl="0"')->toContain('+$0.00');
});

it('shows the profit target with three decimals', function (): void {
    [$owner, $account] = posPageAccount();
    posPagePosition($account, ['profit_percentage' => '0.360', 'stop_market_percentage' => '2.50']);

    expect(posPageHtml($this, $owner))->toContain('+0.360%')->not->toContain('+0.4%');
});

it('names each lifecycle status in the detail panel', function (string $status, string $label): void {
    [$owner, $account] = posPageAccount();
    posPagePosition($account, ['status' => $status]);

    expect(posPageHtml($this, $owner))->toContain('data-position-status>'.$label.'<')
        ->toContain('Unrealized P&amp;L')->not->toContain('Net P&amp;L');
})->with([['active', 'ACTIVE'], ['opening', 'OPENING'], ['closing', 'CLOSING'], ['cancelling', 'CANCELLING'], ['waping', 'WAPING']]);

it('colors the order types the engine stores', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account);
    posPageOrder($position, ['type' => 'PROFIT-LIMIT']);
    posPageOrder($position, ['type' => 'STOP-MARKET']);
    posPageOrder($position, ['type' => 'MARKET-CANCEL']);

    $html = posPageHtml($this, $owner);

    expect($html)->toMatch('/text-pnlup bg-pnlup-bg">\s*PROFIT-LIMIT</')
        ->toMatch('/text-pnldown bg-pnldown-bg">\s*STOP-MARKET</')
        ->toMatch('/text-pnldown bg-pnldown-bg">\s*MARKET-CANCEL</');
});

it('serves a position that has no stored pair name, using the exchange symbol pair', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account, [
        'parsed_trading_pair' => null, 'exchange_symbol_id' => posPageSymbol('HYPE', '101'),
    ]);

    expect(posPageBlock(posPageHtml($this, $owner), $position))->toContain('>HYPEUSDT<');
    expect(posPageCompare($this, $owner, $account)['pairs'][0]['symbol'])->toBe('HYPEUSDT');
    $this->actingAs($owner)
        ->getJson("https://admin.kraite.test/accounts/positions/history?account_id={$account}")
        ->assertOk()
        ->assertJsonPath('positions.0.symbol', 'HYPEUSDT');
});

it('leaves rejected orders out of the pnl projections', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account);
    posPageOrder($position, ['status' => 'FILLED', 'quantity' => '1', 'price' => '90']);
    posPageOrder($position, ['status' => 'REJECTED', 'quantity' => '5', 'price' => '80']);
    posPageOrder($position, ['status' => 'NEW', 'quantity' => '2', 'price' => '70']);

    $rows = $this->actingAs($owner)
        ->getJson("https://admin.kraite.test/accounts/positions/history?account_id={$account}")
        ->assertOk()
        ->json('positions.0.pnl_projections');

    expect(array_column($rows, 'size'))->toBe(['1', '3']);
});

it('reads a one-way exchange position by its real direction', function (string $side, string $amount, string $direction): void {
    [$owner, $account] = posPageAccount('bitget');
    posPagePosition($account, ['direction' => $direction]);
    posPageSnapshot($account, 'account-positions', [
        'HYPEUSDT:BOTH' => [
            'symbol' => 'HYPEUSDT', 'positionSide' => 'BOTH', 'side' => $side, 'positionAmt' => $amount,
            'openPriceAvg' => '100', 'leverage' => '10',
        ],
    ]);

    $pairs = posPageCompare($this, $owner, $account)['pairs'];

    expect($pairs)->toHaveCount(1)->and($pairs[0]['status'])->toBe('synced');
})->with([['long', '2', 'LONG'], ['short', '-2', 'SHORT'], ['Buy', '2', 'LONG'], ['Sell', '2', 'SHORT']]);

it('compares very small quantities exactly', function (mixed $amount): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account, ['quantity' => '0.00005000']);
    posPageOrder($position, ['quantity' => '0.00005000', 'price' => '90', 'client_order_id' => 'small']);
    posPageSnapshot($account, 'account-positions', [
        ['symbol' => 'HYPEUSDT', 'positionSide' => 'LONG', 'positionAmt' => $amount, 'entryPrice' => '100'],
    ]);
    posPageSnapshot($account, 'account-open-orders', [
        ['symbol' => 'HYPEUSDT', 'clientOrderId' => 'small', 'status' => 'NEW', 'side' => 'BUY', 'type' => 'LIMIT', 'price' => '90', 'origQty' => is_float($amount) ? abs($amount) : $amount],
    ]);

    $pair = posPageCompare($this, $owner, $account)['pairs'][0];

    expect($pair['status'])->toBe('synced')->and($pair['exchange']['quantity'])->toBe('0.00005');
})->with(['text' => ['0.00005'], 'number' => [0.00005], 'negative number' => [-0.00005]]);

it('does not call a freshly placed order a mismatch before the next snapshot', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account);
    $old = posPageOrder($position, ['client_order_id' => 'old', 'price' => '80']);
    $fresh = posPageOrder($position, ['client_order_id' => 'new', 'price' => '70', 'created_at' => now(), 'updated_at' => now()]);
    posPageSnapshot($account, 'account-positions', [
        ['symbol' => 'HYPEUSDT', 'positionSide' => 'LONG', 'positionAmt' => '2', 'entryPrice' => '100'],
    ], 30);
    posPageSnapshot($account, 'account-open-orders', [], 30);

    $pair = posPageCompare($this, $owner, $account)['pairs'][0];
    $statuses = collect($pair['orders'])->mapWithKeys(fn (array $order): array => [$order['db']['id'] => $order['status']]);

    expect($statuses[$old])->toBe('db_only')
        ->and($statuses[$fresh])->toBe('unverified')
        ->and($pair['status'])->toBe('drift');
});

it('keeps asking on an account with no positions yet', function (): void {
    [$owner] = posPageAccount();

    expect(posPageHtml($this, $owner))->toContain('No positions yet')->toContain('data-positions-page');
});

it('counts capacity from the slots of the trader accounts and claims no engine state', function (): void {
    [$owner, $account] = posPageAccount();
    DB::table('accounts')->where('id', $account)->update(['total_positions_long' => 4, 'total_positions_short' => 3]);
    DB::table('accounts')->insert([
        'user_id' => $owner->id, 'api_system_id' => DB::table('api_systems')->value('id'),
        'name' => 'Second', 'total_positions_long' => 10, 'total_positions_short' => 8,
    ]);

    $empty = posPageHtml($this, $owner);
    expect($empty)->not->toContain('Engine running');

    posPagePosition($account, ['exchange_symbol_id' => posPageSymbol('HYPE', '101')]);
    $html = posPageHtml($this, $owner);

    expect($html)->toContain('1 / 25')
        ->toContain('14 LONG · 11 SHORT')
        ->not->toContain('MAX 6')
        ->not->toContain('/ 12');
});

it('keeps the colour of an order status while it marks a mismatch', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account, ['exchange_symbol_id' => posPageSymbol('HYPE', '101')]);
    $order = posPageOrder($position, ['status' => 'FILLED']);

    expect(posPageHtml($this, $owner))->toContain(':style="`color: var(--pnl-up-fg); ${dbMark('.$order.", 'status')}`\"");
});

it('counts what a cancelled rung had already bought when it compares the entry price', function (): void {
    [$owner, $account] = posPageAccount();
    $position = posPagePosition($account, ['quantity' => '15']);
    posPageOrder($position, ['type' => 'MARKET', 'status' => 'FILLED', 'quantity' => '10', 'price' => '100']);
    posPageOrder($position, ['status' => 'CANCELLED', 'quantity' => '20', 'filled_quantity' => '5', 'price' => '70']);
    posPageSnapshot($account, 'account-positions', [
        ['symbol' => 'HYPEUSDT', 'positionSide' => 'LONG', 'positionAmt' => '15', 'entryPrice' => '90'],
    ]);
    posPageSnapshot($account, 'account-open-orders', []);

    $pair = posPageCompare($this, $owner, $account)['pairs'][0];

    expect($pair['db']['entry_price'])->toBe('90')
        ->and($pair['position_drift_fields'])->not->toContain('entry_price')
        // The cancelled order itself is still not something to compare.
        ->and($pair['orders'])->toHaveCount(1);
});

it('gives an abandoned connection test neither a tab nor position slots', function (): void {
    [$owner, $account] = posPageAccount();
    DB::table('accounts')->where('id', $account)->update(['total_positions_long' => 4, 'total_positions_short' => 3]);
    DB::table('accounts')->insert([
        'user_id' => $owner->id, 'api_system_id' => DB::table('api_systems')->value('id'),
        'name' => 'Connection test for account 99', 'total_positions_long' => 10, 'total_positions_short' => 8,
    ]);
    posPagePosition($account, ['exchange_symbol_id' => posPageSymbol('HYPE', '101')]);

    expect(posPageHtml($this, $owner))->toContain('4 LONG · 3 SHORT')
        ->not->toContain('Connection test for account');
});
