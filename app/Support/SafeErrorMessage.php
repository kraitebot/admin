<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SecretRedaction;
use Error;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PDOException;
use Throwable;

/**
 * What a caught exception may say to the browser. Messages written for the
 * operator pass; SQL, class names, server paths and credentials do not. The
 * full detail belongs in the application log.
 */
final class SafeErrorMessage
{
    private const GENERIC = 'Something went wrong. The details are in the application log.';

    public static function from(Throwable $e): string
    {
        return match (true) {
            // QueryException is a PDOException.
            $e instanceof PDOException => 'The database could not complete the request. The details are in the application log.',
            $e instanceof ModelNotFoundException => 'That record no longer exists.',
            $e instanceof Error => self::GENERIC,
            default => self::text($e->getMessage()),
        };
    }

    public static function text(string $message): string
    {
        // Addresses survive; absolute server paths (Windows or Unix) do not.
        $message = preg_replace(
            ['#\b[A-Za-z]:[\\\\/][^\s"\']*#', '#(?<![A-Za-z0-9:/.])/(?:[\w.\-]+/)+[\w.\-]*#'],
            '[path]',
            SecretRedaction::text($message),
        );

        return $message === null || trim($message) === '' ? self::GENERIC : $message;
    }
}
