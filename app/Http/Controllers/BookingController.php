<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PlaceBooking;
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

        Mail::to($booking->email)->queue(new BookingPlaced($booking, true));
        Mail::to(OwnerInbox::email())->queue(new BookingPlaced($booking, false));

        $payMethod = (string) ($data['pay_method'] ?? 'card');
        $wantsCard = $payMethod === 'card'
            && (int) $booking->amount_cents > 0
            && PaystackSettings::enabled();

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
}
