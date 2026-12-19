<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\Payment\PaystackCheckoutController;
use App\Models\Booking;
use App\Models\Order;
use Illuminate\Support\Facades\URL;

/**
 * One source of truth for the "pay by card" signed URL we hand to a
 * customer — either inline on the booking confirmation page or inside
 * the "please pay by EFT" email so they can flip to card without
 * contacting Dirk.
 *
 * Returns null when card payment isn't an option (Paystack disabled,
 * booking already paid, zero-amount booking, etc.), so callers can
 * `if ($url = PaystackPayLink::for(...))` without duplicating the
 * eligibility checks.
 */
final class PaystackPayLink
{
    /**
     * Confirmation-page link — short-lived because the customer is
     * right there, right now.
     */
    public const int SHORT_LIFETIME_HOURS = 2;

    /**
     * Email link — long enough that a customer who sits on the EFT
     * email for a day or two can still flip to card before the hold
     * expires. Matches PlaceBooking's 72-hour seat hold.
     */
    public const int EMAIL_LIFETIME_HOURS = 72;

    public static function for(Booking|Order $payable, int $lifetimeHours = self::SHORT_LIFETIME_HOURS): ?string
    {
        if (! PaystackSettings::enabled()) {
            return null;
        }

        $amount = $payable instanceof Booking
            ? (int) $payable->amount_cents
            : $payable->totalCents();

        if ($amount <= 0) {
            return null;
        }

        if (! PaystackCheckoutController::canPay($payable)) {
            return null;
        }

        return URL::temporarySignedRoute(
            'payments.paystack.start',
            now()->addHours($lifetimeHours),
            [
                'type' => $payable instanceof Booking ? 'booking' : 'order',
                'reference' => $payable->reference,
            ],
        );
    }
}
