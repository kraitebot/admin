<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('leaves an existing passkeys table alone when its migration runs again', function (): void {
    $migration = require __DIR__.'/../../database/migrations/2026_07_20_213021_create_passkeys_table.php';

    expect(Schema::hasTable('passkeys'))->toBeTrue();

    $migration->up();

    expect(Schema::hasColumns('passkeys', ['user_id', 'credential_id', 'credential']))->toBeTrue();
});
