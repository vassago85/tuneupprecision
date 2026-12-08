<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Services\Paystack\SyncPaystackSettlements;
use App\Support\Money;
use App\Support\PaystackSettings;
use BackedEnum;
use Carbon\CarbonImmutable;
// NOTE: no navigation group — Payouts is a top-level nav item.

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Admin dashboard that answers: "how much did Dirk earn, how much did
 * Paystack take, how much actually landed in his bank, and are we
 * reconciled?"
 *
 * Three sections:
 *   1. Summary cards for the selected month (gross, fees, net, settled).
 *   2. Per-transaction ledger (every paid Paystack payment that month).
 *   3. Settlement log — the Paystack-side batches, synced via the
 *      `payouts:sync` command.
 */
class PayoutLedger extends Page
{
    protected string $view = 'filament.pages.payout-ledger';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    // Pinned to the top of the sidebar (right under Dashboard) so Dirk
    // can reach his payout dashboard in one click. No navigation group —
    // this is a top-level destination, not buried under "Finance".
    protected static ?int $navigationSort = -1;

    protected static ?string $navigationLabel = 'Payouts';

    protected static ?string $title = 'Payouts & reconciliation';

    public string $selectedMonth; // YYYY-MM

    public function mount(): void
    {
        $this->selectedMonth = now()->format('Y-m');
    }

    public function getHeading(): string|Htmlable
    {
        return 'Payouts & reconciliation';
    }

    /**
     * Header action: sync settlements from Paystack on demand.
     *
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync')
                ->label('Sync settlements from Paystack')
                ->icon(Heroicon::ArrowPath)
                ->color('primary')
                ->action(function (SyncPaystackSettlements $sync): void {
                    if (! PaystackSettings::enabled()) {
                        Notification::make()
                            ->title('Paystack is not configured')
                            ->body('Set the secret key and subaccount on the Paystack settings page first.')
                            ->warning()
                            ->send();

                        return;
                    }

                    try {
                        $result = $sync->run();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Sync failed')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Settlements synced')
                        ->body(sprintf(
                            '%d settlement%s pulled, %d transaction%s linked, %d payout alert%s sent (%s to %s).',
                            $result['settlements_synced'],
                            $result['settlements_synced'] === 1 ? '' : 's',
                            $result['transactions_linked'],
                            $result['transactions_linked'] === 1 ? '' : 's',
                            $result['pending_notifications_sent'],
                            $result['pending_notifications_sent'] === 1 ? '' : 's',
                            $result['from'],
                            $result['to'],
                        ))
                        ->success()
                        ->send();
                }),

            Action::make('exportCsv')
                ->label('Export month as CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn () => $this->exportCsv()),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* View data                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        [$from, $to] = $this->monthWindow();

        $payments = $this->paymentsFor($from, $to);
        $summary = $this->summarize($payments);
        $settlements = $this->settlementsFor($from, $to);

        return [
            'months' => $this->availableMonths(),
            'selectedMonth' => $this->selectedMonth,
            'summary' => $summary,
            'payments' => $payments,
            'settlements' => $settlements,
        ];
    }

    /**
     * @return array<string, string>  YYYY-MM => "Month YYYY"
     */
    protected function availableMonths(): array
    {
        $months = [];
        $cursor = now()->startOfMonth();

        // Current month + the previous 11.
        for ($i = 0; $i < 12; $i++) {
            $months[$cursor->format('Y-m')] = $cursor->format('F Y');
            $cursor->subMonth();
        }

        return $months;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function monthWindow(): array
    {
        try {
            $start = CarbonImmutable::createFromFormat('Y-m', $this->selectedMonth)->startOfMonth();
        } catch (Throwable) {
            $start = CarbonImmutable::now()->startOfMonth();
        }

        return [$start, $start->endOfMonth()];
    }

    /**
     * @return Collection<int, Payment>
     */
    protected function paymentsFor(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Payment::query()
            ->with(['payable', 'paystackSettlement'])
            ->where('status', PaymentStatus::Paid)
            ->whereBetween('paid_at', [$from, $to])
            ->orderByDesc('paid_at')
            ->get();
    }

    /**
     * @param  Collection<int, Payment>  $payments
     * @return array<string, mixed>
     */
    protected function summarize(Collection $payments): array
    {
        $gross = 0;
        $fees = 0;
        $platformFees = 0;
        $net = 0;
        $settled = 0;
        $pendingSettlement = 0;

        foreach ($payments as $payment) {
            $gross += (int) $payment->amount_cents;
            $fees += $payment->paystackFeeCents();
            $platformFees += $payment->platformFeeCents();
            $net += $payment->netToSubaccountCents();

            if ($payment->paystack_settlement_id !== null) {
                $settled += $payment->netToSubaccountCents();
            } else {
                $pendingSettlement += $payment->netToSubaccountCents();
            }
        }

        return [
            'transactions' => $payments->count(),
            'gross_cents' => $gross,
            'fees_cents' => $fees,
            'platform_fees_cents' => $platformFees,
            'net_cents' => $net,
            'settled_cents' => $settled,
            'pending_cents' => $pendingSettlement,
            'gross' => Money::format($gross),
            'fees' => Money::format($fees),
            'platform_fees' => Money::format($platformFees),
            'net' => Money::format($net),
            'settled' => Money::format($settled),
            'pending' => Money::format($pendingSettlement),
        ];
    }

    /**
     * @return Collection<int, PaystackSettlement>
     */
    protected function settlementsFor(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return PaystackSettlement::query()
            ->whereBetween('settlement_date', [$from->toDateString(), $to->toDateString()])
            ->orderByDesc('settlement_date')
            ->get();
    }

    /* ------------------------------------------------------------------ */
    /* CSV export                                                          */
    /* ------------------------------------------------------------------ */

    public function exportCsv(): StreamedResponse
    {
        [$from, $to] = $this->monthWindow();
        $payments = $this->paymentsFor($from, $to);
        $filename = sprintf('tup-payouts-%s.csv', $from->format('Y-m'));

        return response()->streamDownload(function () use ($payments): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Paid at',
                'Reference',
                'Payable',
                'Customer',
                'Gross (ZAR)',
                'Paystack fee (ZAR)',
                'Platform fee (ZAR)',
                'Net to subaccount (ZAR)',
                'Settlement status',
                'Settled on',
            ]);

            foreach ($payments as $payment) {
                /** @var Payment $payment */
                $payable = $payment->payable;
                $settlement = $payment->paystackSettlement;

                fputcsv($out, [
                    optional($payment->paid_at)->format('Y-m-d H:i'),
                    $payment->reference,
                    class_basename($payment->payable_type).' '.($payable?->reference ?? ''),
                    $payable?->customer_name ?? '',
                    number_format($payment->amount_cents / 100, 2, '.', ''),
                    number_format($payment->paystackFeeCents() / 100, 2, '.', ''),
                    number_format($payment->platformFeeCents() / 100, 2, '.', ''),
                    number_format($payment->netToSubaccountCents() / 100, 2, '.', ''),
                    $settlement ? $settlement->status : 'awaiting',
                    $settlement?->settlement_date?->format('Y-m-d') ?? '',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
