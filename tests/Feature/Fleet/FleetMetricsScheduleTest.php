<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('does not own the production fleet heartbeat cadence', function (): void {
    $scheduled = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

    expect($scheduled->filter(fn (string $command): bool => str_contains($command, 'kraite:fleet-report'))->all())->toBe([]);
});
