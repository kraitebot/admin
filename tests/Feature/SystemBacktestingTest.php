<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Models\ExchangeSymbol;
use Tests\Support\CoreSchema;

/**
 * The console backtesting index reads three kraitebot/core-owned tables
 * (exchange_symbols ⋈ symbols ⋈ api_systems) plus the accounts row for form
 * defaults. Core's real schema is MySQL-coupled and excluded from the SQLite
 * suite (see TestCase), so stub the minimum shape the listing query selects.
 */
beforeEach(function (): void {
    // The coverage gate reads the real clock, so never start a test in the last
    // seconds of a UTC day: seeded candles and the gate must agree on "today".
    if (86400 - (time() % 86400) <= 5) {
        sleep(6);
    }
    $this->freezeTime();

    DB::connection()->getPdo()->sqliteCreateFunction(
        'CONCAT',
        static fn (mixed ...$parts): string => implode('', $parts),
    );

    if (! Schema::hasTable('api_systems')) {
        CoreSchema::create('api_systems');
    }
    if (! Schema::hasTable('symbols')) {
        CoreSchema::create('symbols');
    }
    if (! Schema::hasTable('exchange_symbols')) {
        CoreSchema::create('exchange_symbols', 'exchange_symbol_prices');
    }
    if (! Schema::hasTable('accounts')) {
        CoreSchema::create('accounts');
    }
    // CandleCoverageVerifier::verify() only reads candles.timestamp for a
    // (symbol, timeframe) — stub the minimum so the run/approve risk gate runs.
    if (! Schema::hasTable('candles')) {
        CoreSchema::create('candles');
    }
    if (! Schema::hasTable('steps')) {
        CoreSchema::create('steps');
    }
    if (! Schema::hasTable('steps_dispatcher')) {
        CoreSchema::create('steps_dispatcher');
    }
});

/** An exchange is listed once; every token seeded here shares it. */
function backtestBinanceId(): int
{
    return (int) (DB::table('api_systems')->where('canonical', 'binance')->value('id')
        ?? DB::table('api_systems')->insertGetId(['canonical' => 'binance', 'is_active' => true]));
}

function seedBacktestableToken(): int
{
    $apiSystemId = backtestBinanceId();
    $symbolId = DB::table('symbols')->insertGetId([
        'token' => 'BTC',
        'cmc_ranking' => 1,
        'cmc_category' => 'Layer 1',
        'image_url' => 'https://s2.coinmarketcap.com/static/img/coins/64x64/1.png',
    ]);

    return (int) DB::table('exchange_symbols')->insertGetId([
        'symbol_id' => $symbolId,
        'api_system_id' => $apiSystemId,
        'token' => 'BTC',
        'quote' => 'USDT',
        'percentage_gap_long' => '0.60',
        'percentage_gap_short' => '0.60',
        'total_limit_orders' => 4,
        'limit_quantity_multipliers' => '[2,2,2,2]',
        'was_backtesting_approved' => true,
        'backtesting_review_status' => 'approved',
        'is_manually_enabled' => true,
        'direction' => 'long',
    ]);
}

/**
 * Seed a Binance symbol that becomes fully tradeable when approval also
 * enables it manually, unless one of the supplied gate overrides blocks it.
 *
 * @param  array<string, mixed>  $overrides
 */
