<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the real migrations build, read without a database server. The engine's
 * migrations use MySQL-only SQL, so they cannot run on SQLite. Each one is run
 * with queries switched off and a stand-in schema builder that writes down the
 * columns, unique keys and foreign keys it is asked for.
 */
final class RealSchema
{
    /** @var array<string, self> */
    private static array $read = [];

    /** @var array<string, array<string, array<string, mixed>>> table => column => attributes */
    public array $columns = [];

    /** @var array<string, array<string, list<string>>> table => index => columns */
    public array $uniques = [];

    /** @var array<string, array<string, array{references: string, on: string, onDelete: ?string}>> */
    public array $foreignKeys = [];

    /** @param  list<string>  $directories */
    public static function from(array $directories): self
    {
        return self::$read[implode('|', $directories)] ??= self::read($directories);
    }

    /** @param  list<string>  $directories */
    private static function read(array $directories): self
    {
        $schema = new self;
        $files = [];

        foreach ($directories as $directory) {
            foreach (glob($directory.'/*.php') ?: [] as $file) {
                $files[basename($file).'|'.$file] = $file;
            }
        }

        ksort($files);

        $original = Schema::getFacadeRoot();
        Schema::swap($schema);

        try {
            DB::connection()->pretend(function () use ($files): void {
                foreach ($files as $file) {
                    (require $file)->up();
                }
            });
        } finally {
            Schema::swap($original);
        }

        return $schema;
    }

    public function create(string $table, Closure $build): void
    {
        $this->columns[$table] = [];
        $this->table($table, $build);
    }

    public function table(string $table, Closure $build): void
    {
        $blueprint = new Blueprint(DB::connection(), $table);
        $build($blueprint);

        foreach ($blueprint->getColumns() as $column) {
            $this->columns[$table][$column->name] = $column->getAttributes();

            if ($column->unique) {
                $this->uniques[$table][$table.'_'.$column->name.'_unique'] = [$column->name];
            }
        }

        foreach ($blueprint->getCommands() as $command) {
            $this->apply($table, $command->getAttributes());
        }
    }

    /** @param  array<string, mixed>  $command */
    private function apply(string $table, array $command): void
    {
        match ($command['name']) {
            'dropColumn' => $this->forget($table, $command['columns']),
            'renameColumn' => $this->renameColumn($table, $command['from'], $command['to']),
            'unique' => $this->uniques[$table][$command['index']] = $command['columns'],
            'dropUnique' => $this->forgetIndex($table, $command['index']),
            'foreign' => $this->foreignKeys[$table][$command['columns'][0]] = [
                'references' => ((array) $command['references'])[0],
                'on' => $command['on'],
                'onDelete' => $command['onDelete'] ?? null,
            ],
            default => null,
        };
    }

    /** @param  list<string>  $columns */
    private function forget(string $table, array $columns): void
    {
        foreach ($columns as $column) {
            unset($this->columns[$table][$column], $this->foreignKeys[$table][$column]);
        }

        foreach ($this->uniques[$table] ?? [] as $index => $indexed) {
            if (array_intersect($indexed, $columns) !== []) {
                unset($this->uniques[$table][$index]);
            }
        }
    }

    private function forgetIndex(string $table, mixed $index): void
    {
        unset($this->uniques[$table][is_array($index) ? $table.'_'.implode('_', $index).'_unique' : $index]);
    }

    private function renameColumn(string $table, string $from, string $to): void
    {
        $this->columns[$table][$to] = array_replace($this->columns[$table][$from] ?? [], ['name' => $to]);
        unset($this->columns[$table][$from]);
    }

    public function rename(string $from, string $to): void
    {
        $this->columns[$to] = $this->columns[$from] ?? [];
        $this->uniques[$to] = $this->uniques[$from] ?? [];
        $this->foreignKeys[$to] = $this->foreignKeys[$from] ?? [];
        $this->drop($from);
    }

    public function drop(string $table): void
    {
        unset($this->columns[$table], $this->uniques[$table], $this->foreignKeys[$table]);
    }

    public function dropIfExists(string $table): void
    {
        $this->drop($table);
    }

    public function hasTable(string $table): bool
    {
        return isset($this->columns[$table]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return isset($this->columns[$table][$column]);
    }

    /** @param  list<string>  $columns */
    public function hasColumns(string $table, array $columns): bool
    {
        return array_diff($columns, $this->getColumnListing($table)) === [];
    }

    /** @return list<string> */
    public function getColumnListing(string $table): array
    {
        return array_keys($this->columns[$table] ?? []);
    }

    public function hasIndex(string $table, mixed $index): bool
    {
        return isset($this->uniques[$table][is_string($index) ? $index : '']);
    }

    /** @return list<array<string, mixed>> */
    public function getIndexes(string $table): array
    {
        return [];
    }

    /** @return list<array<string, mixed>> */
    public function getForeignKeys(string $table): array
    {
        return [];
    }

    /** @return list<array{name: string}> */
    public function getTables(): array
    {
        return array_map(static fn (string $table): array => ['name' => $table], array_keys($this->columns));
    }

    public function disableForeignKeyConstraints(): void {}

    public function enableForeignKeyConstraints(): void {}

    public function defaultStringLength(int $length): void {}
}
