<?php

declare(strict_types=1);

use App\Services\ProjectionsPresenter;

it('rounds exact decimal strings without float drift or a signed zero', function (string $value, int $precision, string $expected): void {
    expect(ProjectionsPresenter::rounded($value, $precision))->toBe($expected);
})->with([
    'tiny loss' => ['-0.00004000', 4, '0.0000'],
    'tiny gain' => ['0.00004000', 4, '0.0000'],
    'midpoint rate' => ['0.01000050', 6, '0.010001'],
    'long midpoint' => ['90071992547.40985000', 4, '90071992547.4099'],
    'real loss' => ['-12.50000000', 4, '-12.5000'],
    'whole number' => ['5', 4, '5.0000'],
]);

it('keeps a missing value missing', function (): void {
    expect(ProjectionsPresenter::rounded(null, 4))->toBeNull();
});