function seedImmediateTradeableToken(array $overrides = []): int
{
    $token = $overrides['token'] ?? 'ETH';
    $cmcRanking = $overrides['cmc_ranking'] ?? 2;
    unset($overrides['token'], $overrides['cmc_ranking']);

    $apiSystemId = backtestBinanceId();
    $symbolId = DB::table('symbols')->insertGetId([
        'token' => $token,
        'cmc_ranking' => $cmcRanking,
        'cmc_category' => 'Layer 1',
        'image_url' => null,
    ]);

    return (int) DB::table('exchange_symbols')->insertGetId(array_merge([
        'symbol_id' => $symbolId,
        'api_system_id' => $apiSystemId,
        'token' => $token,
        'quote' => 'USDT',
        'percentage_gap_long' => '0.60',
        'percentage_gap_short' => '0.60',
        'total_limit_orders' => 4,
        'limit_quantity_multipliers' => '[2,2,2,2]',
        'was_backtesting_approved' => false,
        'backtesting_review_status' => null,
        // Approval deliberately changes this false gate to true.
        'is_manually_enabled' => false,
        'api_statuses' => json_encode(['has_taapi_data' => true], JSON_THROW_ON_ERROR),
        'has_no_indicator_data' => false,
        'is_marked_for_delisting' => false,
        'system_disabled_at' => null,
        'is_price_aligned' => true,
        'has_price_trend_misalignment' => false,
        'has_early_direction_change' => false,
        'has_invalid_indicator_direction' => false,
        'leverage_brackets' => '[]',
        'direction' => 'long',
        'tradeable_at' => null,
        'indicators_timeframe' => '1d',
        'btc_correlation_rolling' => json_encode(['1d' => 0.72], JSON_THROW_ON_ERROR),
    ], $overrides));
}

function backtestAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

function backtestRow(int $exchangeSymbolId): object
{
    return DB::table('exchange_symbols')->where('id', $exchangeSymbolId)->first();
}

/**
 * @param  array<string, mixed>  $extra
 */
function postBacktesting(string $endpoint, array $extra): Illuminate\Testing\TestResponse
{
    $admin = backtestAdmin();

    return test()->actingAs($admin)->postJson('https://admin.kraite.test/system/backtesting/'.$endpoint, $extra);
}

/**
 * @param  array<string, mixed>  $extra
 */
function postDecision(int $exchangeSymbolId, bool $approve, array $extra = []): Illuminate\Testing\TestResponse
{
    return postBacktesting('toggle-approval', array_merge(
        ['exchange_symbol_id' => $exchangeSymbolId, 'approve' => $approve, 'timeframe' => '1d'],
        $extra,
    ));
}

/**
 * @param  array<string, mixed>  $extra
 */
function postRun(int $exchangeSymbolId, array $extra = []): Illuminate\Testing\TestResponse
{
    return postBacktesting('run', array_merge(
        ['exchange_symbol_id' => $exchangeSymbolId, 'timeframe' => '1d', 'tp_percent' => 1.5, 'sl_percent' => 8],
        $extra,
    ));
}

/**
 * Another listing of the same token, on Binance or another exchange.
 *
 * @param  array<string, mixed>  $overrides
 */
function seedSiblingListing(int $exchangeSymbolId, array $overrides = [], string $exchange = 'binance'): int
{
    $source = (array) backtestRow($exchangeSymbolId);
    unset($source['id']);

    if ($exchange !== 'binance') {
        $source['api_system_id'] = DB::table('api_systems')->insertGetId(['canonical' => $exchange, 'is_active' => true]);
    } else {
        $source['quote'] = 'USDC';
    }

    return (int) DB::table('exchange_symbols')->insertGetId(array_merge($source, $overrides));
}

/**
 * Seed `$count` contiguous candles for a symbol+timeframe ending at `$endTs`.
 */
function seedCandles(int $exchangeSymbolId, string $timeframe, int $count, int $endTs): void
{
    $iv = BacktestTimeframe::from($timeframe)->seconds();
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'exchange_symbol_id' => $exchangeSymbolId,
            'timeframe' => $timeframe,
            'timestamp' => $endTs - ($i * $iv),
        ];
    }
    DB::table('candles')->insert($rows);
}

it('redirects guests on the backtesting console page to login', function (): void {
    $this->get('https://admin.kraite.test/system/backtesting')
        ->assertRedirect();
});

it('forbids non-admin users from the backtesting console page', function (): void {
    $user = User::factory()->create(['is_admin' => false]);

    $this->actingAs($user)
        ->get('https://admin.kraite.test/system/backtesting')
        ->assertForbidden();
});

