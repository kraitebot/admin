<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AnonymousAgent;
use Tests\Support\CoreSchema;

const TRIAGE_FAILED = 'StepDispatcher\\States\\Failed';

beforeEach(function (): void {
    foreach (['steps', 'trading_steps'] as $table) {
        CoreSchema::create($table);
    }
});

afterEach(function (): void {
    Schema::dropIfExists('steps');
    Schema::dropIfExists('trading_steps');
});

function triageAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

/** @param array<string, mixed> $attributes */
function failedStep(array $attributes = [], string $table = 'steps'): int
{
    return DB::table($table)->insertGetId(array_merge([
        'class' => 'App\\Jobs\\Boom',
        'state' => TRIAGE_FAILED,
        'error_message' => 'boom',
        'created_at' => now('UTC')->subMinutes(5)->toDateTimeString(),
    ], $attributes));
}

it('shows a new verdict at once instead of the cached list', function (): void {
    failedStep();
    $admin = triageAdmin();
    AnonymousAgent::fake(['A fresh verdict.']);

    $this->actingAs($admin)->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertJsonPath('failures.0.verdict', null);

    $this->actingAs($admin)
        ->postJson('https://admin.kraite.test/system/engine/failures/troubleshoot', ['class' => 'App\\Jobs\\Boom'])
        ->assertSuccessful()
        ->assertJsonPath('verdict', 'A fresh verdict.');

    $this->actingAs($admin)->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertJsonPath('failures.0.verdict', 'A fresh verdict.');
});

it('analyses the same occurrence the list shows, skipping recovered and expired ones', function (): void {
    $open = failedStep(['created_at' => now('UTC')->subDays(2)->toDateTimeString(), 'error_message' => 'still open']);
    $recovered = failedStep(['workflow_id' => 'wf-1', 'error_message' => 'recovered', 'created_at' => now('UTC')->subMinute()->toDateTimeString()]);
    DB::table('steps')->insert([
        'class' => 'App\\Jobs\\Rescue', 'state' => 'StepDispatcher\\States\\Completed',
        'type' => 'resolve-exception', 'workflow_id' => 'wf-1',
    ]);
    $expired = failedStep(['class' => 'App\\Jobs\\Old', 'created_at' => now('UTC')->subDays(15)->toDateTimeString()], 'trading_steps');
    $admin = triageAdmin();
    AnonymousAgent::fake(['Verdict for the open one.']);

    $this->actingAs($admin)->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertJsonCount(1, 'failures')
        ->assertJsonPath('failures.0.error_snippet', 'still open')
        ->assertJsonPath('failures.0.age', '2d');

    $this->actingAs($admin)
        ->postJson('https://admin.kraite.test/system/engine/failures/troubleshoot', ['class' => 'App\\Jobs\\Boom'])
        ->assertSuccessful();
    $this->actingAs($admin)
        ->postJson('https://admin.kraite.test/system/engine/failures/troubleshoot', ['class' => 'App\\Jobs\\Old'])
        ->assertNotFound();

    expect(DB::table('steps')->where('id', $open)->value('exception_verdict'))->toBe('Verdict for the open one.')
        ->and(DB::table('steps')->where('id', $recovered)->value('exception_verdict'))->toBeNull()
        ->and(DB::table('trading_steps')->where('id', $expired)->value('exception_verdict'))->toBeNull();
});

it('keeps secrets out of what is sent to the AI provider', function (): void {
    failedStep([
        'arguments' => json_encode(['accountId' => 7, 'api_key' => 'KEY-DUMMY-1', 'nested' => ['passphrase' => 'PASS-DUMMY-2']]),
        'error_message' => 'GET https://api.test/order?symbol=BTC&signature=SIG-DUMMY-3 failed; Authorization: Bearer BEAR-DUMMY-4',
        'error_stack_trace' => "#0 Client->sign(['secret' => 'SECRET-DUMMY-5'])",
    ]);
    $prompts = [];
    AnonymousAgent::fake(function (string $prompt) use (&$prompts): string {
        $prompts[] = $prompt;

        return 'ok';
    });

    $this->actingAs(triageAdmin())
        ->postJson('https://admin.kraite.test/system/engine/failures/troubleshoot', ['class' => 'App\\Jobs\\Boom'])
        ->assertSuccessful();

    expect($prompts)->toHaveCount(1)
        ->and($prompts[0])->toContain('accountId')->toContain('symbol=BTC')->toContain('[redacted]')
        ->not->toContain('DUMMY');
});

it('does not hand the provider error to the browser', function (): void {
    failedStep();
    AnonymousAgent::fake(fn () => throw new RuntimeException('key sk-dummy rejected at /srv/app/Client.php'));

    $response = $this->actingAs(triageAdmin())
        ->postJson('https://admin.kraite.test/system/engine/failures/troubleshoot', ['class' => 'App\\Jobs\\Boom'])
        ->assertStatus(500)
        ->assertJsonPath('ok', false);

    expect($response->json('error'))->toBe('The AI triage failed. The details are in the application log.')
        ->and(DB::table('steps')->value('exception_verdict'))->toBeNull();
});

it('reports unreadable failures as unreadable, never as an empty list', function (): void {
    Cache::forget('system.engine.failures');
    Schema::drop('steps');
    Schema::create('steps', fn (Blueprint $blueprint) => $blueprint->id());

    $this->actingAs(triageAdmin())->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertSuccessful()
        ->assertJsonPath('failures', null);
});

it('reports missing step tables as unreadable too', function (): void {
    Schema::drop('steps');
    Schema::drop('trading_steps');

    $this->actingAs(triageAdmin())->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertJsonPath('failures', null);
});

it('lists no failures as an empty list when the tables read cleanly', function (): void {
    $this->actingAs(triageAdmin())->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertJsonPath('failures', []);
});

it('lists every failing class from one query, showing its newest occurrence across tables', function (): void {
    foreach (range(1, 12) as $n) {
        failedStep(['class' => "App\\Jobs\\Boom{$n}", 'error_message' => "older {$n}", 'created_at' => now('UTC')->subHours(30 - $n)->toDateTimeString()]);
        failedStep(['class' => "App\\Jobs\\Boom{$n}", 'error_message' => "newest {$n}", 'exception_verdict' => "verdict {$n}", 'created_at' => now('UTC')->subHours(14 - $n)->toDateTimeString()], 'trading_steps');
    }

    DB::enableQueryLog();
    $failures = $this->actingAs(triageAdmin())
        ->getJson('https://admin.kraite.test/system/engine/failures')
        ->assertOk()
        ->assertJsonCount(12, 'failures')
        ->json('failures');

    expect($failures[0])->toMatchArray([
        'class' => 'App\\Jobs\\Boom12', 'occurrences' => 2, 'error_snippet' => 'newest 12', 'verdict' => 'verdict 12', 'age' => '2h',
    ])->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '"steps"')))->toHaveCount(1);
});
