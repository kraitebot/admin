<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * A real software authenticator: registration and sign-in run through the
 * WebAuthn validators with nothing mocked.
 */
beforeEach(function (): void {
    if (! Schema::hasTable('personal_access_tokens')) {
    }
});

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Just enough CBOR for an attestation: integers, strings and maps. */
function cborHead(int $major, int $length): string
{
    return match (true) {
        $length < 24 => chr(($major << 5) | $length),
        $length < 256 => chr(($major << 5) | 24).chr($length),
        default => chr(($major << 5) | 25).pack('n', $length),
    };
}

function cborInt(int $value): string
{
    return $value >= 0 ? cborHead(0, $value) : cborHead(1, -1 - $value);
}

function cborBytes(string $value): string
{
    return cborHead(2, strlen($value)).$value;
}

function cborText(string $value): string
{
    return cborHead(3, strlen($value)).$value;
}

/** @return array{key: OpenSSLAsymmetricKey, x: string, y: string} */
function authenticatorKey(): array
{
    $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];

    // Windows builds look for a configuration file that may not exist.
    $config = tempnam(sys_get_temp_dir(), 'ssl');
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
    $key = openssl_pkey_new($options + ['config' => $config]);
    unlink($config);

    $ec = openssl_pkey_get_details($key)['ec'];

    return [
        'key' => $key,
        'x' => str_pad($ec['x'], 32, "\0", STR_PAD_LEFT),
        'y' => str_pad($ec['y'], 32, "\0", STR_PAD_LEFT),
    ];
}

function clientData(string $type, string $challenge): string
{
    return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => 'https://'.config('domains.api')], JSON_UNESCAPED_SLASHES);
}

it('registers a passkey and signs in with it, refusing a forged signature', function (): void {
    $user = User::factory()->create(['is_admin' => false]);
    $authenticator = authenticatorKey();
    $credentialId = random_bytes(32);
    $rpIdHash = hash('sha256', (string) config('domains.api'), binary: true);
    $url = fn (string $path): string => 'https://'.config('domains.api').$path;

    Sanctum::actingAs($user, ['dashboard:read', 'accounts:write']);
    $registration = $this->getJson($url('/v1/passkeys/register/options'))->assertOk()->json();

    $coseKey = cborHead(5, 5)
        .cborInt(1).cborInt(2)
        .cborInt(3).cborInt(-7)
        .cborInt(-1).cborInt(1)
        .cborInt(-2).cborBytes($authenticator['x'])
        .cborInt(-3).cborBytes($authenticator['y']);
    $attested = str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.$coseKey;
    $authData = $rpIdHash.chr(0x45).pack('N', 0).$attested;
    $attestation = cborHead(5, 3)
        .cborText('fmt').cborText('none')
        .cborText('attStmt').cborHead(5, 0)
        .cborText('authData').cborBytes($authData);

    $this->postJson($url('/v1/passkeys'), [
        'name' => 'Real key',
        'challenge_id' => $registration['challenge_id'],
        'credential' => [
            'id' => b64url($credentialId),
            'rawId' => b64url($credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => b64url(clientData('webauthn.create', $registration['options']['challenge'])),
                'attestationObject' => b64url($attestation),
            ],
        ],
    ])->assertCreated()->assertJsonPath('data.name', 'Real key');

    expect(DB::table('passkeys')->where('user_id', $user->id)->value('credential_id'))->toBe(b64url($credentialId));

    $signIn = function (bool $forged) use ($url, $authenticator, $credentialId, $rpIdHash, $registration) {
        $options = $this->getJson($url('/v1/auth/passkey/options'))->assertOk()->json();
        $authData = $rpIdHash.chr(0x05).pack('N', 1);
        $client = clientData('webauthn.get', $options['options']['challenge']);
        openssl_sign($authData.hash('sha256', $forged ? $client.' ' : $client, binary: true), $signature, $authenticator['key'], OPENSSL_ALGO_SHA256);

        return $this->postJson($url('/v1/auth/passkey/token'), [
            'challenge_id' => $options['challenge_id'],
            'device_name' => 'Real phone',
            'credential' => [
                'id' => b64url($credentialId),
                'rawId' => b64url($credentialId),
                'type' => 'public-key',
                'response' => [
                    'authenticatorData' => b64url($authData),
                    'clientDataJSON' => b64url($client),
                    'signature' => b64url($signature),
                    'userHandle' => $registration['options']['user']['id'],
                ],
            ],
        ]);
    };

    $signIn(true)->assertStatus(422)->assertJsonValidationErrors('credential');
    expect(DB::table('personal_access_tokens')->where('name', 'Real phone')->count())->toBe(0);

    $signIn(false)->assertOk()->assertJsonPath('user.id', $user->id);
    expect(DB::table('personal_access_tokens')->where('name', 'Real phone')->count())->toBe(1);
});
