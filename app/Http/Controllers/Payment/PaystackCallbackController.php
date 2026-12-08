<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Actions\MarkPaid;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Paystack\PaystackClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lands here from Paystack's hosted checkout after the user pays (or
 * cancels). The query carries only a `reference`, which is trivial to
 * forge — so we ALWAYS re-verify via the Paystack API before trusting it
 * and before calling {@see MarkPaid} to confirm the payable.
 *
 * {@see MarkPaid} is idempotent, so a webhook racing with this callback
 * is safe: whichever arrives second is a no-op.
 */
class PaystackCallbackController extends Controller
{
    public function __construct(
        private readonly PaystackClient $client,
        private readonly MarkPaid $markPaid,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        // Paystack appends its own `trxref` and `reference` query params
        // onto the callback URL when it redirects the user back. Those
        // were not part of the URL we signed, so a plain
        // hasValidSignature() rejects the request as "expired" even
        // though it came straight from the hosted checkout. Ignore both
        // when verifying — the HMAC still proves the URL originated
        // with us, and we re-verify the transaction server-side via
        // Paystack's API immediately after.
        if (! $request->hasValidSignatureWhileIgnoring(['trxref', 'reference'])) {
            abort(403, 'This callback link has expired.');
        }

        $reference = (string) $request->query('reference', '');

        if ($reference === '') {
            abort(400, 'Missing payment reference.');
        }

        $payment = Payment::query()->where('reference', $reference)->first();

        if (! $payment instanceof Payment) {
            Log::warning('paystack.callback.unknown_reference', ['reference' => $reference]);
            abort(404, 'Payment not found.');
        }

        try {
            $verified = $this->client->verifyTransaction($reference);
        } catch (Throwable $exception) {
            Log::error('paystack.callback.verify_failed', [
                'reference' => $reference,
                'error' => $exception->getMessage(),
            ]);

            return $this->redirectForPayment($payment)
                ->with('paystack.status', 'verify_failed');
        }

        $status = (string) ($verified['status'] ?? '');

        $payment->forceFill([
            'gateway_payload' => $verified,
            'gateway_ref' => (string) ($verified['id'] ?? $payment->gateway_ref) ?: null,
        ])->save();

        if ($status !== 'success') {
            Log::info('paystack.callback.not_success', [
                'reference' => $reference,
                'status' => $status,
            ]);

            if ($payment->status !== PaymentStatus::Paid) {
                $payment->forceFill(['status' => PaymentStatus::Failed])->save();
            }

            return $this->redirectForPayment($payment)
                ->with('paystack.status', 'failed');
        }

        // MarkPaid is idempotent — a webhook that beat the redirect
        // leaves this as a no-op.
        $this->markPaid->handle($payment->refresh());

        return $this->redirectForPayment($payment->refresh())
            ->with('paystack.status', 'paid');
    }

    private function redirectForPayment(Payment $payment): RedirectResponse
    {
        $payable = $payment->payable()->first();

        if ($payable instanceof Order) {
            return redirect()
                ->route('shop.confirmation')
                ->with('shop.confirmation', $payable->id);
        }

        if ($payable instanceof Booking) {
            return redirect()
                ->route('bookings.confirmed')
                ->with('booking.confirmation', $payable->id);
        }

        return redirect()->route('home');
    }
}
