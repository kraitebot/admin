<?php

declare(strict_types=1);

use Illuminate\Support\Str;

require_once __DIR__.'/../../scripts/quality-gate-functions.php';
require_once __DIR__.'/../../scripts/pest-tia-command.php';

it('offers the quality gate under the command that the pipeline and the project guide call', function (): void {
    $composer = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['scripts']['quality:php'])->toBe('@php scripts/php-quality-gate.php')
        ->and($composer['scripts-descriptions'])->toHaveKey('quality:php')
        ->and(file_get_contents(base_path('.github/workflows/ci.yml')))->toContain('composer quality:php');
});

it('collects a tool that fills the error stream before it writes its report', function (): void {
    [$exit, $output, $errors] = runQualityTool([
        PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("e", 1000000)); echo "report";',
    ]);

    expect($exit)->toBe(0)
        ->and($output)->toBe('report')
        ->and(strlen($errors))->toBe(1000000);
});

it('runs the PHP tools through the PHP binary, which Windows needs', function (): void {
    [$binary, $script] = qualityVendorTool('phpstan');

    expect($binary)->toBe(PHP_BINARY)
        ->and(realpath($script))->toBe(realpath(base_path('vendor/bin/phpstan')));
});

it('compares report paths in one form on every system', function (): void {
    $report = ['files' => [['relativePath' => 'app\\Services\\Thing.php', 'violations' => [['beginLine' => 1]]]]];

    expect(phpmdViolations($report))->toBe([['app/Services/Thing.php', ['beginLine' => 1]]])
        ->and(qualityPath('tests\\Feature\\ATest.php'))->toBe('tests/Feature/ATest.php');
});

it('builds the incremental test command for each environment', function (): void {
    expect(pestTiaCommand(ci: true, herdCoverage: true, coverageDriver: true, arguments: ['--compact']))
        ->toBe([[PHP_BINARY, './vendor/bin/pest', '--no-tia', '--compact'], []])
        ->and(pestTiaCommand(ci: false, herdCoverage: true, coverageDriver: false, arguments: [], windows: true))
        ->toBe([['cmd', '/c', 'herd', 'coverage', '-d', 'memory_limit=512M', './vendor/bin/pest', '--tia', '--locally'], []])
        ->and(pestTiaCommand(ci: false, herdCoverage: false, coverageDriver: true, arguments: ['--fresh']))
        ->toBe([[PHP_BINARY, '-d', 'memory_limit=512M', './vendor/bin/pest', '--tia', '--locally', '--fresh'], ['XDEBUG_MODE' => 'coverage']])
        ->and(pestTiaCommand(ci: false, herdCoverage: false, coverageDriver: false, arguments: []))
        ->toBeNull();
});

it('calls only scripts that exist from composer and the browser test runner', function (): void {
    $composer = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['scripts']['test:tia'])->toBe('@php scripts/run-pest-tia.php --filtered --compact')
        ->and($composer['scripts']['test:tia:fresh'])->toBe('@php scripts/run-pest-tia.php --fresh --compact')
        ->and(file_get_contents(base_path('playwright.config.js')))->toContain('bash scripts/prepare-e2e.sh');
});

it('names only classes that exist in the browser test fixtures', function (string $fixture): void {
    preg_match_all('/^use ([A-Za-z0-9_\\\\]+);/m', file_get_contents(base_path("tests/e2e/fixtures/{$fixture}.php")), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_filter($matches[1], fn (string $class): bool => ! class_exists($class))))->toBe([]);
})->with(['registration-user', 'rail-user']);

it('declares strict types in every application file', function (): void {
    $loose = collect(Illuminate\Support\Facades\File::allFiles(base_path('app')))
        ->reject(fn (SplFileInfo $file): bool => str_contains(file_get_contents($file->getPathname()), 'declare(strict_types=1);'))
        ->map->getRelativePathname()
        ->values()
        ->all();

    expect($loose)->toBe([]);
});

it('signs the menu browser test in as an active user', function (): void {
    expect(Str::contains(file_get_contents(base_path('tests/e2e/fixtures/rail-user.php')), "'status' => 'active'"))->toBeTrue();
});

it('pins the pipeline packages to the locked versions and clones nothing else', function (): void {
    $workflow = file_get_contents(base_path('.github/workflows/ci.yml'));

    expect($workflow)
        ->not->toContain('hub-ui')
        ->not->toContain('zepto')
        ->not->toContain('rm -f composer.lock')
        ->toContain('composer.lock');

    preg_match_all('/^\s+checkout_locked (\S+) (\S+)$/m', $workflow, $clones);
    $lock = json_decode(file_get_contents(base_path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);
    $pathPackages = collect([...$lock['packages'], ...$lock['packages-dev']])
        ->filter(fn (array $package): bool => ($package['dist']['type'] ?? null) === 'path')
        ->pluck('name')
        ->sort()
        ->values()
        ->all();

    expect(collect($clones[1])->sort()->values()->all())->toBe($pathPackages);
});
