<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\CoreSchema;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** No test reaches a real service or starts a real program by forgetting a fake. */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Process::fake([]);
        Process::preventStrayProcesses();
    }

    /**
     * Admin shares its DB with the kraite ecosystem; schema is owned by
     * kraitebot/core. Limit the test migrate path to admin's own scaffold
     * migrations so the in-memory SQLite suite doesn't try to run core's
     * `create_martingalian_complete_schema` migration — that migration
     * uses MySQL-only prefix-index syntax (`position_side(8)`) that
     * SQLite can't parse.
     */
    protected function migrateFreshUsing()
    {
        return [
            '--path' => 'database/migrations',
            '--realpath' => false,
            '--drop-views' => $this->shouldDropViews(),
            '--drop-types' => $this->shouldDropTypes(),
        ];
    }

    /**
     * Builds the engine-owned tables nearly every request touches: the users
     * columns, the `kraite` settings row, the audit and notification tables
     * and the sign-in tokens. A test that needs more asks CoreSchema.
     */
    protected function afterRefreshingDatabase(): void
    {
        CoreSchema::extend('users');
        CoreSchema::create('kraite', 'model_logs', 'notifications', 'notification_logs', 'app_push_devices', 'personal_access_tokens');

        // Core's notification and configuration paths read the settings row.
        DB::table('kraite')->insertOrIgnore([
            'id' => 1,
            'notifications_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notifications')->insertOrIgnore([
            'canonical' => 'password_reset',
            'title' => 'Password Reset',
            'is_active' => true,
            'cache_duration' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
