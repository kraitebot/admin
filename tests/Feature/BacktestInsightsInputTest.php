<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

beforeEach(function (): void {
    CoreSchema::create('exchange_symbols');
});

afterEach(function (): void {
    Schema::dropIfExists('exchange_symbols');
});

it('refuses unreadable multipliers as invalid input, not as a server fault', function (string $multipliers): void {
    $symbolId = DB::table('exchange_symbols')->insertGetId([]);
    Log::spy();

    $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->postJson(route('system.backtesting.ai-insights'), [
            'exchange_symbol_id' => $symbolId,
            'timeframe' => '1d',
            'totals' => ['total' => 1],
            'meta' => ['total_limit_orders' => 4],
            'config' => ['multipliers' => $multipliers],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['config' => 'Invalid multipliers entry']);

    Log::shouldNotHaveReceived('error');
})->with(['words' => ['invalid'], 'a negative rung' => ['2,-1']]);
