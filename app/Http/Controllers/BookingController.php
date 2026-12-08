<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PlaceBooking;
use App\Enums\BookingStatus;
use App\Http\Controllers\Payment\PaystackCheckoutController;
use App\Mail\BookingPlaced;
use App\Models\Booking;
use App\Models\TrainingEvent;
use App\Services\Accounts\CreateCustomerAccount;
use App\Services\Paystack\StartPaystackCheckout;
use App\Support\Eft;
use App\Support\OwnerInbox;
use App\Support\PaystackSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class BookingController extends Controller
{
    private const int MIN_SUBMIT_SECONDS = 3;

    public function create(TrainingEvent $event, PlaceBooking $place): View
    {
        abort_unless($place->isBookable($event), 404);

        $event->loadMissing('courseTemplate.trainingType');

        return view('bookings.create', [
            'event' => $event,
            'course' => $event->courseTemplate,
            'holdHours' => $place->holdHours(),
        ]);
    }

    public function store(
        Request $request,
        TrainingEvent $event,
        PlaceBooking $place,
        StartPaystackCheckout $starter,
        CreateCustomerAccount $accounts,
    ): RedirectResponse {
        abort_unless($place->isBookable($event), 404);

        if (filled($request->input('company'))) {
            return redirect()->route('courses');
        }

        $renderedAt = (int) $request->input('ts', 0);
        if ($renderedAt > 0 && (now()->timestamp - $renderedAt) < self::MIN_SUBMIT_SECONDS) {
            return redirect()->route('courses');
        }

        $event->loadMissing('courseTemplate');
        $seatsLeft = $event->seatsLeft();

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'rifle' => ['nullable', 'string', 'max:160'],
            'seats' => ['required', 'integer', 'min:1', 'max:'.$seatsLeft],
            'terms' => ['accepted'],
            // Two submit buttons on the form POST either `card` or `eft`.
            // Default to `card` so a missing value (e.g. JS-disabled edge
            // case) still goes through the primary path.
            'pay_method' => ['nullable', 'in:card,eft'],
            // Opt-in account creation. Only acted on when the user isn't
            // already signed in and the email isn't already taken.
            'create_account' => ['nullable', 'boolean'],
        ]);

        $firstName = trim((string) $data['first_name']);
        $lastName = trim((string) $data['last_name']);
        $customerName = trim($firstName.' '.$lastName);
        $email = mb_strtolower(trim($data['email']));
        $payMethod = (string) ($data['pay_method'] ?? 'card');

        // De-duplicate: if this email already has an active booking on
        // this event, don't create a second row. Re-route the customer
        // to re-pay (or view) the existing one. Covers double-clicks,
        // dropped Paystack redirects, and "fill the form again" retries.
        $existing = $this->findActiveDuplicate($event, $email);

        if ($existing !== null) {
            return $this->resumeExisting($existing, $payMethod, $starter);
        }

        try {
            $booking = $place->place($event, [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'customer_name' => $customerName,
                'email' => $email,
                'phone' => trim($data['phone']),
                'rifle' => filled($data['rifle'] ?? null) ? trim((string) $data['rifle']) : null,
                'seats' => (int) $data['seats'],
            ]);
        } catch (ValidationException $exception) {
            return redirect()
                ->route('bookings.create', $event)
                ->withErrors($exception->errors())
                ->withInput();
        }

        $booking->load('trainingEvent.courseTemplate');

        if (! $request->user() && $request->boolean('create_account')) {
            $accounts->createIfNew($email, $customerName);
        }

        $wantsCard = $payMethod === 'card'
            && (int) $booking->amount_cents > 0
            && PaystackSettings::enabled();

        // Only the EFT path gets a pre-payment email — the customer
        // needs the bank details to actually pay. Card customers get
        // the confirmation email from MarkPaid, after Paystack reports
        // the charge as successful. Dirk gets his owner notification
        // the same way, via BookingPaidOwnerAlert from MarkPaid.
        if (! $wantsCard) {
            Mail::to($booking->email)->queue(new BookingPlaced($booking, true));
        }

        if ($wantsCard) {
            try {
                $authUrl = $starter->for($booking);

                return redirect()->away($authUrl);
            } catch (Throwable $exception) {
                Log::error('booking.paystack.initialize_failed', [
                    'booking_id' => $booking->id,
                    'reference' => $booking->reference,
                    'error' => $exception->getMessage(),
                ]);

                return redirect()
                    ->route('bookings.confirmed')
                    ->with('booking.confirmation', $booking->id)
                    ->with('paystack.status', 'initialize_failed');
            }
        }

        return redirect()
            ->route('bookings.confirmed')
            ->with('booking.confirmation', $booking->id);
    }

    public function confirmed(): View|RedirectResponse
    {
        $bookingId = session('booking.confirmation');
        $booking = is_numeric($bookingId)
            ? Booking::query()->with('trainingEvent.courseTemplate')->find((int) $bookingId)
            : null;

        if ($booking === null) {
            return redirect()->route('courses');
        }

        $paystackEnabled = PaystackSettings::enabled()
            && (int) $booking->amount_cents > 0
            && PaystackCheckoutController::canPay($booking);

        $paystackStartUrl = $paystackEnabled
            ? URL::temporarySignedRoute(
                'payments.paystack.start',
                now()->addHours(2),
                ['type' => 'booking', 'reference' => $booking->reference],
            )
            : null;

        return view('bookings.confirmed', [
            'booking' => $booking,
            'event' => $booking->trainingEvent,
            'eft' => Eft::details(),
            'paystackEnabled' => $paystackEnabled,
            'paystackStartUrl' => $paystackStartUrl,
            'paystackStatus' => session('paystack.status'),
        ]);
    }

    /**
     * An existing, still-in-play booking for the same (event, email).
     * "In play" means not cancelled, not past its hold window if still
     * pending. Already-paid bookings are returned too so the customer
     * sees "you already have a seat" instead of double-paying.
     */
    private function findActiveDuplicate(TrainingEvent $event, string $email): ?Booking
    {
        return Booking::query()
            ->where('training_event_id', $event->id)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where(function ($query) {
                // Already-paid bookings (Confirmed) always count — the
                // customer already has a seat, don't let them double-pay.
                $query->where('status', BookingStatus::Confirmed)
                    ->orWhere(function ($pending) {
                        // Pending bookings only count while the hold is
                        // still alive — once the hold expires the seat
                        // is released and a fresh booking is correct.
                        $pending->where('status', BookingStatus::Pending)
                            ->where(function ($hold) {
                                $hold->whereNull('hold_expires_at')
                                    ->orWhere('hold_expires_at', '>', now());
                            });
                    });
            })
            ->latest()
            ->first();
    }

    /**
     * Re-route the customer to the existing booking rather than create
     * a second one. If the existing booking is already Paid/Confirmed,
     * just show them the confirmation page. If it's still Pending and
     * they chose card, reinitialise Paystack for the SAME reference.
     */
    private function resumeExisting(Booking $booking, string $payMethod, StartPaystackCheckout $starter): RedirectResponse
    {
        $booking->loadMissing('trainingEvent.courseTemplate');

        $alreadyPaid = $booking->status === BookingStatus::Confirmed;

        $wantsCard = $payMethod === 'card'
            && (int) $booking->amount_cents > 0
            && PaystackSettings::enabled()
            && ! $alreadyPaid;

        if ($wantsCard) {
            try {
                return redirect()->away($starter->for($booking));
            } catch (Throwable $exception) {
                Log::error('booking.paystack.initialize_failed.duplicate_resume', [
                    'booking_id' => $booking->id,
                    'reference' => $booking->reference,
                    'error' => $exception->getMessage(),
                ]);

                return redirect()
                    ->route('bookings.confirmed')
                    ->with('booking.confirmation', $booking->id)
                    ->with('paystack.status', 'initialize_failed')
                    ->with('booking.duplicate', true);
            }
        }

        return redirect()
            ->route('bookings.confirmed')
            ->with('booking.confirmation', $booking->id)
            ->with('booking.duplicate', true);
    }
}
