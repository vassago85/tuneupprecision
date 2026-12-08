<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Order;
use App\Services\Paystack\StartPaystackCheckout;
use App\Support\PaystackSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * "Pay by card now" button on the confirmation page. Used when the
 * customer picked EFT first (or the initial Paystack initialise failed)
 * and later changes their mind. Signed URLs only — the confirmation
 * page issues a one-shot signed URL for the payable it just rendered.
 *
 * The primary "straight to Paystack after placing the booking/order"
 * flow lives in BookingController@store and ShopController@place.
 * Both call {@see StartPaystackCheckout} directly — this controller
 * exists only for the fallback-from-EFT path.
 */
class PaystackCheckoutController extends Controller
{
    public function __construct(
        private readonly StartPaystackCheckout $starter,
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

        if (! self::canPay($payable)) {
            return $this->redirectToConfirmation($payable)
                ->with('paystack.status', 'already_paid');
        }

        $payment = $payable->payment()->first();

        if ($payment !== null && $payment->status === PaymentStatus::Paid) {
            return $this->redirectToConfirmation($payable)
                ->with('paystack.status', 'already_paid');
        }

        try {
            $authUrl = $this->starter->for($payable);
        } catch (Throwable $exception) {
            Log::error('paystack.initialize.failed', [
                'reference' => $payable->reference,
                'payable_type' => $payable::class,
                'payable_id' => $payable->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return $this->redirectToConfirmation($payable)
                ->with('paystack.status', 'initialize_failed');
        }

        return redirect()->away($authUrl);
    }

    private function resolvePayable(string $type, string $reference): Booking|Order
    {
        return match ($type) {
            'booking' => Booking::query()->where('reference', $reference)->firstOrFail(),
            'order' => Order::query()->where('reference', $reference)->firstOrFail(),
            default => throw new RuntimeException("Unknown payable type [{$type}]."),
        };
    }

    private function redirectToConfirmation(Booking|Order $payable): RedirectResponse
    {
        if ($payable instanceof Order) {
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
