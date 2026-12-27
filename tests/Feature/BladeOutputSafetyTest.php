<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

it('escapes form help text before rendering it into the page', function (): void {
    $html = Blade::render(
        '<x-form.field label="Risk" :help="$help"><input></x-form.field>',
        ['help' => '<img src=x onerror="window.compromised=true">'],
    );

    expect($html)
        ->not->toContain('<img')
        ->toContain('&lt;img');
});

it('escapes every text a form field prints', function (string $prop): void {
    $html = Blade::render(
        '<x-form.field :label="$label" :for="$for" :error="$error"><input></x-form.field>',
        array_replace(['label' => 'Risk', 'for' => 'risk', 'error' => null], [$prop => '"><img src=x>']),
    );

    expect($html)->not->toContain('<img')->toContain('&lt;img');
})->with(['label', 'for', 'error']);

/**
 * @return array<string, string> view path => source without Blade comments
 */
function bladeViewSources(): array
{
    $sources = [];

    foreach (File::allFiles(resource_path('views')) as $file) {
        if (str_ends_with($file->getFilename(), '.blade.php')) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            $sources[$path] = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());
        }
    }

    return $sources;
}

/** Every place a view writes HTML without escaping has been read and listed here. */
it('writes unescaped HTML only in reviewed places', function (): void {
    $found = [];

    foreach (bladeViewSources() as $path => $source) {
        preg_match_all('/\{!!\s*(.*?)\s*!!\}|x-html="([^"]*)"/s', $source, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $found[] = $path.': '.($match[2] ?? $match[1]);
        }
    }

    // Both go through the help store's markdown renderer, which escapes first.
    expect($found)->toEqualCanonicalizing([
        'components/ui/help-modal.blade.php: $store.help.renderMd($store.help.body)',
        'system/backtesting.blade.php: $store.help.renderMd(ai.text)',
    ]);
});

it('has no Blade directive glued to the word before it', function (): void {
    $glued = '/[A-Za-z0-9]@(if|endif|else|elseif|foreach|endforeach|forelse|empty|endforelse|isset|endisset|unless|endunless|auth|endauth|guest|endguest|can|cannot)\b/';

    expect(preg_match($glued, 'Active@endif'))->toBe(1);

    foreach (bladeViewSources() as $path => $source) {
        expect(preg_match($glued, $source))->toBe(0, $path);
    }
});
