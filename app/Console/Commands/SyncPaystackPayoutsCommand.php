<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Paystack\SyncPaystackSettlements;
use App\Support\PaystackSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class SyncPaystackPayoutsCommand extends Command
{
    protected $signature = 'payouts:sync
                            {--days=60 : How many days back to sync (default: 60)}
                            {--from= : Explicit start date (YYYY-MM-DD). Overrides --days.}
                            {--to= : Explicit end date (YYYY-MM-DD). Defaults to today.}';

    protected $description = 'Pull settlement batches from Paystack and link them to local Payment rows.';

    public function handle(SyncPaystackSettlements $sync): int
    {
        if (! PaystackSettings::enabled()) {
            $this->warn('Paystack is not configured (no secret key or subaccount). Nothing to sync.');

            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $from = $this->option('from')
            ? CarbonImmutable::parse((string) $this->option('from'))->startOfDay()
            : CarbonImmutable::now()->subDays($days)->startOfDay();
        $to = $this->option('to')
            ? CarbonImmutable::parse((string) $this->option('to'))->endOfDay()
            : CarbonImmutable::now()->endOfDay();

        $this->info("Syncing Paystack settlements from {$from->toDateString()} to {$to->toDateString()}…");

        try {
            $result = $sync->run($from, $to);
        } catch (Throwable $exception) {
            $this->error('Settlement sync failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->line("  Settlements synced:          {$result['settlements_synced']}");
        $this->line("  Transactions linked:         {$result['transactions_linked']}");
        $this->line("  Pending payout alerts sent:  {$result['pending_notifications_sent']}");

        return self::SUCCESS;
    }
}
