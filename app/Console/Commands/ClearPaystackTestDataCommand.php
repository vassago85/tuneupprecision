<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Models\TrainingEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Wipe every Paystack payment + settlement + the bookings and orders
 * they created, so the live account starts from a clean slate.
 *
 * What the command does, in one transaction:
 *   1. For each Paystack-linked order: restore stock, delete the order.
 *   2. For each Paystack-linked booking: delete the booking.
 *   3. Delete the Paystack payments themselves.
 *   4. Delete all paystack_settlements rows.
 *   5. Recalculate seats_taken on every training event from the sum of
 *      the remaining bookings (anything that's not Cancelled). This
 *      zeros out orphan seat counts that were left behind by seed data
 *      or by test bookings that had already been deleted some other way.
 *
 * Non-Paystack payments (EFT, etc.) and their bookings/orders are left
 * completely alone.
 *
 * Requires --force to run, even locally — this is destructive and
 * irreversible without a DB restore.
 */
class ClearPaystackTestDataCommand extends Command
{
    protected $signature = 'paystack:clear-test-data
                            {--force : Required. Confirms you really want to wipe Paystack payment history and bookings.}';

    protected $description = 'Delete all Paystack payments + settlements and the bookings/orders they created, then recount event seats.';

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('This command is destructive. Re-run with --force to proceed.');

            return self::FAILURE;
        }

        $summary = DB::transaction(function (): array {
            $paystackPayments = Payment::query()
                ->where('method', PaymentMethod::Paystack->value)
                ->get();

            $bookingsDeleted = 0;
            $ordersDeleted = 0;
            $stockRestored = 0;

            foreach ($paystackPayments as $payment) {
                $payable = $payment->payable()->first();

                if ($payable instanceof Booking) {
                    $payable->delete();
                    $bookingsDeleted++;
                }

                if ($payable instanceof Order) {
                    $payable->loadMissing('orderItems.product');
                    foreach ($payable->orderItems as $item) {
                        if ($item->product !== null) {
                            $item->product->increment('stock_qty', (int) $item->qty);
                            $stockRestored += (int) $item->qty;
                        }
                    }
                    $payable->delete();
                    $ordersDeleted++;
                }

                $payment->delete();
            }

            $settlementsDeleted = PaystackSettlement::query()->delete();

            // Recount seats_taken from what's actually on the books.
            // Any booking that's not explicitly Cancelled counts as a
            // reserved seat (Pending, Confirmed, Paid, ...).
            $eventsRecounted = 0;
            TrainingEvent::query()->chunkById(200, function ($events) use (&$eventsRecounted): void {
                foreach ($events as $event) {
                    $actual = (int) Booking::query()
                        ->where('training_event_id', $event->id)
                        ->where('status', '!=', BookingStatus::Cancelled->value)
                        ->sum('seats');

                    if ((int) $event->seats_taken !== $actual) {
                        $event->update(['seats_taken' => $actual]);
                        $eventsRecounted++;
                    }
                }
            });

            return [
                'payments_deleted' => $paystackPayments->count(),
                'bookings_deleted' => $bookingsDeleted,
                'orders_deleted' => $ordersDeleted,
                'stock_restored' => $stockRestored,
                'settlements_deleted' => $settlementsDeleted,
                'events_recounted' => $eventsRecounted,
            ];
        });

        $this->info('Paystack test data cleared:');
        $this->line("  Payments deleted:     {$summary['payments_deleted']}");
        $this->line("  Settlements deleted:  {$summary['settlements_deleted']}");
        $this->line("  Bookings deleted:     {$summary['bookings_deleted']}");
        $this->line("  Orders deleted:       {$summary['orders_deleted']} (stock restored)");
        $this->line("  Stock units restored: {$summary['stock_restored']}");
        $this->line("  Events reseated:      {$summary['events_recounted']}");

        return self::SUCCESS;
    }
}
