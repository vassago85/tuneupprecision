<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TrainingEventStatus;
use App\Mail\BookingPlaced;
use App\Mail\OrderPlaced;
use App\Models\Booking;
use App\Models\CourseTemplate;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TrainingEvent;
use App\Support\PaystackPayLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * "Please pay by EFT" emails should also carry a one-click pay-by-card
 * link so customers who picked EFT can flip to Paystack without having
 * to re-book. Owner copies and paid/cancelled records don't get a link.
 */
class PayByCardLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_eft_booking_email_includes_the_pay_by_card_button_when_paystack_is_enabled(): void
    {
        $this->enablePaystack();
        $booking = $this->pendingBooking();

        $html = (new BookingPlaced($booking, true))->render();

        $this->assertStringContainsString('Pay '.$booking->amount.' by card', $html);
        $this->assertStringContainsString('Changed your mind? Pay by card instead.', $html);
        $this->assertStringContainsString('pay/paystack/booking/'.$booking->reference.'/start', $html);
    }

    public function test_the_pay_by_card_link_is_a_valid_signed_url(): void
    {
        $this->enablePaystack();
        $booking = $this->pendingBooking();

        $url = PaystackPayLink::for($booking, PaystackPayLink::EMAIL_LIFETIME_HOURS);
        $this->assertNotNull($url);

        // The signed URL should validate against hasValidSignature.
        $request = \Illuminate\Http\Request::create($url, 'GET');
        $this->assertTrue(URL::hasValidSignature($request));
    }

    public function test_eft_booking_email_omits_the_button_when_paystack_is_disabled(): void
    {
        // No PaystackSettings::enabled() → no card option.
        $booking = $this->pendingBooking();

        $html = (new BookingPlaced($booking, true))->render();

        $this->assertStringNotContainsString('Pay by card', $html);
        $this->assertStringNotContainsString('pay/paystack', $html);
    }

    public function test_owner_copy_of_the_booking_email_never_includes_a_pay_by_card_link(): void
    {
        $this->enablePaystack();
        $booking = $this->pendingBooking();

        $html = (new BookingPlaced($booking, false))->render();

        $this->assertStringNotContainsString('Pay by card', $html);
        $this->assertStringNotContainsString('pay/paystack', $html);
    }

    public function test_the_link_is_suppressed_for_a_confirmed_booking(): void
    {
        $this->enablePaystack();
        $booking = $this->pendingBooking();
        $booking->update(['status' => BookingStatus::Confirmed]);

        $this->assertNull(PaystackPayLink::for($booking, PaystackPayLink::EMAIL_LIFETIME_HOURS));
    }

    public function test_the_link_is_suppressed_for_a_zero_amount_booking(): void
    {
        $this->enablePaystack();
        $booking = $this->pendingBooking();
        $booking->update(['amount_cents' => 0]);

        $this->assertNull(PaystackPayLink::for($booking, PaystackPayLink::EMAIL_LIFETIME_HOURS));
    }

    public function test_eft_order_email_includes_the_pay_by_card_button(): void
    {
        $this->enablePaystack();
        $order = $this->pendingOrder();

        $html = (new OrderPlaced($order, true))->render();

        $this->assertStringContainsString('Pay '.$order->total.' by card', $html);
        $this->assertStringContainsString('pay/paystack/order/'.$order->reference.'/start', $html);
    }

    /* ----- helpers ---------------------------------------------------- */

    private function enablePaystack(): void
    {
        Setting::put('paystack.secret_key', encrypt('sk_test_xxx'));
        Setting::put('paystack.subaccount_code', 'ACCT_test');
    }

    private function pendingBooking(): Booking
    {
        $template = CourseTemplate::query()->create([
            'title' => 'Tune Up Drills',
            'slug' => 'tune-up-drills-'.uniqid(),
            'base_price_cents' => 185000,
            'default_capacity' => 10,
            'is_active' => true,
        ]);

        $event = TrainingEvent::query()->create([
            'course_template_id' => $template->id,
            'starts_on' => now()->addDays(14)->toDateString(),
            'venue' => 'Private range',
            'capacity' => 10,
            'seats_taken' => 1,
            'status' => TrainingEventStatus::Published,
        ]);

        $booking = Booking::query()->create([
            'training_event_id' => $event->id,
            'first_name' => 'Pending',
            'last_name' => 'Payer',
            'customer_name' => 'Pending Payer',
            'email' => 'pending@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'amount_cents' => 185000,
            'status' => BookingStatus::Pending,
            'hold_expires_at' => now()->addHours(72),
        ]);

        $booking->payment()->create([
            'method' => PaymentMethod::Eft->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $booking->reference,
        ]);

        return $booking->refresh();
    }

    private function pendingOrder(): Order
    {
        $order = Order::query()->create([
            'reference' => 'TU-S-999500',
            'first_name' => 'Pending',
            'last_name' => 'Shopper',
            'customer_name' => 'Pending Shopper',
            'email' => 'pending@example.com',
            'phone' => '0820000000',
            'address_line_1' => '1 Range Rd',
            'city' => 'Hartbeespoort',
            'province' => 'North West',
            'postal_code' => '0216',
            'subtotal_cents' => 32000,
            'shipping_cents' => 0,
            'status' => OrderStatus::Pending,
        ]);

        $order->payment()->create([
            'method' => PaymentMethod::Eft->value,
            'amount_cents' => $order->totalCents(),
            'status' => PaymentStatus::Pending->value,
            'reference' => $order->reference,
        ]);

        return $order->refresh();
    }
}
