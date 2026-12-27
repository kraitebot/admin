<?php

declare(strict_types=1);

namespace App\Services\Billing;

use stdClass;

/**
 * Checks the HMAC-SHA512 of a NOWPayments notification.
 *
 * The gateway signs the JSON text its JavaScript service produces from the
 * key-sorted body. PHP encodes non-ASCII text, small numbers and empty
 * objects differently, so that text is rebuilt with JavaScript rules. The
 * PHP recipe from the gateway's own documentation is accepted too.
 */
final class NowPaymentsSignature
{
    private const STRING_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const MAX_SAFE_INTEGER = 9007199254740991;

    public function matches(string $body, stdClass $payload, string $signature, string $secret): bool
    {
        $signature = strtolower($signature);

        foreach ([$this->javaScriptJson($payload), $this->phpJson($body)] as $signedText) {
            if ($signedText !== null && hash_equals(hash_hmac('sha512', $signedText, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function phpJson(string $body): ?string
    {
        $data = json_decode($body, associative: true);

        if (! is_array($data)) {
            return null;
        }

        $this->ksortRecursive($data);
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);

        return $json === false ? null : $json;
    }

    /** @param array<mixed> $data */
    private function ksortRecursive(array &$data): void
    {
        ksort($data);

        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
    }

    private function javaScriptJson(mixed $value): string
    {
        if ($value instanceof stdClass) {
            return $this->javaScriptObject(get_object_vars($value));
        }

        if (is_array($value)) {
            return '['.implode(',', array_map($this->javaScriptJson(...), $value)).']';
        }

        if (is_float($value) || (is_int($value) && abs($value) > self::MAX_SAFE_INTEGER)) {
            return $this->javaScriptNumber((float) $value);
        }

        return (string) json_encode($value, self::STRING_FLAGS);
    }

    /** @param array<array-key, mixed> $properties */
    private function javaScriptObject(array $properties): string
    {
        // JavaScript lists whole-number keys first, in numeric order.
        uksort($properties, static function (int|string $a, int|string $b): int {
            $aIsIndex = is_int($a) && $a >= 0;
            $bIsIndex = is_int($b) && $b >= 0;

            if ($aIsIndex && $bIsIndex) {
                return $a <=> $b;
            }

            if ($aIsIndex !== $bIsIndex) {
                return $aIsIndex ? -1 : 1;
            }

            return strcmp((string) $a, (string) $b);
        });

        $members = [];

        foreach ($properties as $key => $value) {
            $members[] = json_encode((string) $key, self::STRING_FLAGS).':'.$this->javaScriptJson($value);
        }

        return '{'.implode(',', $members).'}';
    }

    /** Format a number as JavaScript's JSON.stringify does. */
    private function javaScriptNumber(float $number): string
    {
        if (! is_finite($number)) {
            return 'null';
        }

        if ($number === 0.0) {
            return '0';
        }

        preg_match('/^(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/i', (string) json_encode(abs($number)), $parts);

        $all = $parts[1].($parts[2] ?? '');
        $leading = strlen($all) - strlen(ltrim($all, '0'));
        $digits = rtrim(ltrim($all, '0'), '0');
        $length = strlen($digits);
        $point = strlen($parts[1]) + (int) ($parts[3] ?? 0) - $leading;

        $text = match (true) {
            $length <= $point && $point <= 21 => $digits.str_repeat('0', $point - $length),
            $point > 0 && $point <= 21 => substr($digits, 0, $point).'.'.substr($digits, $point),
            $point > -6 && $point <= 0 => '0.'.str_repeat('0', -$point).$digits,
            default => $digits[0]
                .($length > 1 ? '.'.substr($digits, 1) : '')
                .'e'.($point > 0 ? '+' : '-').abs($point - 1),
        };

        return ($number < 0 ? '-' : '').$text;
    }
}
