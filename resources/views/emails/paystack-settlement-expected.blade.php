<x-mail::message>
@php
    $effective = \App\Support\Money::format((int) $settlement->effective_amount_cents);
    $gross = \App\Support\Money::format((int) $settlement->total_amount_cents);
    $fees = \App\Support\Money::format((int) $settlement->total_fees_cents);
    $settlementDate = $settlement->settlement_date?->format('D d M Y');
    $txCount = (int) $settlement->transactions_count;
    $ledgerUrl = url('/admin/payout-ledger');
@endphp
# Paystack has queued a payout to your bank

Expect **{{ $effective }}** to clear in your bank within **1–2 business days**. Paystack released this batch on **{{ $settlementDate }}** — allow weekends and public holidays.

- **Amount to bank:** {{ $effective }}
- **Gross collected:** {{ $gross }}
- **Paystack fees:** {{ $fees }}
- **Transactions:** {{ $txCount }}
- **Settlement reference:** #{{ $settlement->paystack_id }}
- **Settlement date:** {{ $settlementDate }}

When you check your bank statement, look for a deposit around **{{ $effective }}** from Paystack — their reference on the transfer is usually **PAYSTACK** or **PSTK** followed by the settlement number (**#{{ $settlement->paystack_id }}**).

<x-mail::button :url="$ledgerUrl">
Open Payout ledger
</x-mail::button>

If the money doesn't appear within 3 business days, check the Payout ledger or reply to this email.

Thanks,<br>
Tune Up Precision
</x-mail::message>
