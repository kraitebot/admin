<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Billing\NowPaymentsSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Support\Billing\NowPaymentsClient;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies the HMAC signature on a NOWPayments IPN webhook.
 *
 * NOWPayments computes the signature as HMAC-SHA512 of the
 * recursively-key-sorted JSON body, using the merchant's IPN secret.
 * The hex digest is sent in the `x-nowpayments-sig` request header.
 *
 * Without a valid signature this is treated as an unauthenticated
 * request and aborts with 401 — never reaching the controller.
 *
 * Only the verified body is handed on. Query string and form input are
 * not signed, so the controller must never read them.
 */
final class VerifyNowPaymentsSignature
{
    public const PAYLOAD_ATTRIBUTE = 'nowpayments_verified_payload';

    public function __construct(private readonly NowPaymentsSignature $signatures) {}

    public function handle(Request $request, Closure $next): Response
    {
        $secret = NowPaymentsClient::ipnSecret();

        if ($secret === '') {
            abort(503, 'NOWPayments IPN secret is not configured.');
        }

        $signature = (string) $request->header('x-nowpayments-sig', '');

        if ($signature === '') {
            abort(401, 'Missing NOWPayments signature.');
        }

        $request->attributes->set(self::PAYLOAD_ATTRIBUTE, $this->verifiedPayload($request, $signature, $secret));

        return $next($request);
    }

    /** @return array<array-key, mixed> */
    private function verifiedPayload(Request $request, string $signature, string $secret): array
    {
        $body = $request->getContent();
        $payload = json_decode($body);

        if (! $payload instanceof stdClass) {
            abort(400, 'Invalid NOWPayments payload.');
        }

        $data = (array) json_decode($body, associative: true);

        if (! $this->signatures->matches($body, $payload, $signature, $secret)) {
            Log::warning('[NOWPayments] signature mismatch', [
                'received_sig_prefix' => substr($signature, 0, 16),
                'order_id' => $data['order_id'] ?? null,
                'payment_id' => $data['payment_id'] ?? null,
                'payment_status' => $data['payment_status'] ?? null,
            ]);

            abort(401, 'Invalid NOWPayments signature.');
        }

        return $data;
    }
}
