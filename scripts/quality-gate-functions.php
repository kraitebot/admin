<?php

declare(strict_types=1);

/**
 * Runs one tool and collects what it prints. The error stream goes to a file:
 * two pipes read one after the other stall when the second one fills up.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>|null  $environment
 * @return array{int, string, string}
 */
function runQualityTool(array $arguments, ?array $environment = null): array
{
    $errorStream = tmpfile();

    if ($errorStream === false) {
        throw new RuntimeException('Could not create a file for the quality tool errors.');
    }

    $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => $errorStream], $pipes, dirname(__DIR__), $environment);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start '.implode(' ', $arguments));
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);

    rewind($errorStream);
    $errors = stream_get_contents($errorStream);
    fclose($errorStream);

    if ($output === false || $errors === false) {
        throw new RuntimeException('Could not read quality tool output.');
    }

    return [$exitCode, $output, $errors];
}

/**
 * The files in vendor/bin are PHP scripts, which Windows cannot start by path.
 *
 * @return array{string, string}
 */
function qualityVendorTool(string $tool): array
{
    return [PHP_BINARY, dirname(__DIR__).DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.$tool];
}

/** Baselines store forward slashes; tools report the separator of the system. */
function qualityPath(string $path): string
{
    return str_replace('\\', '/', $path);
}

function phpmdViolations(array $report): array
{
    $violations = [];

    foreach ($report['files'] ?? [] as $file) {
        foreach ($file['violations'] as $violation) {
            $violations[] = [qualityPath($file['relativePath']), $violation];
        }
    }

    return $violations;
}
