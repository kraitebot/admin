<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

it('names each service dot and lets the keyboard reach it', function (): void {
    expect(Blade::render('<x-system.service-dots />'))
        ->toContain('tabindex="0"', 'role="img"', ':aria-label="`${u.name}: ${u.state}`"', 'group-focus-visible:block');
});