it('renders the backtesting workspace for admins', function (): void {
    seedBacktestableToken();
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/backtesting');

    $response->assertSuccessful();
    // Page chrome + the Alpine workspace bootstrap are present.
    $response->assertSee('Backtesting', false);
    $response->assertSee('btConsole(', false);
    // The seeded token reached the client config.
    $response->assertSee('BTC', false);
    // The token's logo URL is wired into the selector config for the avatar.
    // (@js escapes slashes, so assert the slash-free host segment.)
    $response->assertSee('s2.coinmarketcap.com', false);
    expect(data_get($response->viewData('symbols'), 'USDT.0.direction'))->toBe('LONG');
    $response->assertSee('x-show="s.direction"', false);
    $response->assertSee('x-text="s.direction"', false);
    $response->assertSee('x-show="selected.direction"', false);
    $response->assertSee('x-text="selected.direction"', false);
    // The endpoints the workspace drives are wired into the bootstrap.
    // (@js escapes slashes, so assert the unique hyphenated path segments.)
    $response->assertSee('fetch-candles', false);
    $response->assertSee('verify-coverage', false);
    $response->assertSee('coverage-status', false);
    $response->assertSee('toggle-approval', false);
    $response->assertSee('ai-insights', false);
    // The proposal evidence floor is wired in: a zero-resolved run must never
    // read as "Recommend approve", thin samples fall back to manual review,
    // and Approve locks on nothing-simulated runs.
    $response->assertSee('resolvedSims === 0', false);
    // The SL-coverage tiers panel renders from totals.sl_coverage.
    $response->assertSee('Stop-loss coverage', false);
    $response->assertSee('Latest SL · ', false);
    $response->assertSee('relativeAge(d.latest_stop_at)', false);
    // Market volatility uses Binance-compatible UTC-day range normalization.
    $response->assertSee('Max daily amplitude %', false);
    $response->assertSee('fmtFixed(totals.max_daily_amplitude_pct, 2)', false);
    $response->assertSee("totals.max_daily_amplitude_date + ' UTC'", false);
    // The toast is teleported outside the scroll shell and centered without
    // Tailwind transform utilities, whose defaults are absent with Preflight off.
    $response->assertSee('x-teleport="body"', false);
    $response->assertSee(':data-theme="contentDark ? \'dark\' : \'light\'"', false);
    $response->assertSee('fixed inset-x-0 bottom-[calc(41px+1.5rem)] z-[90] flex justify-center px-4', false);
    $response->assertSee('w-max max-w-full flex items-center gap-2.5', false);
    $response->assertDontSee('left-1/2 -translate-x-1/2 z-[90] w-max', false);
    // Every adjustment candidate row carries a one-click apply-and-re-run button.
    $response->assertSee('Apply this config and backtest again', false);
    $response->assertSee('Immediate Tradeable', false);
});

it('reports contiguous candles as contiguous, not complete, in the fetch summary', function (): void {
    $esId = seedBacktestableToken();
    // A non-Binance listing with the TAAPI top-up off calls no outside source.
    DB::table('api_systems')->update(['canonical' => 'bybit']);
    seedCandles($esId, '1d', 3, intdiv(time(), 86400) * 86400 - 86400);

    $message = postBacktesting('fetch-candles', ['exchange_symbol_id' => $esId, 'timeframe' => '1d', 'taapi_topup' => false])
        ->assertStatus(422)
        ->json('message');

    expect($message)->toContain('Coverage: contiguous (3 candles')->not->toContain('Coverage: complete');
});

