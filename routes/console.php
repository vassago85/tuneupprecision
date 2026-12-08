<?php

use App\Models\EmailLog;
use Illuminate\Support\Facades\Schedule;

// Free seats from expired booking holds every 15 minutes.
Schedule::command('bookings:release-holds')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [EmailLog::class]])
    ->daily();

// Pull Paystack settlement batches (and link to Payment rows) daily at
// 06:00 — a couple hours after Paystack's T+1 settlement run so the
// previous day's payout to Dirk is already settled when we fetch it.
Schedule::command('payouts:sync')
    ->dailyAt('06:00')
    ->withoutOverlapping();

// Self-heal for Paystack payments where the browser callback was
// dropped (customer closed the tab, flaky mobile, etc.) and we have no
// webhook URL configured either — TUP is a subaccount under a Paystack
// account whose single webhook URL lives elsewhere, so this reconciler
// is the primary safety net. MarkPaid is idempotent so running every
// 5 minutes against the same payments is harmless.
Schedule::command('paystack:reconcile-pending')
    ->everyFiveMinutes()
    ->withoutOverlapping();
