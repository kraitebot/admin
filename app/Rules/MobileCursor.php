<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mobile history cursor: the sort date, the row id and the paging direction,
 * exactly as the paginator issues them. Anything else would reach the database
 * as an unreadable comparison value.
 */
final class MobileCursor implements ValidationRule
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly string $dateColumn) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->isValid($value)) {
            $fail('The cursor is invalid.');
        }
    }

    private function isValid(string $value): bool
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        $parameters = $decoded === false ? null : json_decode($decoded, true);

        return is_array($parameters)
            && count($parameters) === 3
            && is_bool($parameters['_pointsToNextItems'] ?? null)
            && $this->isRowId($parameters['id'] ?? null)
            && $this->isDate($parameters[$this->dateColumn] ?? null);
    }

    private function isRowId(mixed $id): bool
    {
        // The round trip through int rejects fractions, signs and overflow.
        return (is_int($id) || is_string($id)) && (string) (int) $id === (string) $id && (int) $id > 0;
    }

    private function isDate(mixed $date): bool
    {
        if (! is_string($date)) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!'.self::DATE_FORMAT, $date);

        return $parsed !== false && $parsed->format(self::DATE_FORMAT) === $date;
    }
}
