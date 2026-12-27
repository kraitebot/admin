<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Masks credential-shaped values in free text before it leaves the request: to
 * an external AI provider or into the application log.
 */
final class SecretRedaction
{
    private const MASK = '[redacted]';

    /** A name that marks the value after it as a credential. */
    private const NAME = '[A-Za-z0-9_\\-]*(?:api[_\\-]?key|apikey|secret|token|passphrase|password|passwd|signature|private[_\\-]?key|authorization|cookie)[A-Za-z0-9_\\-]*';

    public static function text(string $text): string
    {
        $patterns = [
            // Authorization schemes: "Bearer abc", "Basic abc".
            '/\\b(Bearer|Basic)\\s+[A-Za-z0-9._~+\\/=\\-]+/i' => '$1 '.self::MASK,
            // Credentials inside a URL: scheme://user:password@host.
            '#([a-z][a-z0-9+.\\-]*://)[^/\\s:@"\']+:[^/\\s@"\']+@#i' => '$1'.self::MASK.'@',
            // Quoted values: "api_key": "abc", 'secret' => 'abc'.
            '/((?:'.self::NAME.')\\\\?["\']?\\s*(?:=>|=|:)\\s*)(\\\\?["\'])(?:(?!\\2).)*(\\2)/i' => '$1$2'.self::MASK.'$3',
            // Bare values: signature=abc, X-API-KEY: abc.
            '/((?:'.self::NAME.')\\s*(?:=>|=|:)\\s*)(?!\\[redacted\\]|Bearer\\b|Basic\\b|["\'\\\\])[^\\s&,;)}\\]]+/i' => '$1'.self::MASK,
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace_callback(
                $pattern,
                static fn (array $found): string => self::namesCoin($found[0])
                    ? $found[0]
                    : preg_replace($pattern, $replacement, $found[0]) ?? self::MASK,
                $text,
            );

            // A pattern that cannot run sends nothing rather than the raw text.
            if ($text === null) {
                return self::MASK;
            }
        }

        return $text;
    }

    /**
     * "token" is also what a coin is called here (token = 'BTC'). A short value
     * in capitals is a ticker; a real token is longer or mixes case.
     */
    private static function namesCoin(string $assignment): bool
    {
        return preg_match('/\A(?:(?i:binance_)?(?i:token))\\\\?["\']?\s*(?:=>|=|:)\s*\\\\?["\']?[A-Z0-9]{1,15}\\\\?["\']?\z/', $assignment) === 1;
    }
}
