<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\PasswordStrength;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class StrongPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! PasswordStrength::passes($value)) {
            $fail('Make the password stronger — mix upper/lowercase, numbers and symbols.');
        }
    }
}
