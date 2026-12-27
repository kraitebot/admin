<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The one place that builds the tables this app shares with the engine. Columns,
 * defaults, unique keys and the foreign keys that change behaviour come from the
 * real migrations (see RealSchema), so a test cannot rely on a column the live
 * database does not have.
 *
 * A column the live database requires, with no default, accepts null here: a
 * fixture names only what its test is about.
 */
final class CoreSchema
{
    /**
     * Columns added by the engine host's own migrations, which are not part of
     * a package and are not checked out in CI. PlatformSchemaTest compares
     * them with that host's migrations when it sits next to this repository.
     */
    public const ENGINE_HOST_COLUMNS = [
        'users' => [
            'uuid' => ['type' => 'char', 'length' => 36],
            'status' => ['type' => 'string', 'length' => 16, 'default' => 'pending'],
            'avatar' => ['type' => 'string', 'length' => 2048],
        ],
        'kraite' => ['in_private_beta' => ['type' => 'boolean', 'default' => false]],
        'accounts' => ['bitget_account_mode' => ['type' => 'string', 'length' => 16]],
        'exchange_symbols' => ['backtesting_review_status' => ['type' => 'string', 'length' => 32]],
    ];

    /** Defaults that differ from the live database on purpose. */
    public const TEST_DEFAULTS = [
        // A factory user can sign in, be notified and use a handoff link.
        'users' => ['is_active' => true, 'status' => 'active'],
        // An account fixture belongs to the first exchange unless it says otherwise.
        'accounts' => ['api_system_id' => 1, 'trade_configuration_id' => 1],
    ];

    /**
     * Columns a migration adds with raw MySQL, which RealSchema cannot read.
     * PlatformSchemaTest compares the states with the migration that sets them.
     */
    public const RAW_COLUMNS = [
        'positions' => [
            'is_open' => [
                'type' => 'tinyInteger',
                'virtualAs' => "CASE WHEN status IN ('new','opening','active','syncing','waping','closing','cancelling') THEN 1 ELSE NULL END",
            ],
        ],
    ];

    private const RAW_UNIQUES = [
        'positions' => ['ux_positions_open_slot' => ['account_id', 'exchange_symbol_id', 'direction', 'is_open']],
    ];

    private const ENFORCED_PARENTS = ['users', 'accounts', 'payments'];

    public static function real(): RealSchema
    {
        return RealSchema::from([
            base_path('vendor/kraitebot/core/database/migrations'),
            base_path('vendor/brunocfalcao/step-dispatcher/database/migrations'),
            database_path('migrations'),
        ]);
    }

    /** Builds each table that does not exist yet, with all of its live columns. */
    public static function create(string ...$tables): void
    {
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                continue;
            }

            $columns = self::columns($table);
            $foreignKeys = self::enforcedForeignKeys($table);
            self::create(...array_values(array_diff(array_column($foreignKeys, 'on'), [$table])));

            Schema::create($table, function (Blueprint $blueprint) use ($table, $columns, $foreignKeys): void {
                foreach ($columns as $name => $attributes) {
                    self::add($blueprint, $table, $name, $attributes);
                }

                foreach (array_replace(self::real()->uniques[$table] ?? [], self::RAW_UNIQUES[$table] ?? []) as $index => $indexed) {
                    $blueprint->unique($indexed, $index);
                }

                foreach ($foreignKeys as $column => $key) {
                    $foreign = $blueprint->foreign($column)->references($key['references'])->on($key['on']);

                    if ($key['onDelete'] !== null) {
                        $foreign->onDelete($key['onDelete']);
                    }
                }
            });
        }
    }

    /** Adds the live columns a table of this app's own migrations lacks. */
    public static function extend(string $table): void
    {
        $missing = array_diff_key(self::columns($table), array_flip(Schema::getColumnListing($table)));

        if ($missing === []) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table, $missing): void {
            foreach ($missing as $name => $attributes) {
                self::add($blueprint, $table, $name, $attributes);
            }

            foreach (self::real()->uniques[$table] ?? [] as $index => $indexed) {
                if (array_diff($indexed, array_keys($missing)) === []) {
                    $blueprint->unique($indexed, $index);
                }
            }
        });
    }

    /** @return array<string, array<string, mixed>> */
    public static function columns(string $table): array
    {
        $columns = array_replace(
            self::real()->columns[$table] ?? [],
            self::ENGINE_HOST_COLUMNS[$table] ?? [],
            self::RAW_COLUMNS[$table] ?? [],
        );

        if ($columns === []) {
            throw new InvalidArgumentException("No migration builds a table called {$table}.");
        }

        return $columns;
    }

    /** @return array<string, array{references: string, on: string, onDelete: ?string}> */
    private static function enforcedForeignKeys(string $table): array
    {
        return array_filter(
            self::real()->foreignKeys[$table] ?? [],
            static fn (array $key): bool => in_array($key['on'], self::ENFORCED_PARENTS, true),
        );
    }

    /** @param  array<string, mixed>  $attributes */
    private static function add(Blueprint $blueprint, string $table, string $name, array $attributes): void
    {
        // Computed by the database from MySQL expressions that SQLite cannot run.
        if ((isset($attributes['virtualAs']) || isset($attributes['storedAs'])) && ! isset(self::RAW_COLUMNS[$table][$name])) {
            return;
        }

        $type = $attributes['type'];
        $attributes = array_diff_key($attributes, array_flip(['type', 'name', 'change', 'after', 'first', 'unique', 'index', 'comment', 'charset', 'collation']));

        if (isset(self::TEST_DEFAULTS[$table][$name])) {
            $attributes['default'] = self::TEST_DEFAULTS[$table][$name];
        }

        if (! ($attributes['autoIncrement'] ?? false) && ! isset($attributes['default']) && ! ($attributes['useCurrent'] ?? false) && ! isset($attributes['virtualAs'])) {
            $attributes['nullable'] = true;
        }

        $blueprint->addColumn($type, $name, $attributes);
    }
}
