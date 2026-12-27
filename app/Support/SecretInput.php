<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Form fields that carry a secret and are therefore never flashed back into
 * the session, neither after a validation error nor after an expired form.
 */
final class SecretInput
{
    public const FIELDS = [
        'current_password',
        'password',
        'password_confirmation',
        'api_key',
        'api_secret',
        'passphrase',
        'private_key',
        'secret',
        'token',
    ];
}
