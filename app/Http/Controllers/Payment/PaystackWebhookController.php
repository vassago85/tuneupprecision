<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Actions\MarkPaid;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Paystack\PaystackClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Paystack webhook sink. Called by Paystack (not by the browser) on
 * every transaction event. Exists so a dropped browser callback still
 * confirms the payable, and so a successful charge is reflected in
 * our DB even when the user closes the tab before being redirected.
 *
 * {@see MarkPaid} is idempotent, so a webhook racing with the browser
 * callback is safe: whichever arrives second is a no-op.
 *
 * Only `charge.success` is acted on; everything else is acknowledged
 * (200 OK) so Paystack doesn't retry.
 */
class PaystackWebhookController extends Controller
{
    public function __construct(
        private readonly PaystackClient $client,
        private readonly MarkPaid $markPaid,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $signature = (string) $request->header('x-paystack-signature', '');
        $secret = PaystackClient::webhookSigningSecret();

        // Log every inbound hit so "did Paystack even reach us?" is a
        // one-grep answer next time. We deliberately don't log the body
        // (PII + card PAN last 4) at info level.
        Log::info('paystack.webhook.received', [
            'ip' => $request->ip(),
            'has_signature' => $signature !== '',
            'has_secret' => $secret !== '',
            'body_bytes' => strlen($rawBody),
        ]);

        if ($secret === '' || $signature === '' || ! PaystackClient::verifyWebhookSignature($rawBody, $signature, $secret)) {
            Log::warning('paystack.webhook.invalid_signature', [
                'has_signature' => $signature !== '',
                'has_secret' => $secret !== '',
            ]);

            return new JsonResponse(['status' => 'invalid signature'], 401);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return new JsonResponse(['status' => 'ignored'], 200);
        }

        $event = (string) ($payload['event'] ?? '');
        $reference = (string) data_get($payload, 'data.reference', '');

        if ($event !== 'charge.success' || $reference === '') {
            return new JsonResponse(['status' => 'ignored'], 200);
        }

        $payment = Payment::query()->where('reference', $reference)->first();

        if (! $payment instanceof Payment) {
            Log::info('paystack.webhook.unknown_reference', ['reference' => $reference]);

            return new JsonResponse(['status' => 'ignored'], 200);
        }

        try {
            $verified = $this->client->verifyTransaction($reference);
        } catch (Throwable $exception) {
            Log::error('paystack.webhook.verify_failed', [
                'reference' => $reference,
                'error' => $exception->getMessage(),
            ]);

            // 500 so Paystack retries.
            return new JsonResponse(['status' => 'verify failed'], 500);
        }

        if ((string) ($verified['status'] ?? '') !== 'success') {
            return new JsonResponse(['status' => 'not success'], 200);
        }

        $payment->forceFill([
            'gateway_payload' => $verified,
            'gateway_ref' => (string) ($verified['id'] ?? $payment->gateway_ref) ?: null,
        ])->save();

        if ($payment->status !== PaymentStatus::Paid) {
            $this->markPaid->handle($payment->refresh());
        }

        return new JsonResponse(['status' => 'ok'], 200);
    }
}
