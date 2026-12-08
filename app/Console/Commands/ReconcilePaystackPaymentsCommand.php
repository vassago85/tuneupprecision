<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Paystack\ReconcilePaystackPayments;
use App\Support\PaystackSettings;
use Illuminate\Console\Command;

/**
 * Self-heal every Pending Paystack payment that already has a Paystack
 * reference. Catches payments where the browser callback was dropped
 * and no webhook was configured to back it up.
 *
 * Scheduled every 5 minutes by routes/console.php.
 */
class ReconcilePaystackPaymentsCommand extends Command
{
    protected $signature = 'paystack:reconcile-pending';

    protected $description = 'Verify every Pending Paystack payment with Paystack and mark paid where appropriate.';

    public function handle(ReconcilePaystackPayments $reconciler): int
    {
        if (! PaystackSettings::enabled()) {
            $this->warn('Paystack is not configured. Nothing to reconcile.');

            return self::SUCCESS;
        }

        $summary = $reconciler->runAll();

        $this->info(sprintf(
            'Reconciled %d pending Paystack payment(s): %d paid, %d still pending, %d error(s).',
            $summary['checked'],
            $summary['marked_paid'],
            $summary['still_pending'],
            $summary['errors'],
        ));

        foreach ($summary['newly_paid_references'] as $reference) {
            $this->line("  → Marked paid: {$reference}");
        }

        return self::SUCCESS;
    }
}
