<?php

declare(strict_types=1);

it('left-aligns every value column under its header and centres the row action', function (): void {
    $view = file_get_contents(resource_path('views/accounts/positions.blade.php'));
    $header = file_get_contents(resource_path('views/partials/sort-th.blade.php'));
    $detail = file_get_contents(resource_path('views/partials/position-detail.blade.php'));

    expect($view)
        ->toContain("\$tdNum = 'py-[12px] px-3 border-b border-line-soft whitespace-nowrap tabular-nums font-mono text-[12.5px] text-left';")
        ->toContain("\$tdNumClosed = 'py-[11px] px-3 border-b border-line-soft whitespace-nowrap tabular-nums font-mono text-[12.5px] text-left';")
        ->toContain('<td class="py-[12px] px-3 border-b border-line-soft text-left">@include')
        ->toContain('<td class="py-[12px] pr-5 pl-1 border-b border-line-soft text-center">')
        ->toContain('<td class="py-[11px] pr-5 pl-1 border-b border-line-soft text-center">')
        ->toContain('class="align-middle cursor-pointer')
        ->not->toContain('text-right');

    expect($header)->toContain('text-left first:pl-5')->toContain('justify-start')->not->toContain('text-center');
    expect($detail)
        ->toContain("\$oc = 'py-[9px] px-2.5 border-b border-line-soft text-left")
        ->toContain('<tr class="align-middle"');
});

it('lets the trader search closed positions by market and keeps the pager honest', function (): void {
    $view = file_get_contents(resource_path('views/accounts/positions.blade.php'));
    $history = explode('{{-- Section separator between open and history --}}', $view, 2)[1];

    expect($history)
        ->toContain('aria-label="Search closed positions"')
        ->toContain('placeholder="Search positions…"')
        ->toContain('x-model="query"')
        ->toContain('@keydown.escape="clearQuery()"')
        // Icon, field and clear button share one flex row so they sit on the
        // same centre line — absolute positioning had the icon riding low.
        ->toContain('inline-flex items-center gap-2 bg-surface border border-line rounded-control px-[10px]')
        ->toContain('focus-within:border-accent');

    // An empty result says so instead of showing a bare pager.
    expect($view)->toContain('No closed position matches that.');
});

it('left-aligns the billing history and fleet uptime columns', function (): void {
    $billing = file_get_contents(resource_path('views/billing.blade.php'));
    $fleet = file_get_contents(resource_path('views/system/dashboard.blade.php'));
    $history = Illuminate\Support\Str::betweenFirst($billing, 'x-for="(m, i) in ledgerRows()"', '</tbody>');

    expect($history)->toContain('align-middle')->not->toContain('text-right')
        ->and($billing)->toContain('text-left">Amount</th>')->toContain('text-left">Balance</th>')
        ->and($fleet)->toContain('<span class="max-[1024px]:hidden">Uptime</span>')
        ->toContain('<div class="flex flex-col items-start leading-tight max-[1024px]:hidden">');
});
