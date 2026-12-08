<x-mail::message>
@php
    $course = $event?->courseTemplate?->title ?? 'Training';
    $when = $event?->starts_on?->format('D d M Y');
    $paidAt = $payment?->paid_at?->timezone('Africa/Johannesburg')->format('D d M Y, H:i');
@endphp
# Booking paid — seat confirmed

**{{ $booking->customer_name }}** has paid for **{{ $course }}** on **{{ $when }}** ({{ $booking->seats }} {{ $booking->seats === 1 ? 'seat' : 'seats' }}). The hold is cleared and the seat is locked in.

- **Reference:** {{ $booking->reference }}
- **Amount:** {{ $booking->amount }}
- **Paid via:** {{ $payment?->method?->value ?? '—' }}
- **Paid at:** {{ $paidAt ?? '—' }} SAST
- **Email:** {{ $booking->email }}
- **Phone:** {{ $booking->phone }}
- **Rifle:** {{ $booking->rifle ?: '—' }}

Reply to this email to reach them.

Thanks,<br>
Tune Up Precision
</x-mail::message>
