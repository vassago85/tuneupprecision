@php
    use App\Support\PaystackSettings;
    $cardEnabled = PaystackSettings::enabled() && $cart->totalCents() > 0;
@endphp
<x-layouts.site
    title="Checkout"
    description="Checkout at Tune Up Precision. Pay by card or EFT. Prices include VAT. Delivery inside South Africa."
    robots="noindex, follow"
>

  <section>
    <div class="wrap checkout-grid">
      <div class="reveal">
        <span class="eyebrow">Checkout</span>
        <h2>Where should we send it?</h2>
        <p class="checkout-intro"><strong>Your order is confirmed once payment lands.</strong> We dispatch after that. Delivery is inside South Africa only.</p>

        @error('cart')
          <div class="auth-note info">{{ $message }}</div>
        @enderror

        <form method="POST" action="{{ route('shop.checkout.place') }}" class="auth-form contact-card" novalidate>
          @csrf
          <div class="nl-hp" aria-hidden="true">
            <label>Company (leave blank)
              <input type="text" name="company" tabindex="-1" autocomplete="off">
            </label>
          </div>

          <div class="checkout-pair">
            <div class="form-field">
              <label for="first_name">First name</label>
              <input id="first_name" name="first_name" value="{{ old('first_name') }}" autocomplete="given-name" required>
              @error('first_name')<div class="form-err">{{ $message }}</div>@enderror
            </div>
            <div class="form-field">
              <label for="last_name">Last name</label>
              <input id="last_name" name="last_name" value="{{ old('last_name') }}" autocomplete="family-name" required>
              @error('last_name')<div class="form-err">{{ $message }}</div>@enderror
            </div>
          </div>

          <div class="checkout-pair">
            <div class="form-field">
              <label for="email">Email</label>
              <input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required>
              @error('email')<div class="form-err">{{ $message }}</div>@enderror
            </div>
            <div class="form-field">
              <label for="phone">Phone</label>
              <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" autocomplete="tel" required>
              @error('phone')<div class="form-err">{{ $message }}</div>@enderror
            </div>
          </div>

          <div class="form-field">
            <label for="address_line_1">Street address</label>
            <input id="address_line_1" name="address_line_1" value="{{ old('address_line_1') }}" autocomplete="address-line1" required>
            @error('address_line_1')<div class="form-err">{{ $message }}</div>@enderror
          </div>

          <div class="form-field">
            <label for="address_line_2">Complex, unit or building <span class="form-optional">optional</span></label>
            <input id="address_line_2" name="address_line_2" value="{{ old('address_line_2') }}" autocomplete="address-line2">
            @error('address_line_2')<div class="form-err">{{ $message }}</div>@enderror
          </div>

          <div class="checkout-pair">
            <div class="form-field">
              <label for="suburb">Suburb</label>
              <input id="suburb" name="suburb" value="{{ old('suburb') }}" required>
              @error('suburb')<div class="form-err">{{ $message }}</div>@enderror
            </div>
            <div class="form-field">
              <label for="city">City</label>
              <input id="city" name="city" value="{{ old('city') }}" autocomplete="address-level2" required>
              @error('city')<div class="form-err">{{ $message }}</div>@enderror
            </div>
          </div>

          <div class="checkout-pair">
            <div class="form-field">
              <label for="province">Province</label>
              <select id="province" name="province" required>
                <option value="">Select</option>
                @foreach ($provinces as $province)
                  <option value="{{ $province }}" @selected(old('province') === $province)>{{ $province }}</option>
                @endforeach
              </select>
              @error('province')<div class="form-err">{{ $message }}</div>@enderror
            </div>
            <div class="form-field">
              <label for="postal_code">Postal code</label>
              <input id="postal_code" name="postal_code" value="{{ old('postal_code') }}" inputmode="numeric" autocomplete="postal-code" maxlength="4" required>
              @error('postal_code')<div class="form-err">{{ $message }}</div>@enderror
            </div>
          </div>

          @guest
            <label class="form-check">
              <input type="checkbox" name="create_account" value="1" @checked(old('create_account'))>
              <span>Create an account so I can see my orders. We'll email a link to set your password.</span>
            </label>
          @endguest

          <label class="form-check">
            <input type="checkbox" name="terms" value="1" @checked(old('terms')) required>
            <span>I agree to the <a class="form-link" href="{{ route('legal.terms') }}">Terms</a>, <a class="form-link" href="{{ route('legal.privacy') }}">Privacy Policy</a>, <a class="form-link" href="{{ route('legal.shipping') }}">Shipping Policy</a> and <a class="form-link" href="{{ route('legal.refunds') }}">Returns &amp; Refunds</a>.</span>
          </label>
          @error('terms')<div class="form-err">{{ $message }}</div>@enderror

          @if ($cardEnabled)
            <button type="submit" name="pay_method" value="card" class="btn btn-primary" style="width:100%;justify-content:center">
              Place order and pay by card
            </button>
            <p style="margin:10px 0 0;font-family:var(--mono);font-size:11px;letter-spacing:.02em;color:var(--muted);text-align:center">
              Secure payment processed by <strong>Paystack</strong>. Your statement may show <strong>Charsley Digital</strong> — that's the Paystack merchant account Tune Up Precision collects into. See <a class="form-link" href="{{ route('legal.terms') }}#payment">Terms &middot; Payment processing</a>.
            </p>
            <button type="submit" name="pay_method" value="eft" class="btn-link-submit" style="display:block;margin:12px auto 0;background:none;border:0;padding:4px 8px;font-family:var(--mono);font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);cursor:pointer;text-decoration:underline">
              Pay by EFT instead
            </button>
          @else
            <button type="submit" name="pay_method" value="eft" class="btn btn-primary" style="width:100%;justify-content:center">
              Place order
            </button>
          @endif
        </form>
      </div>

      <aside class="checkout-summary reveal">
        <h3>Your order</h3>
        <ul class="summary-lines">
          @foreach ($lines as $line)
            <li>
              <span>{{ $line['product']->name }} <em>× {{ $line['qty'] }}</em></span>
              <span>{{ \App\Support\Money::format($line['line_cents']) }}</span>
            </li>
          @endforeach
        </ul>
        <dl class="summary-totals">
          <div><dt>Goods</dt><dd>{{ \App\Support\Money::format($cart->goodsCents()) }}</dd></div>
          <div><dt>Delivery</dt><dd>{{ $cart->shippingCents() === 0 ? 'Included' : \App\Support\Money::format($cart->shippingCents()) }}</dd></div>
          <div class="due"><dt>Total</dt><dd>{{ \App\Support\Money::format($cart->totalCents()) }}</dd></div>
          <div class="vat"><dt>Includes VAT</dt><dd>{{ \App\Support\Money::format($cart->vatCents()) }}</dd></div>
        </dl>
        <a class="form-link" href="{{ route('shop') }}">Continue shopping</a>
      </aside>
    </div>
  </section>

</x-layouts.site>
