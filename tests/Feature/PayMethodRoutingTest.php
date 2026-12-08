<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TrainingEventStatus;
use App\Models\Booking;
use App\Models\CourseTemplate;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TrainingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The "stronger EFT optional" flow: a booking or shop checkout with
 * `pay_method=card` is placed and the browser is sent straight to the
 * Paystack hosted checkout. `pay_method=eft` (or any other value) lands
 * on the plain confirmation page so the customer can read the EFT
 * details. A Paystack init failure falls through to the confirmation
 * page with a visible notice instead of blocking the booking.
 */
class PayMethodRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_xxx',
            'services.paystack.public_key' => 'pk_test_xxx',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.currency' => 'ZAR',
            'services.paystack.webhook_secret' => null,
            'paystack.subaccount_code' => 'ACCT_test',
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'subaccount',
            'paystack.vat_treatment' => 'exempt',
            'paystack.vat_rate_basis_points' => 1500,
        ]);
    }

    public function test_booking_with_pay_method_card_redirects_to_paystack(): void
    {
        Mail::fake();
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/card-path',
                    'access_code' => 'AC_CARD',
                    'reference' => 'ignored',
                ],
            ]),
        ]);

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), $this->bookingPayload([
            'pay_method' => 'card',
        ]))->assertRedirect('https://checkout.paystack.com/card-path');

        $booking = Booking::query()->firstOrFail();
        $this->assertSame(BookingStatus::Pending, $booking->status);
        $this->assertSame(PaymentMethod::Paystack, $booking->payment->method);
        $this->assertSame(PaymentStatus::Pending, $booking->payment->status);
    }

    public function test_booking_with_pay_method_eft_redirects_to_the_confirmation_page(): void
    {
        Mail::fake();
        Http::fake(); // Nothing should hit Paystack on the EFT path.

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), $this->bookingPayload([
            'pay_method' => 'eft',
        ]))->assertRedirect(route('bookings.confirmed'));

        // No Payment row is created on the EFT path — the customer pays by
        // EFT and MarkPaid runs when Dirk marks it paid in admin.
        $booking = Booking::query()->firstOrFail();
        $this->assertNull($booking->payment);

        Http::assertNothingSent();
    }

    public function test_booking_falls_back_to_confirmation_when_paystack_init_fails(): void
    {
        Mail::fake();
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => false,
                'message' => 'Invalid Subaccount.',
            ], 404),
        ]);

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), $this->bookingPayload([
            'pay_method' => 'card',
        ]))
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionHas('paystack.status', 'initialize_failed');

        $this->assertSame(1, Booking::query()->count(), 'Booking must still be placed even when card init fails.');
    }

    public function test_booking_defaults_to_card_when_paystack_is_enabled_and_pay_method_is_missing(): void
    {
        Mail::fake();
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/default-card',
                    'access_code' => 'AC_D',
                    'reference' => 'ignored',
                ],
            ]),
        ]);

        $event = $this->event(['price_cents' => 185000]);
        $payload = $this->bookingPayload();
        unset($payload['pay_method']);

        $this->post(route('bookings.store', $event), $payload)
            ->assertRedirect('https://checkout.paystack.com/default-card');
    }

    public function test_booking_lands_on_confirmation_when_paystack_is_disabled(): void
    {
        Mail::fake();
        Http::fake();
        // Flip Paystack off.
        Setting::put('paystack.subaccount_code', null);
        config(['paystack.subaccount_code' => null]);

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), $this->bookingPayload([
            'pay_method' => 'card',
        ]))->assertRedirect(route('bookings.confirmed'));

        Http::assertNothingSent();
    }

    public function test_shop_order_with_pay_method_card_redirects_to_paystack(): void
    {
        Mail::fake();
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/shop-card',
                    'access_code' => 'AC_S',
                    'reference' => 'ignored',
                ],
            ]),
        ]);

        $product = $this->product();

        $this->post(route('shop.cart.add'), [
            'product_id' => $product->id,
            'qty' => 1,
        ]);

        $this->post(route('shop.checkout.place'), $this->orderPayload([
            'pay_method' => 'card',
        ]))->assertRedirect('https://checkout.paystack.com/shop-card');

        $order = Order::query()->firstOrFail();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(PaymentMethod::Paystack, $order->payment->method);
    }

    public function test_shop_order_with_pay_method_eft_redirects_to_the_confirmation_page(): void
    {
        Mail::fake();
        Http::fake();

        $product = $this->product();

        $this->post(route('shop.cart.add'), [
            'product_id' => $product->id,
            'qty' => 1,
        ]);

        $this->post(route('shop.checkout.place'), $this->orderPayload([
            'pay_method' => 'eft',
        ]))->assertRedirect(route('shop.confirmation'));

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function event(array $overrides = []): TrainingEvent
    {
        $template = CourseTemplate::query()->create([
            'title' => 'Zero to First Steel',
            'slug' => 'zero-to-first-steel-'.uniqid(),
            'base_price_cents' => 185000,
            'default_capacity' => 6,
            'is_active' => true,
        ]);

        return TrainingEvent::query()->create(array_merge([
            'course_template_id' => $template->id,
            'starts_on' => now()->addDay()->toDateString(),
            'venue' => 'Private range',
            'capacity' => 6,
            'seats_taken' => 0,
            'status' => TrainingEventStatus::Published,
        ], $overrides));
    }

    private function product(): Product
    {
        return Product::query()->create([
            'name' => 'Range cap',
            'slug' => 'range-cap-'.uniqid(),
            'category' => 'Headwear',
            'price_cents' => 32000,
            'stock_qty' => 10,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Sam',
            'last_name' => 'Shooter',
            'email' => 'sam@example.com',
            'phone' => '0820000000',
            'rifle' => '6.5 Creedmoor',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'card',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function orderPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Jane',
            'last_name' => 'Shooter',
            'email' => 'jane@example.com',
            'phone' => '0820000000',
            'address_line_1' => '1 Rifle Road',
            'suburb' => 'Shooting',
            'city' => 'Pretoria',
            'province' => 'Gauteng',
            'postal_code' => '0001',
            'terms' => '1',
            'pay_method' => 'card',
        ], $overrides);
    }
}
