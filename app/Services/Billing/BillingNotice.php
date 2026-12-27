<?php

declare(strict_types=1);

namespace App\Services\Billing;

/** The message a billing action sends back to the trader. */
final readonly class BillingNotice
{
    private function __construct(public string $key, public string $message) {}

    public static function status(string $message): self
    {
        return new self('status', $message);
    }

    public static function error(string $message): self
    {
        return new self('error', $message);
    }
}