it('marks only symbols where approval is the final tradeability action', function (): void {
    $immediateId = seedImmediateTradeableToken();
    $blockedId = seedImmediateTradeableToken([
        'token' => 'SOL',
        'cmc_ranking' => 5,
        'direction' => null,
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)
        ->get('https://admin.kraite.test/system/backtesting')
        ->assertSuccessful();

    $symbols = collect($response->viewData('symbols'))
        ->flatMap(static fn (array $group): array => $group)
        ->keyBy('id');

    expect($symbols[$immediateId]['is_immediately_tradeable'])->toBeTrue()
        ->and($symbols[$blockedId]['is_immediately_tradeable'])->toBeFalse();
});

it('turns an immediate candidate tradeable through approval alone', function (): void {
    $exchangeSymbolId = seedImmediateTradeableToken();

    expect(ExchangeSymbol::query()->whereKey($exchangeSymbolId)->awaitingBacktestingApproval()->exists())->toBeTrue()
        ->and(ExchangeSymbol::query()->whereKey($exchangeSymbolId)->tradeable()->exists())->toBeFalse();

    postDecision($exchangeSymbolId, true)->assertOk()->assertJsonPath('backtesting_review_status', 'approved');

    expect(ExchangeSymbol::query()->whereKey($exchangeSymbolId)->awaitingBacktestingApproval()->exists())->toBeFalse()
        ->and(ExchangeSymbol::query()->whereKey($exchangeSymbolId)->tradeable()->exists())->toBeTrue();
});

it('grades stale candle data and says so instead of refusing the run', function (): void {
    $esId = seedBacktestableToken();
    $iv = BacktestTimeframe::OneDay->seconds();
    // Contiguous daily candles, but the latest is ~6 days old: stale for 1d.
    seedCandles($esId, '1d', 60, intdiv(time(), $iv) * $iv - (6 * $iv));

    $response = postRun($esId)->assertOk()->assertJsonPath('ok', true);

    expect($response->json('coverage_warning'))->toStartWith('Graded on imperfect data: ')->toContain('stale');
});

it('leaves approval to the admin even on stale candle data', function (): void {
    $esId = seedImmediateTradeableToken();
    $iv = BacktestTimeframe::OneDay->seconds();
    seedCandles($esId, '1d', 60, intdiv(time(), $iv) * $iv - (6 * $iv));

    postDecision($esId, true)->assertOk();

    $row = backtestRow($esId);
    expect($row->backtesting_review_status)->toBe('approved')
        ->and((bool) $row->was_backtesting_approved)->toBeTrue()
        ->and((bool) $row->is_manually_enabled)->toBeTrue();
});

it('dates every approve or reject so a re-test knows how old the standing call is', function (): void {
    $esId = seedBacktestableToken();
    DB::table('exchange_symbols')->where('id', $esId)->update(['backtesting_reviewed_at' => null]);
    $admin = User::factory()->create(['is_admin' => true]);

    // (The cross-exchange propagation in the core observer is MySQL-coupled and
    // cannot complete under the SQLite stub — same limitation the coverage tests
    // above document — so this asserts the persisted row, not the response.)
    $this->actingAs($admin)
        ->postJson('https://admin.kraite.test/system/backtesting/toggle-approval', [
            'exchange_symbol_id' => $esId,
            'approve' => false,
            'timeframe' => '1d',
        ]);

    $row = DB::table('exchange_symbols')->where('id', $esId)->first();
    $decidedAt = $row->backtesting_reviewed_at;

    expect($row->backtesting_review_status)->toBe('rejected');

    expect($decidedAt)->not->toBeNull()
        ->and(Carbon\Carbon::parse($decidedAt)->isToday())->toBeTrue();
});

it('hands the console the live configuration and decision date behind each token', function (): void {
    $esId = seedBacktestableToken();
    DB::table('exchange_symbols')->where('id', $esId)->update([
        'profit_percentage' => '0.41',
        'stop_market_percentage' => '3.15',
        'backtesting_reviewed_at' => '2026-07-23 15:28:07',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $html = $this->actingAs($admin)->get('https://admin.kraite.test/system/backtesting')->assertSuccessful()->getContent();

    // @js emits the payload as JSON.parse('…') with unicode-escaped quotes.
    $payload = str_replace('\u0022', '"', (string) $html);
    preg_match('/"liveTp":"([^"]*)"/', $payload, $tp);
    preg_match('/"liveSl":"([^"]*)"/', $payload, $sl);
    preg_match('/"decidedAt":"([^"]*)"/', $payload, $decided);

    // The token carries what it is live with, so the form can be reset to the
    // conditions the standing decision was taken against.
    expect($tp[1] ?? null)->toBe('0.41')
        ->and($sl[1] ?? null)->toBe('3.15')
        ->and($decided[1] ?? '')->toContain('2026-07-23');
});

it('offers a reload of the live configuration and shows when the decision was taken', function (): void {
    $view = (string) $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')->assertSuccessful()->getContent();

    expect($view)
        ->toContain('Reload current configuration')
        ->toContain('x-on:click="loadLiveConfiguration()"')
        ->toContain('<template x-if="hasLiveConfiguration">')
        // A decided token states when, and says so plainly when the date
        // predates the audit trail rather than showing nothing.
        ->toContain('<template x-if="status && decidedAtLabel">')
        ->toContain('Decision date not recorded');
});

it('refuses a percentage the database cannot store instead of failing', function (string $field, float $value): void {
    $esId = seedImmediateTradeableToken();

    postDecision($esId, true, [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);

    expect(backtestRow($esId)->backtesting_review_status)->toBeNull();
})->with([
    ['tp_percent', 1000.0],
    ['sl_percent', 1000.0],
    ['gap_long_percent', 1000.0],
    ['gap_short_percent', 1000.0],
    ['tp_percent', 0.0001],
    ['sl_percent', 0.001],
    ['gap_long_percent', 0.001],
]);

it('replaces the settings of an already approved token and keeps it tradeable', function (): void {
    $esId = seedImmediateTradeableToken();
    postDecision($esId, true, ['tp_percent' => 0.4, 'sl_percent' => 3, 'gap_long_percent' => 4, 'gap_short_percent' => 5])->assertOk();

    postDecision($esId, true, ['tp_percent' => 0.6, 'sl_percent' => 4, 'gap_long_percent' => 6, 'gap_short_percent' => 7])->assertOk();

    $row = backtestRow($esId);
    expect((float) $row->profit_percentage)->toBe(0.6)
        ->and((float) $row->stop_market_percentage)->toBe(4.0)
        ->and((float) $row->percentage_gap_long)->toBe(6.0)
        ->and((float) $row->percentage_gap_short)->toBe(7.0)
        ->and(ExchangeSymbol::query()->whereKey($esId)->tradeable()->exists())->toBeTrue();
});

it('copies approval to sibling listings and leaves a switched-off sibling off', function (): void {
    $esId = seedImmediateTradeableToken();
    $offId = seedSiblingListing($esId, ['is_manually_enabled' => false]);

    postDecision($esId, true, ['tp_percent' => 0.4])->assertOk();

    $sibling = backtestRow($offId);
    expect($sibling->backtesting_review_status)->toBe('approved')
        ->and((float) $sibling->profit_percentage)->toBe(0.4)
        ->and((bool) $sibling->is_manually_enabled)->toBeFalse();

    // Approving the switched-off row itself is an explicit decision for that row.
    postDecision($offId, true, ['tp_percent' => 0.4])->assertOk();

    expect((bool) backtestRow($offId)->is_manually_enabled)->toBeTrue();
});

it('saves nothing when copying the decision to a sibling listing fails', function (): void {
    $esId = seedImmediateTradeableToken();
    $siblingId = seedSiblingListing($esId);
    DB::statement("CREATE TRIGGER refuse_sibling BEFORE UPDATE ON exchange_symbols WHEN OLD.id = {$siblingId} BEGIN SELECT RAISE(ABORT, 'sibling write failed'); END");

    postDecision($esId, true, ['tp_percent' => 0.4])->assertStatus(500)->assertJsonPath('ok', false);

    $row = backtestRow($esId);
    expect($row->backtesting_review_status)->toBeNull()
        ->and((bool) $row->is_manually_enabled)->toBeFalse()
        ->and($row->profit_percentage)->toBeNull();
});

it('takes decisions on Binance listings only', function (): void {
    $esId = seedImmediateTradeableToken();
    $bybitId = seedSiblingListing($esId, [], 'bybit');

    postDecision($bybitId, false)->assertStatus(422)->assertJsonValidationErrors('exchange_symbol_id');

    expect(backtestRow($bybitId)->backtesting_review_status)->toBeNull()
        ->and(backtestRow($esId)->backtesting_review_status)->toBeNull();
});

it('keeps renamed archive rows out of the list and out of reach', function (string $endpoint, array $payload): void {
    Illuminate\Support\Facades\Http::fake();
    $liveId = seedImmediateTradeableToken(['token' => 'GRAM']);
    $renamedId = seedImmediateTradeableToken(['token' => 'TON', 'system_disabled_reason' => 'renamed']);

    $listed = collect($this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')->viewData('symbols'))
        ->flatten(1)->pluck('id')->all();

    expect($listed)->toBe([$liveId]);

    postBacktesting($endpoint, ['exchange_symbol_id' => $renamedId, 'timeframe' => '1d'] + $payload)
        ->assertStatus(422)->assertJsonValidationErrors('exchange_symbol_id');

    expect(backtestRow($renamedId)->backtesting_review_status)->toBeNull()
        ->and(DB::table('steps')->count())->toBe(0);
})->with([
    'reject' => ['toggle-approval', ['approve' => false]],
    'approve' => ['toggle-approval', ['approve' => true]],
    'fetch' => ['fetch-candles', []],
    'ensure' => ['ensure-coverage', []],
]);

it('lists each row under the ticker its exchange uses', function (): void {
    seedImmediateTradeableToken(['token' => '1000SHIB']);
    DB::table('symbols')->update(['token' => 'SHIB']);

    $response = $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting');

    expect(data_get($response->viewData('symbols'), 'USDT.0.token'))->toBe('1000SHIB')
        ->and(data_get($response->viewData('symbols'), 'USDT.0.label'))->toBe('1000SHIB');
});

it('warns a run about thin history inside the window it asked for', function (array $extra, bool $warns): void {
    $esId = seedBacktestableToken();
    $iv = BacktestTimeframe::OneDay->seconds();
    seedCandles($esId, '1d', 5, intdiv(time(), $iv) * $iv - $iv);

    $warning = (string) postRun($esId, $extra)->assertOk()->json('coverage_warning');

    expect(str_contains($warning, 'thin history'))->toBe($warns);
})->with([
    'default 24 months' => [[], true],
    'window longer than the history' => [['candles_back' => 30], true],
    'window inside the history' => [['candles_back' => 3], false],
]);

function seedCoverageStep(int $exchangeSymbolId, int $maxMonths, string $state = StepDispatcher\States\Pending::class, array $extra = []): string
{
    $blockUuid = (string) Illuminate\Support\Str::uuid();
    DB::table('steps')->insert($extra + [
        'block_uuid' => $blockUuid,
        'index' => 1,
        'class' => Kraite\Core\Jobs\Backtest\EnsureBacktestCandleCoverageStep::class,
        'state' => $state,
        'arguments' => json_encode(['exchangeSymbolId' => $exchangeSymbolId, 'timeframe' => '1d', 'maxMonths' => $maxMonths, 'gapLookbackTs' => null]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $blockUuid;
}

it('reuses an in-flight coverage block only when it reaches far enough back', function (int $running, bool $reused): void {
    $esId = seedBacktestableToken();
    $blockUuid = seedCoverageStep($esId, $running);

    $response = postBacktesting('ensure-coverage', ['exchange_symbol_id' => $esId, 'timeframe' => '1d'])->assertOk();

    expect($response->json('reused'))->toBe($reused)
        ->and($response->json('block_uuid') === $blockUuid)->toBe($reused);
})->with([
    'shorter window' => [1, false],
    'same window' => [24, true],
    'longer window' => [48, true],
]);

it('reads a since date as UTC whatever the server timezone is', function (): void {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Zurich');

    try {
        $esId = seedBacktestableToken();
        postBacktesting('ensure-coverage', ['exchange_symbol_id' => $esId, 'timeframe' => '1d', 'since' => '2026-01-01'])->assertOk();

        $arguments = json_decode((string) DB::table('steps')->value('arguments'), true);
        expect($arguments['gapLookbackTs'])->toBe(Carbon\Carbon::parse('2026-01-01 00:00:00', 'UTC')->getTimestamp());
    } finally {
        date_default_timezone_set($zone);
    }
});

it('reports a failed fetch step instead of waiting on it', function (): void {
    $esId = seedBacktestableToken();
    $childBlock = (string) Illuminate\Support\Str::uuid();
    $blockUuid = seedCoverageStep($esId, 24, StepDispatcher\States\Running::class, ['child_block_uuid' => $childBlock]);
    DB::table('steps')->insert([
        'block_uuid' => $childBlock,
        'index' => 1,
        'class' => Kraite\Core\Jobs\Backtest\FetchVisionCandlesStep::class,
        'state' => StepDispatcher\States\Failed::class,
        'error_message' => 'worker ran out of memory',
    ]);

    $this->actingAs(backtestAdmin())
        ->getJson('https://admin.kraite.test/system/backtesting/coverage-status?block_uuid='.$blockUuid)
        ->assertOk()
        ->assertJsonPath('state', 'failed')
        ->assertJsonPath('error', 'worker ran out of memory');
});

it('suggests adjustments for a token with stored gaps when the form leaves them empty', function (): void {
    $esId = seedBacktestableToken();

    $response = postBacktesting('suggest-adjustment', [
        'exchange_symbol_id' => $esId, 'timeframe' => '1d', 'tp_percent' => 0.4, 'sl_percent' => 3,
        'gap_long_percent' => null, 'gap_short_percent' => null,
    ])->assertOk();

    expect($response->json('candidates.0.gap_long'))->toBe(1.1)
        // No candles, so nothing was tested: zero stops must not read as safe.
        ->and(collect($response->json('candidates'))->pluck('acceptable')->unique()->all())->toBe([false])
        ->and($response->json('best'))->toBeNull();
});

it('says why it cannot suggest an adjustment for a token without gaps', function (): void {
    $esId = seedBacktestableToken();
    // The column is required today, so the guard is reached by relaxing it here.
    Schema::table('exchange_symbols', fn (Illuminate\Database\Schema\Blueprint $table) => $table->decimal('percentage_gap_long', 5, 2)->nullable()->change());
    DB::table('exchange_symbols')->where('id', $esId)->update(['percentage_gap_long' => null]);

    postBacktesting('suggest-adjustment', ['exchange_symbol_id' => $esId, 'timeframe' => '1d', 'tp_percent' => 0.4, 'sl_percent' => 3])
        ->assertStatus(422)
        ->assertJsonPath('error', 'This token has no stored limit gap. Fill in Gap long and Gap short, then try again.');
});

it('answers with AI insights and puts stopped runs ahead of inconclusive ones', function (): void {
    Laravel\Ai\AnonymousAgent::fake(['## Diagnosis']);
    $esId = seedBacktestableToken();
    $rows = array_fill(0, 60, ['status' => 'inconclusive', 'direction' => 'LONG']);
    $rows[] = ['status' => 'stopped_out', 'direction' => 'SHORT'];

    postBacktesting('ai-insights', [
        'exchange_symbol_id' => $esId, 'timeframe' => '1d', 'totals' => ['stops' => 1],
        'meta' => ['timeframe' => '1d'], 'config' => ['tp_percent' => '0.4'], 'rows' => $rows,
    ])->assertOk()->assertJsonPath('insights', '## Diagnosis');

    Laravel\Ai\AnonymousAgent::assertPrompted(
        fn ($prompt): bool => str_contains($prompt->prompt, 'stopped_out') && str_contains($prompt->prompt, 'FAILURE ROWS'),
    );
});

it('keeps stopped rows when the failure list is cut to its cap', function (): void {
    $rows = [['status' => 'inconclusive', 'n' => 1], ['status' => 'inconclusive', 'n' => 2], ['status' => 'stopped_out', 'n' => 3]];

    expect(array_column(App\Services\Backtesting\StoppedFirst::sort($rows), 'n'))->toBe([3, 1, 2]);
});

it('hands a pending token to the console as not reviewed', function (): void {
    $esId = seedBacktestableToken();
    DB::table('exchange_symbols')->where('id', $esId)->update(['backtesting_review_status' => 'pending']);

    $html = $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')->assertSuccessful()->getContent();

    expect(str_replace('\u0022', '"', (string) $html))->toContain('"status":null')->not->toContain('"status":"pending"');
});

it('describes the coverage check as a warning, never as a block', function (): void {
    $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')
        ->assertDontSee('grading and approval are', false)
        ->assertDontSee('before it will grade', false)
        ->assertDontSee('only on complete, current data', false)
        ->assertSee('Stale or gappy data is graded with a warning.', false);
});

it('shows the failure counts as figures from the whole run, not as dead filters', function (): void {
    seedBacktestableToken();

    $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')
        ->assertSee('x-text="totals.stops || 0"', false)
        ->assertDontSee('statusFilter', false);
});

it('records which sysadmin approved or rejected a token', function (bool $approve): void {
    $exchangeSymbolId = seedBacktestableToken();

    postDecision($exchangeSymbolId, $approve)->assertOk();

    $entry = DB::table('model_logs')->where('event_type', 'backtesting_approval_updated')->sole();
    expect((int) $entry->loggable_id)->toBe($exchangeSymbolId)
        ->and((int) $entry->relatable_id)->toBe((int) User::query()->where('is_admin', true)->value('id'))
        ->and(json_decode((string) $entry->metadata, true)['approved'])->toBe($approve);
})->with(['approve' => [true], 'reject' => [false]]);

it('shows keyboard focus on the token filter boxes', function (): void {
    $this->actingAs(backtestAdmin())->get('https://admin.kraite.test/system/backtesting')
        ->assertSee('has-[:focus-visible]:outline', false);
});

it('repeats a decision the database dropped to break a deadlock', function (): void {
    $esId = seedImmediateTradeableToken();

    // A nested transaction is never repeated, so the decision runs on a copy
    // of the schema on its own connection, outside the test transaction.
    $source = DB::connection();
    config(['database.connections.deadlock' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $copy = DB::connection('deadlock');
    foreach ($source->select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
        $copy->statement($table->sql);
    }
    foreach (['api_systems', 'symbols', 'exchange_symbols'] as $table) {
        foreach ($source->table($table)->get() as $row) {
            $copy->table($table)->insert((array) $row);
        }
    }

    $attempts = 0;
    ExchangeSymbol::saving(function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('deadlock');

    try {
        app(App\Services\Backtesting\BacktestApprovalService::class)
            ->decide(['exchange_symbol_id' => $esId, 'approve' => true, 'tp_percent' => 0.4]);
        $status = DB::table('exchange_symbols')->where('id', $esId)->value('backtesting_review_status');
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('deadlock');
    }

    expect($status)->toBe('approved')->and($attempts)->toBe(2);
});

it('reuses an in-flight coverage block only when its gap search starts early enough', function (int $asked, bool $reused): void {
    $esId = seedBacktestableToken();
    $blockUuid = seedCoverageStep($esId, 48);
    DB::table('steps')->where('block_uuid', $blockUuid)->update([
        'arguments' => json_encode(['exchangeSymbolId' => $esId, 'timeframe' => '1d', 'maxMonths' => 48, 'gapLookbackTs' => now('UTC')->subDays(30)->getTimestamp()]),
    ]);

    $response = postBacktesting('ensure-coverage', ['exchange_symbol_id' => $esId, 'timeframe' => '1d', 'since' => now('UTC')->subDays($asked)->toDateString()])->assertOk();

    expect($response->json('reused'))->toBe($reused);
})->with([
    'asks for older history' => [60, false],
    'asks for newer history' => [5, true],
]);
