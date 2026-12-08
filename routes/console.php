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
