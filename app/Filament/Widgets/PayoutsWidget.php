<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\Pages\PayoutLedger;
use App\Models\Payment;
use App\Support\Money;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/**
 * Current-month Paystack payout summary on the admin Dashboard: gross
 * collected, Paystack fees, net to subaccount, and what's still awaiting
 * settlement. Links straight to the full Payouts page.
 */
class PayoutsWidget extends Widget
{
    protected static bool $isLazy = false;

    // Sits directly below the KPI stats row so the two numeric strips read
    // as a single financial overview.
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.payouts-widget';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $from = Carbon::now()->startOfMonth();
        $to = Carbon::now()->endOfMonth();

        $payments = Payment::query()
            ->where('method', PaymentMethod::Paystack)
            ->where('status', PaymentStatus::Paid)
            ->whereBetween('paid_at', [$from, $to])
            ->get();

        $gross = 0;
        $fees = 0;
        $net = 0;
        $pending = 0;

        foreach ($payments as $payment) {
            $gross += (int) $payment->amount_cents;
            $fees += $payment->paystackFeeCents();
            $thisNet = $payment->netToSubaccountCents();
            $net += $thisNet;

            if ($payment->paystack_settlement_id === null) {
                $pending += $thisNet;
            }
        }

        return [
            'month' => $from->format('F Y'),
            'count' => $payments->count(),
            'gross' => Money::format($gross),
            'fees' => Money::format($fees),
            'net' => Money::format($net),
            'pending' => Money::format($pending),
            'pending_cents' => $pending,
            'url' => PayoutLedger::getUrl(),
        ];
    }
}
