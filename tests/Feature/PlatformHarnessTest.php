<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreSchema;

it('refuses a web call that no test faked', function (): void {
    Http::get('https://exchange.example.test/balance');
})->throws(StrayRequestException::class);

it('refuses a command that no test faked', function (): void {
    Process::run('git status');
})->throws(RuntimeException::class, 'without a matching fake');

it('forces every run setting over whatever the shell exports', function (): void {
    $xml = simplexml_load_file(base_path('phpunit.xml'));

    foreach ($xml->php->env as $setting) {
        expect((string) $setting['force'])->toBe('true', (string) $setting['name'])
            ->and($_SERVER[(string) $setting['name']] ?? null)->toBe((string) $setting['value'], (string) $setting['name']);
    }

    expect($xml['bootstrap'].'')->toBe('tests/bootstrap.php')
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:')
        ->and(app()->getCachedConfigPath())->toEndWith('testing-config.php');
});

it('refuses a row that points at a user who does not exist', function (): void {
    CoreSchema::create('payments');

    DB::table('payments')->insert(['user_id' => 999999]);
})->throws(QueryException::class, 'FOREIGN KEY');

it('lets one account hold one open position per token and side', function (): void {
    CoreSchema::create('accounts', 'positions');
    $owner = App\Models\User::factory()->create();
    $account = DB::table('accounts')->insertGetId(['user_id' => $owner->id]);
    $position = ['account_id' => $account, 'exchange_symbol_id' => 1, 'direction' => 'LONG'];

    DB::table('positions')->insert($position + ['status' => 'closed']);
    DB::table('positions')->insert($position + ['status' => 'closed']);
    DB::table('positions')->insert($position + ['status' => 'waping']);

    expect(DB::table('positions')->whereNotNull('is_open')->count())->toBe(1)
        ->and(fn () => DB::table('positions')->insert($position + ['status' => 'active']))->toThrow(QueryException::class);
});

it('keeps the open states in step with the last migration that sets them', function (): void {
    $states = collect(glob(base_path('vendor/kraitebot/core/database/migrations/*.php')))
        ->sort()
        ->map(function (string $path): ?string {
            $up = Illuminate\Support\Str::before((string) file_get_contents($path), 'function down');

            return preg_match('/COLUMN is_open .*?status IN \(([^)]+)\)/s', $up, $found) === 1 ? $found[1] : null;
        })
        ->filter()
        ->last();

    expect(CoreSchema::RAW_COLUMNS['positions']['is_open']['virtualAs'])->toContain("status IN ({$states})");
});

it('differs from the live column defaults only where a test default says so', function (): void {
    foreach (CoreSchema::TEST_DEFAULTS as $table => $defaults) {
        foreach ($defaults as $column => $default) {
            expect(CoreSchema::columns($table))->toHaveKey($column)
                ->and(CoreSchema::columns($table)[$column]['default'] ?? null)->not->toBe($default, "{$table}.{$column}");
        }
    }
});

it('matches the engine host migrations for the columns only that host adds', function (): void {
    $host = Tests\Support\RealSchema::from([
        base_path('vendor/kraitebot/core/database/migrations'),
        base_path('vendor/brunocfalcao/step-dispatcher/database/migrations'),
        database_path('migrations'),
        base_path('../ingestion.kraite.test/database/migrations'),
    ]);

    foreach (CoreSchema::ENGINE_HOST_COLUMNS as $table => $columns) {
        foreach ($columns as $column => $attributes) {
            expect($host->columns[$table] ?? [])->toHaveKey($column);

            foreach ($attributes as $key => $value) {
                expect($host->columns[$table][$column][$key] ?? null)->toBe($value, "{$table}.{$column} {$key}");
            }
        }
    }
})->skip(fn (): bool => ! is_dir(base_path('../ingestion.kraite.test/database/migrations')), 'engine host is not checked out');

it('names every phone route', function (): void {
    $unnamed = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'v1/') && $route->getName() === null)
        ->map(fn ($route): string => implode('|', $route->methods()).' '.$route->uri());

    expect($unnamed->values()->all())->toBe([]);
});

it('builds every engine table through the shared schema', function (): void {
    $allowed = [
        // Stands in for an engine database that predates the triage columns.
        'EngineTriageTest.php' => ['steps'],
    ];
    $real = CoreSchema::real()->columns;
    $byHand = [];

    foreach (Illuminate\Support\Facades\File::allFiles(base_path('tests/Feature')) as $file) {
        preg_match_all("/(?<!Core)Schema::create\('([a-z_]+)'/", $file->getContents(), $found);

        foreach (array_diff($found[1], $allowed[$file->getFilename()] ?? []) as $table) {
            if (isset($real[$table]) && ! Schema::hasTable($table)) {
                $byHand[] = $file->getRelativePathname().': '.$table;
            }
        }
    }

    expect($byHand)->toBe([]);
});
