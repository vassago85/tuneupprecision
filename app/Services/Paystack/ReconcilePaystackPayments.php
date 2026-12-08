<?php

declare(strict_types=1);

namespace App\Services\Paystack;

use App\Actions\MarkPaid;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Self-heal for Paystack payments whose browser callback was never
 * fired (customer closed the tab, flaky mobile, etc.) and for which we
 * don't have a webhook configured either.
 *
 * Walks Pending Paystack payments that have already been initialized
 * (gateway_ref set), asks Paystack whether the transaction actually
 * succeeded, and runs MarkPaid when it did. MarkPaid is idempotent so
 * running this repeatedly against the same payment is safe.
 *
 * Scheduled every 5 minutes by routes/console.php. Also used by the
 * per-row "Verify with Paystack" button in Filament.
 */
final class ReconcilePaystackPayments
{
    /**
     * Payments created within this window are ignored — we give the
     * customer time to actually complete the Paystack flow before we
     * start pinging verify.
     */
    public const int MIN_AGE_MINUTES = 10;

    /**
     * Beyond this, a Pending payment is almost certainly abandoned.
     * Reconciling every 5 min for weeks is wasteful (and the hold on
     * the booking will have expired long before).
     */
    public const int MAX_AGE_HOURS = 72;

    public function __construct(
        private readonly PaystackClient $client,
        private readonly MarkPaid $markPaid,
    ) {}

    /**
     * Reconcile every eligible Pending payment. Returns a summary.
     *
     * @return array{checked: int, marked_paid: int, still_pending: int, errors: int, newly_paid_references: list<string>}
     */
    public function runAll(): array
    {
        $summary = [
            'checked' => 0,
            'marked_paid' => 0,
            'still_pending' => 0,
            'errors' => 0,
            'newly_paid_references' => [],
        ];

        $this->eligibleQuery()->chunkById(50, function ($payments) use (&$summary): void {
            foreach ($payments as $payment) {
                $summary['checked']++;
                $outcome = $this->reconcileOne($payment);

                match ($outcome) {
                    'paid' => $summary['newly_paid_references'][] = $payment->reference,
                    'pending' => $summary['still_pending']++,
                    'error' => $summary['errors']++,
                };

                if ($outcome === 'paid') {
                    $summary['marked_paid']++;
                }
            }
        });

        return $summary;
    }

    /**
     * Reconcile a single payment (e.g. from the "Verify with Paystack"
     * button in admin). Returns 'paid' when Paystack reports success and
     * we marked it paid, 'pending' when Paystack still has no success
     * record, 'error' when something went wrong talking to Paystack.
     */
    public function reconcileOne(Payment $payment): string
    {
        if ($payment->method !== PaymentMethod::Paystack) {
            return 'pending';
        }

        if ($payment->reference === null || $payment->reference === '') {
            return 'pending';
        }

        try {
            $verified = $this->client->verifyTransaction($payment->reference);
        } catch (Throwable $exception) {
            Log::warning('paystack.reconcile.verify_failed', [
                'reference' => $payment->reference,
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);

            return 'error';
        }

        $status = (string) ($verified['status'] ?? '');

        // Stash the verify payload regardless of status. This is what
        // feeds paystackFeeCents() / platformFeeCents() / the Payouts
        // widget on the dashboard. Called against an already-paid
        // payment, this becomes the backfill path for payments that
        // were marked paid manually (e.g. tinker rescue) without ever
        // having a Paystack payload attached.
        $payment->forceFill([
            'gateway_payload' => $verified,
            'gateway_ref' => (string) ($verified['id'] ?? $payment->gateway_ref) ?: null,
        ])->save();

        if ($status !== 'success') {
            return 'pending';
        }

        // Already paid — backfill-only call, no need to run MarkPaid
        // again (idempotent anyway, but this avoids re-sending emails).
        if ($payment->status === PaymentStatus::Paid) {
            return 'paid';
        }

        $this->markPaid->handle($payment->refresh());

        Log::info('paystack.reconcile.marked_paid', [
            'reference' => $payment->reference,
            'payment_id' => $payment->id,
            'payable_type' => $payment->payable_type,
            'payable_id' => $payment->payable_id,
        ]);

        return 'paid';
    }

    /**
     * Pending Paystack payments eligible for reconciliation.
     *
     * @return Builder<Payment>
     */
    public function eligibleQuery(): Builder
    {
        $minAge = Carbon::now()->subMinutes(self::MIN_AGE_MINUTES);
        $maxAge = Carbon::now()->subHours(self::MAX_AGE_HOURS);

        return Payment::query()
            ->where('method', PaymentMethod::Paystack)
            ->where('status', PaymentStatus::Pending)
            ->whereNotNull('gateway_ref')
            ->where('created_at', '<=', $minAge)
            ->where('created_at', '>=', $maxAge);
    }
}
