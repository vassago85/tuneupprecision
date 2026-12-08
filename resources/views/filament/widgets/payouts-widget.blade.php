@php
    use App\Filament\Pages\PayoutLedger;
@endphp

<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Paystack payouts · {{ $month }}</x-slot>
        <x-slot name="description">
            @if ($count === 0)
                Card payments collected this month, split to Tune Up Precision's Paystack subaccount. Nothing settled yet.
            @else
                {{ $count }} paid transaction{{ $count === 1 ? '' : 's' }} this month, split to Tune Up Precision's Paystack subaccount.
            @endif
        </x-slot>

        <x-slot name="headerEnd">
            <a href="{{ $url }}"
               class="fi-link fi-link-color-primary"
               style="display:inline-flex;align-items:center;gap:.25rem;font-size:.78rem;font-weight:600;letter-spacing:.01em">
                Open ledger
                <span aria-hidden="true">→</span>
            </a>
        </x-slot>

        <style>
            .tu-pw-grid{
                display:grid;
                grid-template-columns:repeat(4,minmax(0,1fr));
                gap:1rem;
            }
            .tu-pw-tile{
                position:relative;
                padding:1rem 1.1rem;
                border:1px solid var(--tu-border, #E5E7EB);
                border-radius:12px;
                background:var(--tu-surface, #FFFFFF);
                box-shadow:0 1px 2px rgba(11, 34, 57, .04);
                transition:box-shadow .15s ease, transform .15s ease;
            }
            .tu-pw-tile:hover{
                box-shadow:0 2px 6px rgba(11, 34, 57, .07);
            }
            .tu-pw-tile::before{
                content:'';
                position:absolute;
                inset:0 auto 0 0;
                width:3px;
                border-radius:12px 0 0 12px;
            }
            .tu-pw-tile.is-gross::before{ background:#0B2239; }
            .tu-pw-tile.is-fees::before{ background:#DC2626; }
            .tu-pw-tile.is-net::before{ background:#16A34A; }
            .tu-pw-tile.is-pending::before{ background:#D97706; }

            .tu-pw-label{
                display:flex;
                align-items:center;
                gap:.35rem;
                margin:0 0 .35rem;
                font-size:.68rem;
                letter-spacing:.08em;
                text-transform:uppercase;
                font-weight:600;
                color:var(--tu-text-2, #667085);
            }
            .tu-pw-value{
                margin:0;
                font-size:1.4rem;
                font-weight:700;
                color:var(--tu-text, #0B2239);
                line-height:1.15;
                font-variant-numeric:tabular-nums;
            }
            .tu-pw-sub{
                margin:.3rem 0 0;
                font-size:.72rem;
                color:var(--tu-text-2, #667085);
            }
            .tu-pw-dot{
                display:inline-block;
                width:.4rem;
                height:.4rem;
                border-radius:50%;
            }
            .tu-pw-dot.is-gross{ background:#0B2239; }
            .tu-pw-dot.is-fees{ background:#DC2626; }
            .tu-pw-dot.is-net{ background:#16A34A; }
            .tu-pw-dot.is-pending{ background:#D97706; }

            @media (max-width: 960px){
                .tu-pw-grid{ grid-template-columns:repeat(2, minmax(0, 1fr)); }
            }
            @media (max-width: 480px){
                .tu-pw-grid{ grid-template-columns:1fr; }
            }

            /* Dark mode */
            .dark .tu-pw-tile{
                background:var(--tu-surface-dark, #1F2937);
                border-color:rgba(255,255,255,.08);
                box-shadow:none;
            }
            .dark .tu-pw-value{ color:#F9FAFB; }
            .dark .tu-pw-label,
            .dark .tu-pw-sub{ color:#9CA3AF; }
        </style>

        <div class="tu-pw-grid">
            <div class="tu-pw-tile is-gross">
                <p class="tu-pw-label"><span class="tu-pw-dot is-gross"></span> Gross collected</p>
                <p class="tu-pw-value">{{ $gross }}</p>
                <p class="tu-pw-sub">Before Paystack fees</p>
            </div>
            <div class="tu-pw-tile is-fees">
                <p class="tu-pw-label"><span class="tu-pw-dot is-fees"></span> Paystack fees</p>
                <p class="tu-pw-value">{{ $fees }}</p>
                <p class="tu-pw-sub">Processor + card network</p>
            </div>
            <div class="tu-pw-tile is-net">
                <p class="tu-pw-label"><span class="tu-pw-dot is-net"></span> Net to subaccount</p>
                <p class="tu-pw-value">{{ $net }}</p>
                <p class="tu-pw-sub">Owed to Tune Up Precision</p>
            </div>
            <div class="tu-pw-tile is-pending">
                <p class="tu-pw-label"><span class="tu-pw-dot is-pending"></span> Awaiting bank</p>
                <p class="tu-pw-value">{{ $pending }}</p>
                <p class="tu-pw-sub">
                    @if ($pending_cents > 0)
                        <a href="{{ $url }}" class="fi-link" style="font-weight:600">Reconcile →</a>
                    @else
                        All settled to date
                    @endif
                </p>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
