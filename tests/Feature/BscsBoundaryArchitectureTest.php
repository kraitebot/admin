<?php

declare(strict_types=1);

it('keeps every admin BSCS consumer behind the unified facade', function (): void {
    $appRoot = realpath(app_path());

    expect($appRoot)->not->toBeFalse();

    // Matches the class by name, however it is imported or qualified.
    $forbidden = '/\b(DirectionalBookRisk|CrowdingMultiplier|FragileMarginMultiplier|RegimeCountMultiplier|RegimeLeverageMultiplier)\b|\bBscsState::current\s*\(/';
    $violations = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appRoot));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = file_get_contents($file->getPathname());
        if ($source === false) {
            continue;
        }

        if (preg_match($forbidden, $source, $match) !== 0) {
            $violations[] = str_replace($appRoot.DIRECTORY_SEPARATOR, '', $file->getPathname()).': '.($match[0] ?? 'unreadable');
        }
    }

    expect($violations)->toBe([]);
});
