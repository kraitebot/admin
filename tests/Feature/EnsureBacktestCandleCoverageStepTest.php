<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Jobs\Backtest\EnsureBacktestCandleCoverageStep;
use Kraite\Core\Jobs\Backtest\FetchRestCandlesStep;
use Kraite\Core\Jobs\Backtest\FetchTaapiCandlesStep;
use Kraite\Core\Jobs\Backtest\FetchVisionCandlesStep;
use Kraite\Core\Jobs\Backtest\VerifyCoverageResultStep;
use StepDispatcher\Models\Step;
use StepDispatcher\States\Pending;
use Tests\Support\CoreSchema;

beforeEach(function (): void {
    // The coverage gate reads the real clock, so never start a test in the last
    // seconds of a UTC day: seeded candles and the gate must agree on "today".
    if (86400 - (time() % 86400) <= 5) {
        sleep(6);
    }
    $this->freezeTime();

    CoreSchema::create('api_systems', 'exchange_symbols', 'candles', 'steps', 'steps_dispatcher');
});

function seedCoverageSymbol(): int
{
    $apiSystemId = DB::table('api_systems')->insertGetId(['canonical' => 'binance']);

    return (int) DB::table('exchange_symbols')->insertGetId([
        'api_system_id' => $apiSystemId,
        'token' => 'ETH',
        'quote' => 'USDT',
    ]);
}

function seedCoverageCandles(int $exchangeSymbolId, int $firstTimestamp, int $lastTimestamp): void
{
    $interval = BacktestTimeframe::OneDay->seconds();
    $rows = [];

    for ($timestamp = $firstTimestamp; $timestamp <= $lastTimestamp; $timestamp += $interval) {
        $rows[] = [
            'exchange_symbol_id' => $exchangeSymbolId,
            'timeframe' => '1d',
            'timestamp' => $timestamp,
        ];
    }

    DB::table('candles')->insert($rows);
}

function makeCoverageParent(): Step
{
    return Step::create([
        'class' => EnsureBacktestCandleCoverageStep::class,
        'state' => Pending::class,
        'queue' => 'indicators',
    ]);
}

it('fetches the requested history when ETH only has five fresh candles', function (): void {
    $exchangeSymbolId = seedCoverageSymbol();
    $interval = BacktestTimeframe::OneDay->seconds();
    $lastClosedTimestamp = intdiv(time(), $interval) * $interval - $interval;
    seedCoverageCandles($exchangeSymbolId, $lastClosedTimestamp - (4 * $interval), $lastClosedTimestamp);

    $job = new EnsureBacktestCandleCoverageStep($exchangeSymbolId, '1d');
    $job->step = makeCoverageParent();

    $result = $job->compute();
    $children = Step::query()
        ->where('block_uuid', $job->step->fresh()->child_block_uuid)
        ->orderBy('index')
        ->get();

    expect($result['spawned'])->toBeTrue()
        ->and($children->pluck('class')->all())->toBe([
            FetchVisionCandlesStep::class,
            FetchRestCandlesStep::class,
            FetchTaapiCandlesStep::class,
            VerifyCoverageResultStep::class,
        ])
        ->and($children->last()->arguments)->toMatchArray([
            'maxMonths' => 24,
            'requestedSinceTimestamp' => null,
        ]);

    $verifier = new VerifyCoverageResultStep($exchangeSymbolId, '1d');
    $verdict = $verifier->compute();

    expect($verdict['ready'])->toBeFalse()
        ->and($verdict['reason'])->toContain('thin history');
});

it('skips fetching when the full requested history window is already present', function (): void {
    $exchangeSymbolId = seedCoverageSymbol();
    $interval = BacktestTimeframe::OneDay->seconds();
    $lastClosedTimestamp = intdiv(time(), $interval) * $interval - $interval;
    $requestedBoundary = Carbon::now('UTC')->startOfMonth()->subMonth()->getTimestamp();
    seedCoverageCandles($exchangeSymbolId, $requestedBoundary, $lastClosedTimestamp);

    $job = new EnsureBacktestCandleCoverageStep($exchangeSymbolId, '1d', 1);
    $job->step = makeCoverageParent();

    $result = $job->compute();

    expect($result['spawned'])->toBeFalse()
        ->and($result['ready'])->toBeTrue()
        ->and($job->step->fresh()->child_block_uuid)->toBeNull();

    $verifier = new VerifyCoverageResultStep($exchangeSymbolId, '1d', 1);

    expect($verifier->compute()['ready'])->toBeTrue();
});
