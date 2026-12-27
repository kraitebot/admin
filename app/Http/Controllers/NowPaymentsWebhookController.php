<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyNowPaymentsSignature;
use App\Services\Billing\NowPaymentsWebhookProcessor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives NOWPayments IPN webhooks. Signature has already been
 * verified by the VerifyNowPaymentsSignature middleware.
 */
final class NowPaymentsWebhookController extends Controller
{
    public function handle(Request $request, NowPaymentsWebhookProcessor $processor): Response
    {
        $processor->process((array) $request->attributes->get(VerifyNowPaymentsSignature::PAYLOAD_ATTRIBUTE, []));

        return response()->noContent();
    }
}
