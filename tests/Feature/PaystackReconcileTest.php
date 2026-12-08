<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TrainingEventStatus;
use App\Models\Booking;
use App\Models\CourseTemplate;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\TrainingEvent;
use App\Services\Paystack\ReconcilePaystackPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The self-heal reconciler is TUP's safety net for the "Paystack
 * browser callback dropped, and TUP isn't the destination for the
 * Paystack account's single webhook URL" case. These tests verify:
 *
 *   - It only touches Pending Paystack payments with a gateway_ref.
 *   - It respects the min-age / max-age windows.
 *   - It runs MarkPaid when Paystack returns success.
 *   - It leaves the payment Pending when Paystack doesn't report success.
 *   - Running it twice against an already-paid payment is a no-op.
 */
class PaystackReconcileTest extends TestCase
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
            'paystack.subaccount_code' => 'ACCT_test',
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'subaccount',
        ]);

        Setting::put('paystack.subaccount_code', 'ACCT_test');
    }

    public function test_reconcile_marks_a_pending_payment_paid_when_paystack_returns_success(): void
    {
        Mail::fake();
        $this->fakeVerify('TU-B-OLD', status: 'success', amountCents: 185000);

        $booking = $this->bookingWithPendingPayment('TU-B-OLD', createdMinutesAgo: 20);

        $outcome = app(ReconcilePaystackPayments::class)
            ->reconcileOne($booking->payment()->first());

        $this->assertSame('paid', $outcome);
        $this->assertSame(PaymentStatus::Paid, $booking->payment()->first()->status);
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
    }

    public function test_reconcile_leaves_payment_pending_when_paystack_says_not_success(): void
    {
        Mail::fake();
        $this->fakeVerify('TU-B-OLD', status: 'failed');

        $booking = $this->bookingWithPendingPayment('TU-B-OLD', createdMinutesAgo: 20);

        $outcome = app(ReconcilePaystackPayments::class)
            ->reconcileOne($booking->payment()->first());

        $this->assertSame('pending', $outcome);
        $this->assertSame(PaymentStatus::Pending, $booking->payment()->first()->status);
        $this->assertSame(BookingStatus::Pending, $booking->fresh()->status);
    }

    public function test_reconcile_on_already_paid_payment_backfills_the_gateway_payload(): void
    {
        // A payment that was marked paid manually (e.g. tinker rescue
        // after a dropped browser callback) often has no gateway_payload
        // and therefore no fee/net data on the Payouts dashboard.
        // Running reconcileOne against it should re-verify with Paystack,
        // stash the payload, but NOT re-run MarkPaid (no duplicate emails).
        Mail::fake();
        $this->fakeVerify('TU-B-OLD', status: 'success');

        $booking = $this->bookingWithPendingPayment('TU-B-OLD', createdMinutesAgo: 20);
        $booking->payment()->first()->forceFill([
            'status' => PaymentStatus::Paid->value,
            'paid_at' => now(),
            'gateway_payload' => null,
        ])->save();

        $outcome = app(ReconcilePaystackPayments::class)
            ->reconcileOne($booking->payment()->first());

        $this->assertSame('paid', $outcome);

        $fresh = $booking->payment()->first();
        $this->assertSame(PaymentStatus::Paid, $fresh->status);
        $this->assertNotNull($fresh->gateway_payload, 'Payload should have been backfilled.');
        $this->assertSame('success', (string) ($fresh->gateway_payload['status'] ?? ''));

        // Paid-already path must not re-fire the owner / customer emails
        // that MarkPaid sends — otherwise every backfill spams Dirk.
        Mail::assertNothingQueued();
    }

    public function test_run_all_skips_payments_younger_than_the_min_age(): void
    {
        Http::fake();  // Any call fails the test.

        $this->bookingWithPendingPayment('TU-B-FRESH', createdMinutesAgo: 3);

        $summary = app(ReconcilePaystackPayments::class)->runAll();

        $this->assertSame(0, $summary['checked']);
        Http::assertNothingSent();
    }

    public function test_run_all_skips_payments_older_than_the_max_age(): void
    {
        Http::fake();

        $this->bookingWithPendingPayment('TU-B-ANCIENT', createdMinutesAgo: 60 * 24 * 10);

        $summary = app(ReconcilePaystackPayments::class)->runAll();

        $this->assertSame(0, $summary['checked']);
        Http::assertNothingSent();
    }

    public function test_run_all_processes_only_paystack_payments_in_the_window(): void
    {
        Mail::fake();
        $this->fakeVerify('TU-B-GOOD', status: 'success', amountCents: 185000);

        $good = $this->bookingWithPendingPayment('TU-B-GOOD', createdMinutesAgo: 20);
        $this->bookingWithPendingPayment('TU-B-FRESH', createdMinutesAgo: 3);

        // An EFT booking in the same age window — must be ignored.
        $event = $this->event();
        $eft = Booking::query()->create([
            'training_event_id' => $event->id,
            'first_name' => 'Eft',
            'last_name' => 'Payer',
            'customer_name' => 'Eft Payer',
            'email' => 'eft@example.com',
            'phone' => '0820000000',
            'seats' => 1,
            'amount_cents' => 185000,
            'status' => BookingStatus::Pending,
            'hold_expires_at' => now()->addHours(72),
        ]);
        $eft->payment()->create([
            'method' => PaymentMethod::Eft->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $eft->reference,
            'gateway_ref' => null,
            'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
        ]);

        $summary = app(ReconcilePaystackPayments::class)->runAll();

        $this->assertSame(1, $summary['checked']);
        $this->assertSame(1, $summary['marked_paid']);
        $this->assertContains('TU-B-GOOD', $summary['newly_paid_references']);
        $this->assertSame(BookingStatus::Confirmed, $good->fresh()->status);
    }

    public function test_command_prints_a_summary(): void
    {
        Mail::fake();
        $this->fakeVerify('TU-B-GOOD', status: 'success', amountCents: 185000);
        $this->bookingWithPendingPayment('TU-B-GOOD', createdMinutesAgo: 20);

        $this->artisan('paystack:reconcile-pending')
            ->expectsOutputToContain('1 paid')
            ->assertExitCode(0);
    }

    /* ----- helpers ---------------------------------------------------- */

    private function fakeVerify(string $reference, string $status = 'success', int $amountCents = 185000): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/'.urlencode($reference) => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'id' => 999_111,
                    'status' => $status,
                    'reference' => $reference,
                    'amount' => $amountCents,
                    'currency' => 'ZAR',
                    'fees' => 711,
                    'transaction_charge' => 0,
                    'paid_at' => now()->toIso8601String(),
                    'subaccount' => ['subaccount_code' => 'ACCT_test'],
                    'customer' => ['email' => 'buyer@example.com'],
                ],
            ]),
        ]);
    }

    private function bookingWithPendingPayment(string $reference, int $createdMinutesAgo): Booking
    {
        $event = $this->event();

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
            'reference' => $reference,
        ]);

        $payment = $booking->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => 185000,
            'status' => PaymentStatus::Pending->value,
            'reference' => $reference,
            'gateway_ref' => 'AC_TEST',
        ]);
        // Backdate created_at to simulate aging.
        $payment->forceFill([
            'created_at' => now()->subMinutes($createdMinutesAgo),
            'updated_at' => now()->subMinutes($createdMinutesAgo),
        ])->save();

        return $booking->refresh();
    }

    private function event(): TrainingEvent
    {
        $template = CourseTemplate::query()->create([
            'title' => 'Tune Up Drills',
            'slug' => 'tune-up-drills-'.uniqid(),
            'base_price_cents' => 185000,
            'default_capacity' => 10,
            'is_active' => true,
        ]);

        return TrainingEvent::query()->create([
            'course_template_id' => $template->id,
            'starts_on' => now()->addDays(14)->toDateString(),
            'venue' => 'Private range',
            'capacity' => 10,
            'seats_taken' => 0,
            'status' => TrainingEventStatus::Published,
        ]);
    }
}
