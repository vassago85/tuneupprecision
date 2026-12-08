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
use App\Models\Payment;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TrainingEvent;
use App\Services\Paystack\PaystackClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * End-to-end tests for the single-tenant Paystack subaccount flow:
 *   start  → Paystack initialize is called with the configured subaccount,
 *            the Payment is flipped to Paystack, browser is redirected
 *            to the hosted authorization URL.
 *   callback → verified transaction runs MarkPaid (so the booking is
 *              confirmed / order stock decrements) and is idempotent.
 *   webhook  → HMAC-SHA512 is enforced; a valid charge.success runs
 *              MarkPaid; a replay against an already-paid Payment is
 *              a no-op (handled by MarkPaid itself).
 */
class PaystackCheckoutTest extends TestCase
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
            'paystack.subaccount_code' => 'ACCT_envfallback',
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'subaccount',
            'paystack.vat_treatment' => 'exempt',
            'paystack.vat_rate_basis_points' => 1500,
        ]);
    }

    public function test_starting_a_booking_payment_calls_paystack_with_the_subaccount_and_redirects(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/abc123',
                    'access_code' => 'AC_XYZ',
                    'reference' => 'TU-B-000001',
                ],
            ]),
        ]);

        // Settings override wins over the env fallback.
        Setting::put('paystack.subaccount_code', 'ACCT_fromsettings');

        $booking = $this->booking(amountCents: 340000);
        $url = URL::temporarySignedRoute('payments.paystack.start', now()->addHour(), [
            'type' => 'booking',
            'reference' => $booking->reference,
        ]);

        $response = $this->post($url);

        $response->assertRedirect('https://checkout.paystack.com/abc123');

        $payment = $booking->fresh()->payment;
        $this->assertNotNull($payment);
        $this->assertSame(PaymentMethod::Paystack, $payment->method);
        $this->assertSame('AC_XYZ', $payment->gateway_ref);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame($booking->reference, $payment->reference);

        Http::assertSent(function ($request) use ($booking): bool {
            if ($request->url() !== 'https://api.paystack.co/transaction/initialize') {
                return false;
            }
            $body = $request->data();

            return $body['email'] === $booking->email
                && $body['amount'] === 340000
                && $body['subaccount'] === 'ACCT_fromsettings'
                && $body['transaction_charge'] === 0
                && $body['bearer'] === 'subaccount'
                && $body['reference'] === $booking->reference
                && str_contains((string) $body['callback_url'], '/pay/paystack/callback')
                && $body['metadata']['payable_reference'] === $booking->reference;
        });
    }

    public function test_starting_an_order_payment_without_subaccount_set_returns_503(): void
    {
        config(['paystack.subaccount_code' => null]);
        Setting::put('paystack.subaccount_code', null);

        $order = $this->order(totalCents: 64000);
        $url = URL::temporarySignedRoute('payments.paystack.start', now()->addHour(), [
            'type' => 'order',
            'reference' => $order->reference,
        ]);

        $this->post($url)->assertStatus(503);
    }

    public function test_an_unsigned_start_request_is_forbidden(): void
    {
        $order = $this->order(totalCents: 64000);

        $this->post(route('payments.paystack.start', ['type' => 'order', 'reference' => $order->reference]))
            ->assertStatus(403);
    }

    public function test_a_successful_callback_marks_the_booking_paid_via_mark_paid(): void
    {
        Mail::fake();

        $booking = $this->booking(amountCents: 340000);
        $payment = $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 340000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $booking->reference,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'id' => 4242,
                    'status' => 'success',
                    'reference' => $booking->reference,
                    'amount' => 340000,
                    'currency' => 'ZAR',
                    'fees' => 10000,
                    'paid_at' => now()->toIso8601String(),
                    'subaccount' => ['subaccount_code' => 'ACCT_fromsettings'],
                ],
            ]),
        ]);

        // The real callback URL we sign has no reference baked in — Paystack
        // appends `trxref` and `reference` on the redirect, and the handler
        // reads them from the query string.
        $callback = URL::signedRoute('payments.paystack.callback', []);
        $callback .= '&trxref='.$booking->reference.'&reference='.$booking->reference;

        $this->get($callback)
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionHas('paystack.status', 'paid');

        $booking->refresh();
        $payment->refresh();

        $this->assertSame(BookingStatus::Confirmed, $booking->status);
        $this->assertNull($booking->hold_expires_at);
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('4242', $payment->gateway_ref);
        $this->assertIsArray($payment->gateway_payload);
        $this->assertSame('success', $payment->gateway_payload['status']);
    }

    public function test_the_callback_accepts_paystacks_appended_trxref_and_reference_params(): void
    {
        // Paystack, when redirecting the user back from the hosted
        // checkout, appends its own `trxref` and (duplicate) `reference`
        // query parameters onto the callback URL. Those were not part
        // of the URL we signed, so hasValidSignature() would reject it
        // as expired. The controller must ignore them.
        Mail::fake();

        $booking = $this->booking(amountCents: 340000);
        $payment = $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 340000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $booking->reference,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 4242,
                    'status' => 'success',
                    'reference' => $booking->reference,
                    'amount' => 340000,
                    'currency' => 'ZAR',
                ],
            ]),
        ]);

        // Build the exact URL our start controller signs (no reference baked in).
        $signedCallback = URL::signedRoute('payments.paystack.callback', []);

        // Now simulate Paystack's append on the redirect: &trxref=…&reference=…
        $mutated = $signedCallback
            .'&trxref='.$booking->reference
            .'&reference='.$booking->reference;

        $this->get($mutated)
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionHas('paystack.status', 'paid');

        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_a_failed_verification_marks_the_payment_failed_and_does_not_confirm(): void
    {
        Mail::fake();

        $booking = $this->booking(amountCents: 340000);
        $payment = $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 340000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $booking->reference,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'failed',
                    'reference' => $booking->reference,
                    'amount' => 340000,
                ],
            ]),
        ]);

        $callback = URL::signedRoute('payments.paystack.callback', []);
        $callback .= '&trxref='.$booking->reference.'&reference='.$booking->reference;

        $this->get($callback)->assertRedirect(route('bookings.confirmed'));

        $payment->refresh();
        $booking->refresh();

        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame(BookingStatus::Pending, $booking->status);
    }

    public function test_the_webhook_requires_a_valid_hmac_signature(): void
    {
        $this->postJson(route('payments.paystack.webhook'), ['event' => 'charge.success'], [
            'X-Paystack-Signature' => 'nope',
        ])->assertStatus(401);
    }

    public function test_a_valid_charge_success_webhook_confirms_the_order_and_decrements_stock(): void
    {
        Mail::fake();

        $product = Product::query()->create([
            'name' => 'Range cap', 'slug' => 'range-cap-wh', 'category' => 'Headwear',
            'price_cents' => 32000, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'customer_name' => 'Jane', 'email' => 'jane@example.com',
            'subtotal_cents' => 64000, 'shipping_cents' => 0, 'status' => OrderStatus::Pending,
        ]);
        $order->orderItems()->create([
            'product_id' => $product->id,
            'name_snapshot' => 'Range cap',
            'price_cents_snapshot' => 32000,
            'qty' => 2,
        ]);
        $payment = $order->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 64000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $order->reference,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 7777,
                    'status' => 'success',
                    'reference' => $order->reference,
                    'amount' => 64000,
                    'currency' => 'ZAR',
                    'fees' => 2000,
                ],
            ]),
        ]);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => $order->reference,
                'status' => 'success',
                'amount' => 64000,
            ],
        ];
        $rawBody = json_encode($payload);
        $signature = hash_hmac('sha512', $rawBody, 'sk_test_xxx');

        $response = $this->call(
            'POST',
            route('payments.paystack.webhook'),
            [],
            [],
            [],
            [
                'HTTP_X-Paystack-Signature' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ],
            $rawBody,
        );

        $response->assertOk()->assertJson(['status' => 'ok']);

        $payment->refresh();
        $order->refresh();
        $product->refresh();

        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame(8, (int) $product->stock_qty, 'Stock must decrement on gateway-confirmed payment.');
    }

    public function test_a_replayed_webhook_is_a_no_op_once_mark_paid_has_already_fired(): void
    {
        Mail::fake();

        $product = Product::query()->create([
            'name' => 'Beanie', 'slug' => 'beanie-wh', 'category' => 'Headwear',
            'price_cents' => 15000, 'stock_qty' => 5, 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'customer_name' => 'Kim', 'email' => 'kim@example.com',
            'subtotal_cents' => 15000, 'shipping_cents' => 0, 'status' => OrderStatus::Pending,
        ]);
        $order->orderItems()->create([
            'product_id' => $product->id, 'name_snapshot' => 'Beanie',
            'price_cents_snapshot' => 15000, 'qty' => 1,
        ]);
        $payment = $order->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 15000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $order->reference,
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => ['status' => 'success', 'reference' => $order->reference, 'amount' => 15000, 'id' => 1],
            ]),
        ]);

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => $order->reference, 'status' => 'success', 'amount' => 15000],
        ]);
        $signature = hash_hmac('sha512', $payload, 'sk_test_xxx');

        $send = fn () => $this->call('POST', route('payments.paystack.webhook'), [], [], [], [
            'HTTP_X-Paystack-Signature' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload);

        $send()->assertOk();
        $send()->assertOk(); // replay

        $this->assertSame(4, (int) $product->fresh()->stock_qty, 'Stock must not double-decrement on replay.');
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_webhook_signature_helper_respects_a_dedicated_webhook_secret(): void
    {
        config(['services.paystack.webhook_secret' => 'wh_sek_123']);

        $this->assertSame('wh_sek_123', PaystackClient::webhookSigningSecret());
        $this->assertTrue(PaystackClient::verifyWebhookSignature(
            '{"ok":1}',
            hash_hmac('sha512', '{"ok":1}', 'wh_sek_123'),
            'wh_sek_123',
        ));
        $this->assertFalse(PaystackClient::verifyWebhookSignature('{"ok":1}', 'bad', 'wh_sek_123'));
    }

    private function booking(int $amountCents): Booking
    {
        $template = CourseTemplate::query()->create([
            'title' => 'Applied',
            'slug' => 'applied-'.uniqid(),
            'base_price_cents' => $amountCents,
            'default_capacity' => 6,
            'is_active' => true,
        ]);
        $event = TrainingEvent::query()->create([
            'course_template_id' => $template->id,
            'starts_on' => now()->addWeeks(3)->toDateString(),
            'venue' => 'Range',
            'capacity' => 6,
            'seats_taken' => 1,
            'status' => TrainingEventStatus::Published,
        ]);

        return Booking::query()->create([
            'training_event_id' => $event->id,
            'customer_name' => 'Sam Shooter',
            'email' => 'sam@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'amount_cents' => $amountCents,
            'status' => BookingStatus::Pending,
            'hold_expires_at' => now()->addDays(3),
        ]);
    }

    private function order(int $totalCents): Order
    {
        $product = Product::query()->create([
            'name' => 'Range cap',
            'slug' => 'range-cap-'.uniqid(),
            'category' => 'Headwear',
            'price_cents' => $totalCents,
            'stock_qty' => 2,
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'customer_name' => 'Jane',
            'email' => 'jane@example.com',
            'subtotal_cents' => $totalCents,
            'shipping_cents' => 0,
            'status' => OrderStatus::Pending,
        ]);

        $order->orderItems()->create([
            'product_id' => $product->id,
            'name_snapshot' => $product->name,
            'price_cents_snapshot' => $totalCents,
            'qty' => 1,
        ]);

        return $order;
    }
}
