<?php

declare(strict_types=1);

use App\Services\SecretRedaction;

it('keeps the coin name while still masking real tokens', function (string $text, string $expected): void {
    expect(SecretRedaction::text($text))->toBe($expected);
})->with([
    'step arguments' => ['{"token":"BTC","quote":"USDT"}', '{"token":"BTC","quote":"USDT"}'],
    'workbench filter' => ["WHERE token = '1000PEPE'", "WHERE token = '1000PEPE'"],
    'plain sentence' => ['No candles for token: SOL', 'No candles for token: SOL'],
    'mapped coin' => ['binance_token=SHIB', 'binance_token=SHIB'],
    'session token' => ['"token":"a8Fk2LmQ9xZ"', '"token":"[redacted]"'],
    'named token in capitals' => ['access_token=ABC123', 'access_token=[redacted]'],
    'long capital token' => ['token=ABCDEFGHIJKLMNOPQRSTUVWX', 'token=[redacted]'],
    'api key in capitals' => ['api_key=ABC', 'api_key=[redacted]'],
]);
