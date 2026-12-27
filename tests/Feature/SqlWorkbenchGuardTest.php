<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\ReadOnlySqlBrowser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

const SQL_GUARD_URL = 'https://admin.kraite.test/system/sql-query';

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_admin' => true]);
});

it('refuses statements the database would run but the guard would not see', function (string $query): void {
    $this->actingAs($this->admin)
        ->postJson(SQL_GUARD_URL, ['query' => $query])
        ->assertUnprocessable()
        ->assertJsonPath('error', fn (string $error): bool => str_contains($error, 'not allowed'));
})->with([
    'executable comment' => 'SELECT /*!SLEEP(10)*/ 1',
    'versioned locking clause' => 'SELECT 1 /*!80000 FOR UPDATE */',
    'MariaDB executable comment' => 'SELECT 1 /*M!100100 FOR UPDATE */',
    'optimizer hint' => 'SELECT /*+ MAX_EXECUTION_TIME(0) */ 1',
    'double minus without a space' => 'SELECT 1--SLEEP(10)',
    'quoted function name' => 'SELECT `sleep`(10)',
    'backslash ending a quoted name' => 'SELECT 1 AS `a\\`, SLEEP(10)',
    'share lock' => 'SELECT 1 FOR SHARE',
    'legacy share lock' => 'SELECT 1 LOCK IN SHARE MODE',
]);

it('runs ordinary reads that only look like the refused forms', function (string $query): void {
    $this->actingAs($this->admin)
        ->postJson(SQL_GUARD_URL, ['query' => $query])
        ->assertSuccessful()
        ->assertJsonPath('total', 1);
})->with([
    'trailing line comment' => 'SELECT 1 AS a -- note',
    'trailing semicolon and comment' => 'SELECT 1 AS a -- note;',
    'minus a negative number' => 'SELECT 1--1 AS a',
    'a column quoted with a blocked word' => 'SELECT 1 AS `for share`',
    'an executable comment inside a string' => "SELECT '/*! x */' AS a",
]);

it('gives every query a time limit and records who ran what', function (): void {
    Log::spy();
    DB::enableQueryLog();

    $this->actingAs($this->admin)
        ->postJson(SQL_GUARD_URL, ['query' => "SELECT 1 AS a, 'x' AS token_name WHERE 'token' = 'token'"])
        ->assertSuccessful();

    $statements = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, '_sql_editor_source'));

    expect($statements)->toHaveCount(2)
        ->and($statements->every(fn (string $sql): bool => str_starts_with($sql, 'SELECT /*+ MAX_EXECUTION_TIME(5000) */')))->toBeTrue();

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === '[SQL workbench] query'
        && $context['user_id'] === $this->admin->id
        && str_contains($context['query'], 'SELECT 1 AS a')
        && $context['total'] === 1)->once();
});

it('keeps credentials typed into a query out of the log', function (): void {
    Log::spy();

    $this->actingAs($this->admin)
        ->postJson(SQL_GUARD_URL, ['query' => "SELECT 1 AS a WHERE 'x' <> 'api_key = DUMMY-KEY-1'"])
        ->assertSuccessful();

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => ! str_contains($context['query'], 'DUMMY'))->once();
});

it('explains a duplicate column name and a stopped query', function (int $code, string $expected): void {
    $previous = new PDOException('driver text');
    $previous->errorInfo = ['HY000', $code, 'driver text'];

    expect(app(ReadOnlySqlBrowser::class)->explain(new QueryException('mysql', 'select 1', [], $previous)))->toContain($expected);
})->with([
    'duplicate column' => [1060, 'alias'],
    'time limit' => [3024, 'longer than 5 seconds'],
]);
