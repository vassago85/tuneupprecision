<x-mail::message>
@php
    $paidAt = $payment?->paid_at?->timezone('Africa/Johannesburg')->format('D d M Y, H:i');
@endphp
# Order paid — ready to dispatch

**{{ $order->customer_name }}** has paid for order **{{ $order->reference }}**.

- **Amount:** {{ $order->total }}
- **Paid via:** {{ $payment?->method?->value ?? '—' }}
- **Paid at:** {{ $paidAt ?? '—' }} SAST
- **Email:** {{ $order->email }}
- **Phone:** {{ $order->phone }}

## Items

@foreach ($order->orderItems as $item)
- {{ $item->name_snapshot }} × {{ $item->qty }} — {{ $item->lineTotal }}
@endforeach

## Ship to

{{ $order->customer_name }}<br>
{{ $order->address_line_1 }}@if ($order->address_line_2), {{ $order->address_line_2 }}@endif<br>
{{ $order->suburb }}, {{ $order->city }}, {{ $order->province }}, {{ $order->postal_code }}

Thanks,<br>
Tune Up Precision
</x-mail::message>
