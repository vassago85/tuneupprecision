<?php

declare(strict_types=1);

namespace App\Services\Paystack;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
use App\Support\PaystackSettings;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * Initialise a Paystack split charge for a given payable (Booking or
 * Order) and return the hosted-checkout URL for the browser to redirect
 * to. Lazy-creates the Payment row if the payable doesn't already have
 * one. Throws on failure — the caller decides how to fall back (we use
 * "land on the confirmation page with EFT details available").
 *
 * Shared by:
 *   - BookingController@store / ShopController@place: the primary
 *     "customer places booking/order, we take them straight to Paystack"
 *     path.
 *   - PaystackCheckoutController@start: the "Pay by card now" button on
 *     the confirmation page (used when the customer landed on EFT first
 *     and changed their mind, or when the initial initialise failed).
 */
final class StartPaystackCheckout
{
    public function __construct(
        private readonly PaystackClient $client,
        private readonly PlatformFee $platformFee,
    ) {}

    public function for(Booking|Order $payable): string
    {
        if (! PaystackSettings::enabled()) {
            throw new RuntimeException('Paystack is not configured.');
        }

        $payment = $this->resolvePayment($payable);

        // The callback URL is signed but carries no query params of our own
        // — Paystack appends its own `trxref` and `reference` on the
        // redirect back. PaystackCallbackController uses
        // hasValidSignatureWhileIgnoring(['trxref','reference']) to
        // accommodate that; signing extra params here would break the check.
        $callbackUrl = URL::signedRoute('payments.paystack.callback', [], absolute: true);

        $quote = $this->platformFee->quote((int) $payment->amount_cents);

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

        $payment->forceFill([
            'method' => PaymentMethod::Paystack,
            'gateway_ref' => $result['access_code'] ?: null,
            'status' => PaymentStatus::Pending,
        ])->save();

        return $result['authorization_url'];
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
}
