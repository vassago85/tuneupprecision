@php
    use App\Filament\Pages\PayoutLedger;
@endphp

<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Paystack payouts · {{ $month }}</x-slot>
        <x-slot name="description">Current-month card payments split to the subaccount.</x-slot>

        <x-slot name="headerEnd">
            <a href="{{ $url }}"
               class="fi-link fi-link-color-primary"
               style="font-size:.78rem;font-weight:600">
                Open ledger →
            </a>
        </x-slot>

        <style>
            .tu-pw-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.75rem}
            .tu-pw-grid > div{padding:.6rem .8rem;border-radius:8px;background:var(--tu-surface-2,#F6F6F3)}
            .tu-pw-label{font-size:.68rem;letter-spacing:.06em;text-transform:uppercase;color:var(--tu-text-2,#667085);margin:0 0 .15rem}
            .tu-pw-value{font-size:1.05rem;font-weight:700;color:var(--tu-text,#0B2239);line-height:1.1;font-variant-numeric:tabular-nums}
            .tu-pw-gross{border-left:3px solid #0B2239}
            .tu-pw-fees{border-left:3px solid #DC2626}
            .tu-pw-net{border-left:3px solid #16A34A}
            .tu-pw-pending{border-left:3px solid #D97706}
            .tu-pw-tally{margin:.75rem 0 0;font-size:.75rem;color:var(--tu-text-2,#667085)}
            @media (max-width: 640px){ .tu-pw-grid{grid-template-columns:repeat(2,minmax(0,1fr))} }
        </style>

        @if ($count === 0)
            <div style="padding:1.25rem;text-align:center;color:var(--tu-text-2,#667085);background:var(--tu-surface-2,#F6F6F3);border-radius:8px">
                No card payments this month yet.
            </div>
        @else
            <div class="tu-pw-grid">
                <div class="tu-pw-gross">
                    <p class="tu-pw-label">Gross</p>
                    <p class="tu-pw-value">{{ $gross }}</p>
                </div>
                <div class="tu-pw-fees">
                    <p class="tu-pw-label">Paystack fees</p>
                    <p class="tu-pw-value">{{ $fees }}</p>
                </div>
                <div class="tu-pw-net">
                    <p class="tu-pw-label">Net to subaccount</p>
                    <p class="tu-pw-value">{{ $net }}</p>
                </div>
                <div class="tu-pw-pending">
                    <p class="tu-pw-label">Awaiting bank</p>
                    <p class="tu-pw-value">{{ $pending }}</p>
                </div>
            </div>
            <p class="tu-pw-tally">
                {{ $count }} paid transaction{{ $count === 1 ? '' : 's' }} this month.
                @if ($pending_cents > 0)
                    · <a href="{{ $url }}" class="fi-link">Reconcile with Paystack settlements</a>
                @endif
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
