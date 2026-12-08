@php
    use App\Enums\PaymentStatus;

    $isPaid = $order->payment?->status === PaymentStatus::Paid;
@endphp
<x-layouts.site
    :title="$isPaid ? 'Order confirmed' : 'Payment pending'"
    description="Your Tune Up Precision order. Pay to confirm it."
    robots="noindex, nofollow"
>

  <section>
    <div class="wrap confirm-wrap">
      <div class="confirm-card reveal">
        @if ($isPaid)
          <span class="eyebrow">Order confirmed</span>
          <h2>Thanks, {{ $order->customer_name }}.</h2>
          <p>Your payment landed and your order is confirmed. We'll dispatch it shortly.</p>
        @else
          <span class="eyebrow">Almost done — pay to confirm</span>
          <h2>Pay to confirm your order.</h2>
          <p>Thanks, {{ $order->customer_name }}. <strong>The order is only confirmed once payment lands</strong> — we dispatch after that.</p>
        @endif

        <p class="confirm-ref">{{ $order->reference }}</p>

        <ul class="summary-lines">
          @foreach ($order->orderItems as $item)
            <li>
              <span>{{ $item->name_snapshot }} <em>× {{ $item->qty }}</em></span>
              <span>{{ $item->lineTotal }}</span>
            </li>
          @endforeach
        </ul>

        <dl class="summary-totals">
          <div><dt>Goods</dt><dd>{{ $order->subtotal }}</dd></div>
          <div><dt>Delivery</dt><dd>{{ (int) $order->shipping_cents === 0 ? 'Included' : \App\Support\Money::format((int) $order->shipping_cents) }}</dd></div>
          <div class="due"><dt>{{ $isPaid ? 'Paid' : 'To pay' }}</dt><dd>{{ $order->total }}</dd></div>
        </dl>

        @unless ($isPaid)
          @if (($paystackStatus ?? null) === 'initialize_failed')
            <p class="confirm-note" role="alert">We couldn't reach the card gateway. Please try again in a moment, or pay by EFT below.</p>
          @elseif (($paystackStatus ?? null) === 'failed')
            <p class="confirm-note" role="alert">Card payment didn't go through — nothing has been charged. Try again or pay by EFT below.</p>
          @elseif (($paystackStatus ?? null) === 'verify_failed')
            <p class="confirm-note" role="alert">We couldn't confirm the card payment. If you were charged, email us the order reference and we'll sort it.</p>
          @endif

          @if (! empty($paystackEnabled) && ! empty($paystackStartUrl))
            <form class="pay-card-form" method="POST" action="{{ $paystackStartUrl }}">
              @csrf
              <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center">Pay {{ $order->total }} by card</button>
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
                  <div><dt>Reference</dt><dd>{{ $order->reference }}</dd></div>
                </dl>
                <p class="product-meta">Use the order reference on the payment so we can match it.</p>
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
                <div><dt>Reference</dt><dd>{{ $order->reference }}</dd></div>
              </dl>
            </div>
          @endif
        @endunless

        <p class="product-meta">Deliver to {{ $order->deliveryAddress() }}. A copy of this is on its way to {{ $order->email }}.</p>
        <a class="btn btn-ghost" href="{{ route('shop') }}">Back to the shop</a>
      </div>
    </div>
  </section>

</x-layouts.site>
