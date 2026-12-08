<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TrainingEventStatus;
use App\Mail\BookingPaidOwnerAlert;
use App\Mail\OrderPaidOwnerAlert;
use App\Models\Booking;
use App\Models\CourseTemplate;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Models\Product;
use App\Models\TrainingEvent;
use App\Models\User;
use App\Services\Accounts\CreateCustomerAccount;
use App\Support\OwnerInbox;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Covers the pre-go-live asks:
 *   - Dirk gets a notification when a booking or order is paid.
 *   - The booking + checkout forms collect first and last name separately.
 *   - Opting in to account creation builds a User and emails a
 *     set-your-password link (silently skipped if the email already exists).
 *   - `paystack:clear-test-data` wipes Paystack payments + settlements
 *     and resets the linked bookings/orders.
 */
class GoLivePrepTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------------ */
    /* Dirk gets notified when money lands                                 */
    /* ------------------------------------------------------------------ */

    public function test_marking_a_booking_paid_queues_an_owner_alert_to_dirk(): void
    {
        Mail::fake();

        $booking = $this->booking(amountCents: 185000);
        $payment = $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $booking->reference,
        ]);

        app(\App\Actions\MarkPaid::class)->handle($payment);

        Mail::assertQueued(BookingPaidOwnerAlert::class, function (BookingPaidOwnerAlert $mail) use ($booking): bool {
            return $mail->booking->is($booking)
                && $mail->hasTo(OwnerInbox::email());
        });
    }

    public function test_marking_an_order_paid_queues_an_owner_alert_to_dirk(): void
    {
        Mail::fake();

        $product = Product::query()->create([
            'name' => 'Range cap', 'slug' => 'range-cap-'.uniqid(), 'category' => 'Headwear',
            'price_cents' => 32000, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'customer_name' => 'Jane Buyer',
            'email' => 'jane@example.com',
            'subtotal_cents' => 32000,
            'shipping_cents' => 0,
            'status' => OrderStatus::Pending,
        ]);
        $order->orderItems()->create([
            'product_id' => $product->id,
            'name_snapshot' => 'Range cap',
            'price_cents_snapshot' => 32000,
            'qty' => 1,
        ]);
        $payment = $order->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 32000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $order->reference,
        ]);

        app(\App\Actions\MarkPaid::class)->handle($payment);

        Mail::assertQueued(OrderPaidOwnerAlert::class, function (OrderPaidOwnerAlert $mail) use ($order): bool {
            return $mail->order->is($order)
                && $mail->hasTo(OwnerInbox::email());
        });
    }

    /* ------------------------------------------------------------------ */
    /* First and last name on the booking/checkout forms                   */
    /* ------------------------------------------------------------------ */

    public function test_booking_requires_first_and_last_name_and_stores_both(): void
    {
        Mail::fake();

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), [
            'first_name' => 'Dirk',
            'last_name' => 'Pio',
            'email' => 'dirk@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
        ])->assertRedirect(route('bookings.confirmed'));

        $booking = Booking::query()->firstOrFail();

        $this->assertSame('Dirk', $booking->first_name);
        $this->assertSame('Pio', $booking->last_name);
        $this->assertSame('Dirk Pio', $booking->customer_name, 'customer_name must be derived from first + last for backwards compat.');
    }

    public function test_booking_form_rejects_missing_first_or_last_name(): void
    {
        $event = $this->event();

        $this->post(route('bookings.store', $event), [
            'ts' => now()->timestamp - 10,
            'email' => 'x@example.com',
        ])->assertSessionHasErrors(['first_name', 'last_name']);
    }

    /* ------------------------------------------------------------------ */
    /* De-duplicate: same (event, email) must not create a second booking */
    /* ------------------------------------------------------------------ */

    public function test_submitting_twice_for_the_same_event_and_email_re_uses_the_existing_booking(): void
    {
        Mail::fake();
        $event = $this->event(['price_cents' => 185000]);

        $payload = [
            'first_name' => 'Repeat',
            'last_name' => 'Customer',
            'email' => 'repeat@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
        ];

        $this->post(route('bookings.store', $event), $payload)
            ->assertRedirect(route('bookings.confirmed'));

        $this->assertSame(1, Booking::query()->count());
        $first = Booking::query()->first();

        // Submit again with the same email.
        $this->post(route('bookings.store', $event), $payload + ['ts' => now()->timestamp - 10])
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionHas('booking.confirmation', $first->id)
            ->assertSessionHas('booking.duplicate', true);

        $this->assertSame(1, Booking::query()->count(), 'A second booking must not be created.');
    }

    public function test_dedupe_is_case_insensitive_on_email(): void
    {
        Mail::fake();
        $event = $this->event(['price_cents' => 185000]);

        $base = [
            'first_name' => 'Repeat',
            'last_name' => 'Customer',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
        ];

        $this->post(route('bookings.store', $event), $base + ['email' => 'mixed@example.com'])
            ->assertRedirect(route('bookings.confirmed'));

        $this->post(route('bookings.store', $event), $base + ['email' => 'MIXED@Example.COM', 'ts' => now()->timestamp - 10])
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionHas('booking.duplicate', true);

        $this->assertSame(1, Booking::query()->count());
    }

    public function test_dedupe_only_applies_within_the_same_event(): void
    {
        Mail::fake();
        $firstEvent = $this->event(['price_cents' => 185000]);
        $secondEvent = $this->event(['price_cents' => 185000]);

        $base = [
            'first_name' => 'Repeat',
            'last_name' => 'Customer',
            'email' => 'repeat@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'pay_method' => 'eft',
        ];

        $this->post(route('bookings.store', $firstEvent), $base + ['ts' => now()->timestamp - 10])
            ->assertRedirect(route('bookings.confirmed'));

        // Different event, same email — must be allowed.
        $this->post(route('bookings.store', $secondEvent), $base + ['ts' => now()->timestamp - 10])
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionMissing('booking.duplicate');

        $this->assertSame(2, Booking::query()->count());
    }

    public function test_dedupe_ignores_cancelled_bookings(): void
    {
        Mail::fake();
        $event = $this->event(['price_cents' => 185000]);

        // Seed a cancelled booking for the same (event, email).
        Booking::query()->create([
            'training_event_id' => $event->id,
            'first_name' => 'Was',
            'last_name' => 'Cancelled',
            'customer_name' => 'Was Cancelled',
            'email' => 'repeat@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'amount_cents' => 185000,
            'status' => BookingStatus::Cancelled,
            'hold_expires_at' => null,
        ]);

        $this->post(route('bookings.store', $event), [
            'first_name' => 'Repeat',
            'last_name' => 'Customer',
            'email' => 'repeat@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
        ])
            ->assertRedirect(route('bookings.confirmed'))
            ->assertSessionMissing('booking.duplicate');

        $this->assertSame(2, Booking::query()->count(), 'A new booking must be created when the existing one was cancelled.');
    }

    /* ------------------------------------------------------------------ */
    /* Cascade cleanup when a booking / order is deleted                   */
    /* ------------------------------------------------------------------ */

    public function test_deleting_a_pending_booking_releases_seats_and_removes_its_payment(): void
    {
        $event = $this->event(['capacity' => 10, 'seats_taken' => 1, 'price_cents' => 185000]);

        $booking = Booking::query()->create([
            'training_event_id' => $event->id,
            'first_name' => 'Abandoned',
            'last_name' => 'Customer',
            'customer_name' => 'Abandoned Customer',
            'email' => 'abandoned@example.com',
            'phone' => '0820000000',
            'seats' => 2,
            'amount_cents' => 370000,
            'status' => BookingStatus::Pending,
            'hold_expires_at' => now()->addHours(72),
            'reference' => 'TU-B-999001',
        ]);

        // A Paystack payment the customer started but never finished —
        // this is the exact shape the reconciler keeps re-probing.
        Payment::query()->create([
            'payable_type' => Booking::class,
            'payable_id' => $booking->id,
            'reference' => $booking->reference,
            'amount_cents' => $booking->amount_cents,
            'method' => PaymentMethod::Paystack,
            'status' => PaymentStatus::Pending,
        ]);

        $event->increment('seats_taken', 2);
        $event->refresh();
        $this->assertSame(3, (int) $event->seats_taken);
        $this->assertSame(1, Payment::query()->count());

        $booking->delete();

        $event->refresh();
        $this->assertSame(1, (int) $event->seats_taken, 'Seats should be released on booking delete.');
        $this->assertSame(0, Payment::query()->count(), 'Payment row should cascade with the booking.');
    }

    public function test_deleting_an_order_removes_its_payment(): void
    {
        $order = Order::query()->create([
            'reference' => 'TU-S-999001',
            'first_name' => 'Abandoned',
            'last_name' => 'Shopper',
            'customer_name' => 'Abandoned Shopper',
            'email' => 'cartabandoned@example.com',
            'phone' => '0820000000',
            'address_line_1' => '1 Range Rd',
            'city' => 'Hartbeespoort',
            'province' => 'North West',
            'postal_code' => '0216',
            'subtotal_cents' => 32000,
            'shipping_cents' => 0,
            'status' => OrderStatus::Pending,
        ]);

        Payment::query()->create([
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'reference' => $order->reference,
            'amount_cents' => $order->subtotal_cents,
            'method' => PaymentMethod::Paystack,
            'status' => PaymentStatus::Pending,
        ]);

        $this->assertSame(1, Payment::query()->count());

        $order->delete();

        $this->assertSame(0, Payment::query()->count(), 'Payment row should cascade with the order.');
    }

    /* ------------------------------------------------------------------ */
    /* Opt-in account creation                                             */
    /* ------------------------------------------------------------------ */

    public function test_create_account_checkbox_creates_a_user_and_sends_reset_link(): void
    {
        Mail::fake();
        Notification::fake();

        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), [
            'first_name' => 'New',
            'last_name' => 'Customer',
            'email' => 'brand.new@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
            'create_account' => '1',
        ])->assertRedirect(route('bookings.confirmed'));

        $user = User::query()->where('email', 'brand.new@example.com')->first();

        $this->assertNotNull($user, 'A user should be created when create_account is ticked.');
        $this->assertSame('New Customer', $user->name);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_account_creation_silently_skips_when_the_email_already_exists(): void
    {
        Mail::fake();
        Notification::fake();

        $existing = User::factory()->create([
            'email' => 'already@example.com',
            'name' => 'Already Signed Up',
        ]);
        $event = $this->event(['price_cents' => 185000]);

        $this->post(route('bookings.store', $event), [
            'first_name' => 'New',
            'last_name' => 'Attempt',
            'email' => 'already@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'terms' => '1',
            'ts' => now()->timestamp - 10,
            'pay_method' => 'eft',
            'create_account' => '1',
        ])->assertRedirect(route('bookings.confirmed'));

        $this->assertSame(1, User::query()->where('email', 'already@example.com')->count(), 'Must not create a duplicate user.');
        $this->assertSame('Already Signed Up', $existing->fresh()->name, 'The existing user name must not be touched.');

        Notification::assertNotSentTo($existing, ResetPassword::class);
    }

    public function test_create_customer_account_service_returns_null_for_duplicate_email(): void
    {
        $existing = User::factory()->create(['email' => 'dupe@example.com']);

        $result = app(CreateCustomerAccount::class)->createIfNew('dupe@example.com', 'Duplicate');

        $this->assertNull($result);
        $this->assertSame(1, User::query()->where('email', 'dupe@example.com')->count());
    }

    /* ------------------------------------------------------------------ */
    /* paystack:clear-test-data command                                    */
    /* ------------------------------------------------------------------ */

    public function test_clear_test_data_requires_force_flag(): void
    {
        $this->artisan('paystack:clear-test-data')
            ->expectsOutputToContain('Re-run with --force')
            ->assertExitCode(1);
    }

    public function test_clear_test_data_wipes_paystack_payments_bookings_orders_and_recounts_seats(): void
    {
        // A Paystack-paid booking that occupied a seat.
        $booking = $this->booking(amountCents: 185000);
        $event = $booking->trainingEvent;
        $event->update(['seats_taken' => 1]);  // PlaceBooking would have done this.
        $booking->update(['status' => BookingStatus::Confirmed, 'hold_expires_at' => null]);
        $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Paid->value,
            'reference' => $booking->reference,
            'paid_at' => now(),
        ]);

        // A Paystack-paid shop order (stock already decremented by MarkPaid).
        $product = Product::query()->create([
            'name' => 'Range cap', 'slug' => 'range-cap-'.uniqid(), 'category' => 'Headwear',
            'price_cents' => 32000, 'stock_qty' => 8, 'is_active' => true, // 10 - 2 sold
        ]);
        $order = Order::query()->create([
            'customer_name' => 'Jane',
            'email' => 'jane@example.com',
            'subtotal_cents' => 64000,
            'shipping_cents' => 0,
            'status' => OrderStatus::Paid,
        ]);
        $order->orderItems()->create([
            'product_id' => $product->id,
            'name_snapshot' => 'Range cap',
            'price_cents_snapshot' => 32000,
            'qty' => 2,
        ]);
        $order->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 64000,
            'status' => PaymentStatus::Paid->value,
            'reference' => $order->reference,
            'paid_at' => now(),
        ]);

        // One settled batch.
        PaystackSettlement::query()->create([
            'paystack_id' => 777,
            'status' => 'success',
            'total_amount_cents' => 249000,
            'total_fees_cents' => 5000,
            'effective_amount_cents' => 244000,
            'transactions_count' => 2,
            'settlement_date' => now()->toDateString(),
        ]);

        $bookingId = $booking->id;
        $orderId = $order->id;

        $this->artisan('paystack:clear-test-data', ['--force' => true])
            ->assertExitCode(0);

        // Payments, settlements, bookings and orders are all gone.
        $this->assertSame(0, Payment::query()->where('method', PaymentMethod::Paystack->value)->count());
        $this->assertSame(0, PaystackSettlement::query()->count());
        $this->assertNull(Booking::query()->find($bookingId), 'Linked booking must be deleted, not reset.');
        $this->assertNull(Order::query()->find($orderId), 'Linked order must be deleted, not reset.');

        // Stock is back.
        $product->refresh();
        $this->assertSame(10, (int) $product->stock_qty, 'Stock decremented on paid must be restored on clear.');

        // Event seats_taken is now 0 (no bookings left on the event).
        $event->refresh();
        $this->assertSame(0, (int) $event->seats_taken, 'Event seats_taken must be recounted to zero when bookings are deleted.');
    }

    public function test_clear_test_data_reconciles_orphan_seats_taken_on_events(): void
    {
        // Simulate seed data: an event that thinks seats are taken but has
        // zero bookings on the books.
        $event = $this->event();
        $event->update(['seats_taken' => 4]);

        $this->assertSame(0, Booking::query()->where('training_event_id', $event->id)->count());

        $this->artisan('paystack:clear-test-data', ['--force' => true])
            ->assertExitCode(0);

        $event->refresh();
        $this->assertSame(0, (int) $event->seats_taken, 'Orphan seats_taken on events with no bookings must be reset to 0.');
    }

    public function test_clear_test_data_leaves_eft_bookings_and_their_seats_alone(): void
    {
        $booking = $this->booking(amountCents: 185000);
        $event = $booking->trainingEvent;
        $event->update(['seats_taken' => 1]);  // Real EFT booking holds the seat.
        $booking->payment()->create([
            'method' => PaymentMethod::Eft->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Paid->value,
            'reference' => $booking->reference,
        ]);

        $this->artisan('paystack:clear-test-data', ['--force' => true])
            ->assertExitCode(0);

        $this->assertNotNull(Booking::query()->find($booking->id), 'EFT bookings must survive the clear.');
        $event->refresh();
        $this->assertSame(1, (int) $event->seats_taken, 'EFT-held seats must stay reserved after the clear.');
    }

    /* ----- helpers ---------------------------------------------------- */

    private function booking(int $amountCents): Booking
    {
        $event = $this->event(['price_cents' => $amountCents]);

        return Booking::query()->create([
            'training_event_id' => $event->id,
            'first_name' => 'Sam',
            'last_name' => 'Shooter',
            'customer_name' => 'Sam Shooter',
            'email' => 'sam@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'amount_cents' => $amountCents,
            'status' => BookingStatus::Pending,
            'hold_expires_at' => now()->addDays(3),
        ]);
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
}
