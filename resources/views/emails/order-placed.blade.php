<x-mail::message>
@if ($forCustomer)
# Please pay by EFT to complete your order

Hi {{ $order->customer_name }},

Thanks for placing the order. **Your order is only confirmed and dispatched once payment lands.** Pay by EFT and use **{{ $order->reference }}** as the payment reference. We'll send a confirmation and tax invoice the moment it reflects.

**Deliver to:** {{ $order->deliveryAddress() }}

@foreach ($order->orderItems as $item)
- {{ $item->name_snapshot }} × {{ $item->qty }} — {{ $item->lineTotal }}
@endforeach

- **Goods:** {{ $order->subtotal }}
- **Delivery:** {{ \App\Support\Money::format((int) $order->shipping_cents) }}
- **Total:** {{ $order->total }}
- **VAT included:** {{ \App\Support\Money::format(\App\Support\VatPrice::includedVatCents($order->totalCents())) }}

**EFT**

- **Bank:** {{ $eft['bank_name'] }}
- **Account name:** {{ $eft['account_name'] }}
- **Account number:** {{ $eft['account_number'] }}
- **Branch code:** {{ $eft['branch_code'] }}
- **Reference:** {{ $order->reference }}

@if ($payByCardUrl ?? null)
### Changed your mind? Pay by card instead.

<x-mail::button :url="$payByCardUrl">
Pay {{ $order->total }} by card
</x-mail::button>

Secure checkout via Paystack. Card, Apple Pay and Google Pay all accepted. This link stays valid for 72 hours.
@endif
@else
# New shop order

{{ $order->customer_name }} placed {{ $order->reference }}.

- **Email:** {{ $order->email }}
- **Phone:** {{ $order->phone }}
- **Deliver to:** {{ $order->deliveryAddress() }}
- **Total:** {{ $order->total }}

@foreach ($order->orderItems as $item)
- {{ $item->name_snapshot }} × {{ $item->qty }} — {{ $item->lineTotal }}
@endforeach

Payment is pending. Mark it paid in admin once the EFT reflects.
@endif

Thanks,<br>
Tune Up Precision
</x-mail::message>
