@php
    use App\Enums\PaymentStatus;

    $course = $event?->courseTemplate?->title ?? 'Training';
    $when = $event?->starts_on?->format('D d M Y');
    $heldUntil = $booking->hold_expires_at?->timezone('Africa/Johannesburg')->format('D d M Y, H:i');
    $isPaid = $booking->payment?->status === PaymentStatus::Paid;
    $hasAmount = (int) $booking->amount_cents > 0;
@endphp
<x-layouts.site
    :title="$isPaid ? 'Seat confirmed' : 'Payment pending'"
    description="Your Tune Up Precision course seat. Pay to confirm it."
    robots="noindex, nofollow"
>
  <section>
    <div class="wrap confirm-wrap">
      <div class="confirm-card reveal">
        @if ($isPaid)
          <span class="eyebrow">Seat confirmed</span>
          <h2>{{ $course }}</h2>
          <p>Thanks, {{ $booking->customer_name }}. Your payment landed — {{ $booking->seats }} {{ $booking->seats === 1 ? 'seat is' : 'seats are' }} booked for {{ $when }}@if ($event?->venue) at {{ $event->venue }}@endif.</p>

          <p class="confirm-ref">{{ $booking->reference }}</p>

          <dl class="summary-totals">
            <div class="due"><dt>Paid</dt><dd>{{ $booking->amount }}</dd></div>
          </dl>

          <p class="product-meta">A receipt is on its way to {{ $booking->email }}.</p>
        @elseif ($hasAmount)
          <span class="eyebrow">Almost done — pay to confirm</span>
          <h2>{{ $course }}</h2>
          <p>Thanks, {{ $booking->customer_name }}. {{ $booking->seats }} {{ $booking->seats === 1 ? 'seat is' : 'seats are' }} held for {{ $when }}@if ($event?->venue) at {{ $event->venue }}@endif. <strong>The seat is only confirmed once payment lands.</strong> Unpaid holds are released on {{ $heldUntil }} (Johannesburg).</p>

          <p class="confirm-ref">{{ $booking->reference }}</p>

          <dl class="summary-totals">
            <div class="due"><dt>To pay</dt><dd>{{ $booking->amount }}</dd></div>
          </dl>

          @if (session('booking.duplicate'))
            <p class="confirm-note" role="status">You already have a seat held on this date under {{ $booking->email }}. We've brought you back to it so you can finish paying rather than taking a second seat.</p>
          @endif

          @if (($paystackStatus ?? null) === 'initialize_failed')
            <p class="confirm-note" role="alert">We couldn't reach the card gateway. Please try again in a moment, or pay by EFT below.</p>
          @elseif (($paystackStatus ?? null) === 'failed')
            <p class="confirm-note" role="alert">Card payment didn't go through — nothing has been charged. Try again or pay by EFT below.</p>
          @elseif (($paystackStatus ?? null) === 'verify_failed')
            <p class="confirm-note" role="alert">We couldn't confirm the card payment. If you were charged, email us the booking reference and we'll sort it.</p>
          @endif

          @if (! empty($paystackEnabled) && ! empty($paystackStartUrl))
            <form class="pay-card-form" method="POST" action="{{ $paystackStartUrl }}">
              @csrf
              <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center">Pay {{ $booking->amount }} by card</button>
            </form>
            <p class="product-meta">Secure checkout via Paystack.</p>

            <details class="eft-details" style="margin-top:20px;border-top:1px solid var(--tu-border-soft,#ECEEF1);padding-top:12px">
              <summary style="cursor:pointer;font-family:var(--mono);font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted)">Prefer EFT? Show bank details</summary>
              <div class="eft-box" style="margin-top:12px">
                <dl>
                  <div><dt>Bank</dt><dd>{{ $eft['bank_name'] }}</dd></div>
                  <div><dt>Account name</dt><dd>{{ $eft['account_name'] }}</dd></div>
                  <div><dt>Account number</dt><dd>{{ $eft['account_number'] }}</dd></div>
                  <div><dt>Branch code</dt><dd>{{ $eft['branch_code'] }}</dd></div>
                  <div><dt>Reference</dt><dd>{{ $booking->reference }}</dd></div>
                </dl>
                <p class="product-meta">Use the booking reference on the payment so we can match it. Email the proof of payment to {{ $eft['account_name'] ? config('mail.from.address') : 'us' }}.</p>
              </div>
            </details>
          @else
            <div class="eft-box">
              <h3>Pay by EFT</h3>
              <dl>
                <div><dt>Bank</dt><dd>{{ $eft['bank_name'] }}</dd></div>
                <div><dt>Account name</dt><dd>{{ $eft['account_name'] }}</dd></div>
                <div><dt>Account number</dt><dd>{{ $eft['account_number'] }}</dd></div>
                <div><dt>Branch code</dt><dd>{{ $eft['branch_code'] }}</dd></div>
                <div><dt>Reference</dt><dd>{{ $booking->reference }}</dd></div>
              </dl>
            </div>
          @endif

          <p class="product-meta">A copy of this is on its way to {{ $booking->email }}.</p>
        @else
          {{-- Zero-amount booking: Dirk prices this one by hand. --}}
          <span class="eyebrow">Seat held</span>
          <h2>{{ $course }}</h2>
          <p>Thanks, {{ $booking->customer_name }}. {{ $booking->seats }} {{ $booking->seats === 1 ? 'seat is' : 'seats are' }} held for {{ $when }}@if ($event?->venue) at {{ $event->venue }}@endif.</p>

          <p class="confirm-ref">{{ $booking->reference }}</p>

          <p class="product-meta">Dirk will confirm the amount for this date. The seat stays yours until {{ $heldUntil }} (Johannesburg). A copy of this is on its way to {{ $booking->email }}.</p>
        @endif

        <a class="btn btn-ghost" href="{{ route('courses') }}">Back to courses</a>
      </div>
    </div>
  </section>
</x-layouts.site>
