<x-filament::page>
    <style>
        .tu-pl-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem;margin-bottom:1.5rem}
        .tu-pl-card{background:var(--tu-surface,#fff);border:1px solid var(--tu-border,#E2E5E9);border-radius:10px;padding:1rem 1.25rem}
        .tu-pl-card.k{border-left:3px solid #0B2239}
        .tu-pl-card.ok{border-left:3px solid #16A34A}
        .tu-pl-card.pending{border-left:3px solid #D97706}
        .tu-pl-card.fee{border-left:3px solid #DC2626}
        .tu-pl-card .label{font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;color:var(--tu-text-2,#667085);margin:0 0 .25rem}
        .tu-pl-card .value{font-size:1.4rem;font-weight:700;color:var(--tu-text,#0B2239);line-height:1.1}
        .tu-pl-card .sub{margin-top:.25rem;font-size:.72rem;color:var(--tu-text-2,#667085)}

        .tu-pl-table{width:100%;border-collapse:collapse;font-size:.85rem}
        .tu-pl-table th,.tu-pl-table td{padding:.6rem .7rem;text-align:left;border-top:1px solid var(--tu-border-soft,#ECEEF1)}
        .tu-pl-table th{font-size:.7rem;letter-spacing:.06em;text-transform:uppercase;color:var(--tu-text-2,#667085);font-weight:600}
        .tu-pl-table td.num,.tu-pl-table th.num{text-align:right;font-variant-numeric:tabular-nums;font-family:var(--tu-mono,ui-monospace,monospace)}
        .tu-pl-table tbody tr:hover{background:var(--tu-surface-2,#F6F6F3)}
        .tu-pl-ref{font-family:var(--tu-mono,ui-monospace,monospace);font-size:.75rem;color:var(--tu-text-2,#667085)}
        .tu-pl-pill{display:inline-block;padding:.1rem .5rem;border-radius:999px;font-size:.7rem;font-weight:600}
        .tu-pl-pill.success{background:#DCFCE7;color:#166534}
        .tu-pl-pill.pending,.tu-pl-pill.processing{background:#FEF3C7;color:#92400E}
        .tu-pl-pill.failed,.tu-pl-pill.reversed{background:#FEE2E2;color:#991B1B}
        .tu-pl-pill.awaiting{background:#E5E7EB;color:#374151}

        .tu-pl-filter{display:flex;align-items:center;gap:.75rem;margin-bottom:1rem}
        .tu-pl-filter select{background:var(--tu-surface,#fff);border:1px solid var(--tu-border,#E2E5E9);border-radius:8px;padding:.4rem .6rem;font-size:.85rem}
        .tu-pl-empty{padding:2rem;text-align:center;color:var(--tu-text-2,#667085);background:var(--tu-surface-2,#F6F6F3);border-radius:10px}

        details.tu-pl-details > summary{cursor:pointer;padding:.5rem 0;font-weight:600}
        details.tu-pl-details[open] > summary{margin-bottom:.5rem}
    </style>

    <div class="tu-pl-filter">
        <label for="tu-pl-month" style="font-size:.85rem;color:var(--tu-text-2,#667085)">Month</label>
        <select id="tu-pl-month" wire:model.live="selectedMonth">
            @foreach ($months as $key => $label)
                <option value="{{ $key }}">{{ $label }}</option>
            @endforeach
        </select>
        <span style="font-size:.75rem;color:var(--tu-text-2,#667085);margin-left:auto">
            {{ $summary['transactions'] }} paid transaction{{ $summary['transactions'] === 1 ? '' : 's' }}
        </span>
    </div>

    {{-- Section 1: summary cards --}}
    <div class="tu-pl-cards">
        <div class="tu-pl-card k">
            <p class="label">Gross collected</p>
            <p class="value">{{ $summary['gross'] }}</p>
            <p class="sub">Customer card payments, before fees.</p>
        </div>
        <div class="tu-pl-card fee">
            <p class="label">Paystack fees</p>
            <p class="value">{{ $summary['fees'] }}</p>
            <p class="sub">Paystack processing fees — carried by the subaccount.</p>
        </div>
        <div class="tu-pl-card ok">
            <p class="label">Net to subaccount</p>
            <p class="value">{{ $summary['net'] }}</p>
            <p class="sub">Dirk's share: gross minus fees minus platform fee.</p>
        </div>
        <div class="tu-pl-card pending">
            <p class="label">Awaiting settlement</p>
            <p class="value">{{ $summary['pending'] }}</p>
            <p class="sub">Collected but not yet synced to a Paystack settlement.</p>
        </div>
    </div>

    @if ($summary['platform_fees_cents'] > 0)
        <p style="font-size:.78rem;color:var(--tu-text-2,#667085);margin:-.5rem 0 1.25rem">
            Platform fees skimmed this month: <strong>{{ $summary['platform_fees'] }}</strong>
        </p>
    @endif

    {{-- Section 2: per-transaction ledger --}}
    <x-filament::section>
        <x-slot name="heading">Transactions</x-slot>
        <x-slot name="description">Every successful Paystack payment that landed in the selected month.</x-slot>

        @if ($payments->isEmpty())
            <div class="tu-pl-empty">No paid Paystack transactions in this month.</div>
        @else
            <div style="overflow-x:auto">
                <table class="tu-pl-table">
                    <thead>
                        <tr>
                            <th>Paid</th>
                            <th>Reference</th>
                            <th>Customer</th>
                            <th class="num">Gross</th>
                            <th class="num">Fee</th>
                            <th class="num">Net</th>
                            <th>Settled</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($payments as $payment)
                            @php($payable = $payment->payable)
                            @php($settlement = $payment->paystackSettlement)
                            <tr>
                                <td>{{ $payment->paid_at?->timezone('Africa/Johannesburg')->format('d M, H:i') }}</td>
                                <td>
                                    <div>{{ class_basename($payment->payable_type) }} · {{ $payable?->reference ?? '—' }}</div>
                                    <div class="tu-pl-ref">{{ $payment->reference }}</div>
                                </td>
                                <td>{{ $payable?->customer_name ?? '—' }}</td>
                                <td class="num">{{ App\Support\Money::format((int) $payment->amount_cents) }}</td>
                                <td class="num">{{ App\Support\Money::format($payment->paystackFeeCents()) }}</td>
                                <td class="num"><strong>{{ App\Support\Money::format($payment->netToSubaccountCents()) }}</strong></td>
                                <td>
                                    @if ($settlement)
                                        <span class="tu-pl-pill {{ $settlement->status }}">
                                            {{ $settlement->status }} · {{ $settlement->settlement_date?->format('d M') }}
                                        </span>
                                    @else
                                        <span class="tu-pl-pill awaiting">awaiting</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    {{-- Section 3: settlement log --}}
    <x-filament::section style="margin-top:1.5rem">
        <x-slot name="heading">Paystack settlements</x-slot>
        <x-slot name="description">
            Batches Paystack paid (or is about to pay) into the subaccount's bank for this month.
            Synced daily at 06:00, or on demand with the button above.
        </x-slot>

        @if ($settlements->isEmpty())
            <div class="tu-pl-empty">
                No settlements synced for this month yet.<br>
                <small>Click "Sync settlements from Paystack" above to fetch them.</small>
            </div>
        @else
            <div style="overflow-x:auto">
                <table class="tu-pl-table">
                    <thead>
                        <tr>
                            <th>Settlement date</th>
                            <th>Paystack ID</th>
                            <th>Status</th>
                            <th class="num">Transactions</th>
                            <th class="num">Gross</th>
                            <th class="num">Fees</th>
                            <th class="num">To bank</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($settlements as $settlement)
                            <tr>
                                <td>{{ $settlement->settlement_date?->format('D d M Y') }}</td>
                                <td class="tu-pl-ref">#{{ $settlement->paystack_id }}</td>
                                <td><span class="tu-pl-pill {{ $settlement->status }}">{{ $settlement->status }}</span></td>
                                <td class="num">{{ $settlement->transactions_count }}</td>
                                <td class="num">{{ $settlement->total_amount }}</td>
                                <td class="num">{{ $settlement->total_fees }}</td>
                                <td class="num"><strong>{{ $settlement->effective_amount }}</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament::page>
