<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Paystack\PaystackClient;
use App\Services\Paystack\PlatformFee;
use App\Support\PaystackSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Throwable;

/**
 * Entry point for "Pay by card" on the booking/order confirmation pages.
 *
 * Signed URLs only — the confirmation page issues a one-shot signed URL
 * for the payable it just created, so a stale or guessed reference
 * can't be used to start an arbitrary charge.
 *
 * Flow:
 *   1. Resolve the payable (Booking or Order) by its public reference.
 *   2. Lazy-create the Payment row if the booking flow did not already
 *      create one (bookings currently do not — see MarkAsPaidAction).
 *   3. If already paid, redirect back to the confirmation page with a notice.
 *   4. Flip the payment method to Paystack and stash the Paystack
 *      reference, then initialise a split charge against the configured
 *      subaccount and redirect to Paystack's hosted checkout.
 */
class PaystackCheckoutController extends Controller
{
    public function __construct(
        private readonly PaystackClient $client,
        private readonly PlatformFee $platformFee,
    ) {}

    public function start(Request $request, string $type, string $reference): RedirectResponse
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'This payment link has expired. Please go back and try again.');
        }

        if (! PaystackSettings::enabled()) {
            abort(503, 'Card payments are temporarily unavailable. Please pay by EFT.');
        }

        $payable = $this->resolvePayable($type, $reference);
        $payment = $this->resolvePayment($payable);

        if ($payment->status === PaymentStatus::Paid) {
            return $this->redirectToConfirmation($payable)
                ->with('paystack.status', 'already_paid');
        }

        // Don't bake the reference into the signed URL — Paystack appends
        // its own `trxref` and `reference` query params onto the callback
        // URL when it redirects back, which would invalidate any signature
        // that included those params. We sign only the base route here
        // and read the reference from the appended query at the callback.
        $callbackUrl = URL::signedRoute('payments.paystack.callback', [], absolute: true);

        $quote = $this->platformFee->quote((int) $payment->amount_cents);

        try {
            $result = $this->client->initializeSplitTransaction(
                email: (string) $payable->email,
                amountCents: (int) $payment->amount_cents,
                subaccountCode: (string) PaystackSettings::subaccountCode(),
                transactionChargeCents: $quote->transactionChargeCents,
                bearer: $quote->bearer->value,
                callbackUrl: $callbackUrl,
                reference: $payment->reference,
                metadata: [
                    'payable_type' => $payable::class,
                    'payable_id' => $payable->getKey(),
                    'payable_reference' => $payable->reference,
                ],
            );
        } catch (Throwable $exception) {
            Log::error('paystack.initialize.failed', [
                'reference' => $payment->reference,
                'payable_type' => $payable::class,
                'payable_id' => $payable->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return $this->redirectToConfirmation($payable)
                ->with('paystack.status', 'initialize_failed');
        }

        $payment->forceFill([
            'method' => PaymentMethod::Paystack,
            'gateway_ref' => $result['access_code'] ?: null,
            'status' => PaymentStatus::Pending,
        ])->save();

        return redirect()->away($result['authorization_url']);
    }

    private function resolvePayable(string $type, string $reference): Booking|Order
    {
        return match ($type) {
            'booking' => Booking::query()->where('reference', $reference)->firstOrFail(),
            'order' => Order::query()->where('reference', $reference)->firstOrFail(),
            default => throw new RuntimeException("Unknown payable type [{$type}]."),
        };
    }

    private function resolvePayment(Booking|Order $payable): Payment
    {
        $amountCents = match (true) {
            $payable instanceof Booking => (int) $payable->amount_cents,
            $payable instanceof Order => $payable->totalCents(),
        };

        return $payable->payment()->firstOrCreate([], [
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => $amountCents,
            'status' => PaymentStatus::Pending->value,
            'reference' => $payable->reference,
        ]);
    }

    private function redirectToConfirmation(Booking|Order $payable): RedirectResponse
    {
        if ($payable instanceof Order) {
            // The confirmation view reads $order from flash `shop.confirmation`.
            return redirect()
                ->route('shop.confirmation')
                ->with('shop.confirmation', $payable->id);
        }

        return redirect()
            ->route('bookings.confirmed')
            ->with('booking.confirmation', $payable->id);
    }

    /**
     * Expose so BookingController/ShopController can reuse the same
     * payable-type string when generating the signed start URL.
     */
    public static function payableType(Booking|Order $payable): string
    {
        return $payable instanceof Order ? 'order' : 'booking';
    }

    /**
     * Soft guard: block starting a charge on an already-complete payable
     * (e.g. admin marked a booking paid out of band).
     */
    public static function canPay(Booking|Order $payable): bool
    {
        if ($payable instanceof Booking) {
            return $payable->status !== BookingStatus::Confirmed;
        }

        return ! in_array($payable->status, [OrderStatus::Paid, OrderStatus::Fulfilled], true);
    }
}
