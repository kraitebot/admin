<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

/** @return DOMXPath over a rendered piece of a page */
function platformDom(string $blade, array $data = []): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML(Blade::render($blade, $data), LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
}

it('announces the help dialog, names it and keeps focus inside it', function (): void {
    $dom = platformDom('<x-ui.help-modal/>');
    $dialog = $dom->query('//*[@role="dialog"]')->item(0);

    expect($dialog)->not->toBeNull()
        ->and($dialog->getAttribute('aria-modal'))->toBe('true')
        ->and($dialog->getAttribute('x-trap'))->toBe('$store.help.open')
        ->and($dom->query('//*[@id="'.$dialog->getAttribute('aria-labelledby').'"]')->length)->toBe(1)
        ->and($dom->query('//button[@aria-label="Close"]')->length)->toBe(1);
});

it('lets a keyboard sort a table and says which way it is sorted', function (): void {
    $dom = platformDom("<table><tr>@include('partials.sort-th', ['id' => 'sym', 'label' => 'Market'])</tr></table>");

    expect($dom->query('//th/button[@type="button"]')->length)->toBe(1)
        ->and($dom->query('//th')->item(0)->getAttribute(':aria-sort'))->toContain("'ascending'");
});

it('gives a switch the name it is given', function (): void {
    $dom = platformDom('<x-form.toggle model="on" label="Trading enabled"/>');

    expect($dom->query('//*[@role="switch"]')->item(0)->getAttribute('aria-label'))->toBe('Trading enabled');
});

it('lets the arrow keys move through a dropdown and keeps its label link', function (): void {
    $dom = platformDom('<x-form.select id="profit" model="cfg.pt" :options="[1, 2]"/>');

    expect($dom->query('//button[@id="profit"]')->length)->toBe(1)
        ->and(Blade::render('<x-form.select model="cfg.pt" :options="[1, 2]"/>'))
        ->toContain('@keydown.down.prevent="move(1)"')
        ->toContain('@keydown.up.prevent="move(-1)"');
});
