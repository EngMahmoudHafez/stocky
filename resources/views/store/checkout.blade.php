@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? '$';
  use App\Models\StoreSetting;

  $s = $s ?? StoreSetting::first();
  $u = auth('store')->user();
  $client = $u ? $u->client : null;
  $stripeKey = config('services.stripe.key');

  // PayPal is offered when enabled by the admin AND both credentials are set.
  $paypalEnabled = $s
      && (bool) ($s->paypal_enabled ?? false)
      && trim((string) ($s->paypal_client_id ?? '')) !== ''
      && trim((string) ($s->paypal_client_secret ?? '')) !== '';

  // Paystack: same rule (test vs live is decided by the key pair).
  $paystackEnabled = $s
      && (bool) ($s->paystack_enabled ?? false)
      && trim((string) ($s->paystack_public_key ?? '')) !== ''
      && trim((string) ($s->paystack_secret_key ?? '')) !== '';

  // Flutterwave: same rule (v3 classic keys, test/live per key prefix).
  $flutterwaveEnabled = $s
      && (bool) ($s->flutterwave_enabled ?? false)
      && trim((string) ($s->flutterwave_public_key ?? '')) !== ''
      && trim((string) ($s->flutterwave_secret_key ?? '')) !== '';

  // Razorpay: same rule (test/live per rzp_test_/rzp_live_ key prefix).
  $razorpayEnabled = $s
      && (bool) ($s->razorpay_enabled ?? false)
      && trim((string) ($s->razorpay_key_id ?? '')) !== ''
      && trim((string) ($s->razorpay_key_secret ?? '')) !== '';

  $walletEnabled = (bool) optional($s)->wallet_enabled;
  $walletBalance = ($walletEnabled && $client)
      ? (float) (\App\Models\Wallet::where('client_id', $client->id)->value('balance') ?? 0)
      : 0.0;
  $walletUsable = $walletEnabled && ($walletBalance > 0 || optional($s)->wallet_allow_negative);

  // Admin on/off for the checkout payment methods (default on when unset).
  $codEnabled = $s === null ? true : (bool) ($s->payment_cod_enabled ?? true);
  $mobileMoneyEnabled = $s === null ? true : (bool) ($s->payment_mobile_money_enabled ?? true);

  // Phase 4 – W2-C: guest checkout = cash on delivery only (enforced on the server too).
  $guestMode = ! $client && ($guestCheckout ?? false);
  if ($guestMode) {
      $stripeKey = null;
      $paypalEnabled = $paystackEnabled = $flutterwaveEnabled = $razorpayEnabled = false;
      $mobileMoneyEnabled = $walletEnabled = $walletUsable = false;
  }
@endphp

<div class="container pt-8 pb-16 lg:pt-12 lg:pb-20" id="checkout-app">
  <div class="mb-8 lg:mb-10 flex items-end justify-between flex-wrap gap-3">
    <div>
      <button type="button" class="section-kicker hover:underline" onclick="window.StoreUI && window.StoreUI.open('miniCart')">
        <x-store.icon name="arrow-left" class="w-3.5 h-3.5 rtl:rotate-180" />{{ __('messages.Cart') }}
      </button>
      <h1 class="section-title">{{ __('messages.Checkout') }}</h1>
    </div>
    <span class="chip">
      <x-store.icon name="shield-check" class="w-4 h-4 text-success" />{{ __('messages.SecurePayment') }}
    </span>
  </div>

  @if ($guestMode)
    <div class="mb-6 flex items-start gap-3 rounded-2xl border border-info/30 bg-info/5 px-5 py-4 text-sm text-fg-secondary">
      <x-store.icon name="info" class="w-5 h-5 mt-0.5 shrink-0 text-info" />
      <span>{{ __('storefront.guest_notice') }} <a href="{{ route('store.login.show') }}" class="font-semibold text-accent-500 hover:underline">{{ __('storefront.guest_login_instead') }}</a></span>
    </div>
  @endif

  <div class="grid lg:grid-cols-[minmax(0,1fr)_400px] gap-6 lg:gap-8 items-start">

    {{-- ===== Steps (numbered by a CSS counter, so hidden steps are skipped) ===== --}}
    <div class="co-steps space-y-5">

      @if ($client || $guestMode)
      {{-- 1. Contact --}}
      <section class="co-step">
        <h2 class="co-step-title">{{ __('messages.ContactInformation') }}</h2>
        <div class="grid sm:grid-cols-2 gap-4">
          <div>
            <label class="form-label" for="ship-name">{{ __('messages.FullName') }} <span class="text-danger">*</span></label>
            <input type="text" id="ship-name" class="input" value="{{ optional($client)->name }}" autocomplete="name">
          </div>
          <div>
            <label class="form-label" for="ship-phone">{{ __('messages.Phone') }} <span class="text-danger">*</span></label>
            <input type="tel" id="ship-phone" class="input" value="{{ optional($client)->phone }}" autocomplete="tel" @if($guestMode) dir="ltr" placeholder="01XXXXXXXXX" inputmode="tel" @endif>
          </div>
          @if ($guestMode)
          <div class="sm:col-span-2">
            <label class="form-label" for="ship-email">{{ __('storefront.email_optional') }}</label>
            <input type="email" id="ship-email" class="input" autocomplete="email" dir="ltr" maxlength="190">
          </div>
          @endif
        </div>
      </section>

      {{-- 2. Address --}}
      <section class="co-step">
        <h2 class="co-step-title">{{ __('messages.ShippingAddress') }}</h2>
        <div class="grid sm:grid-cols-2 gap-4">
          <div class="sm:col-span-2">
            <label class="form-label" for="ship-address">{{ __('messages.Address') }} <span class="text-danger">*</span></label>
            <input type="text" id="ship-address" class="input" value="{{ optional($client)->adresse }}" autocomplete="street-address">
          </div>
          <div>
            <label class="form-label" for="ship-city">{{ __('messages.City') }}</label>
            <input type="text" id="ship-city" class="input" value="{{ optional($client)->city }}" autocomplete="address-level2">
          </div>
          <div>
            <label class="form-label" for="ship-state">{{ __('messages.State') }}</label>
            <input type="text" id="ship-state" class="input" value="{{ optional($client)->state }}" autocomplete="address-level1">
          </div>
          <div>
            <label class="form-label" for="ship-zip">{{ __('messages.Zip') }}</label>
            <input type="text" id="ship-zip" class="input" value="{{ optional($client)->zip }}" autocomplete="postal-code">
          </div>
          <div>
            <label class="form-label" for="ship-country">{{ __('messages.Country') }} <span class="text-danger">*</span></label>
            <input type="text" id="ship-country" class="input" value="{{ $client ? $client->country : 'Egypt' }}" autocomplete="country-name">
          </div>
        </div>
      </section>

      {{-- 3. Shipping method (shown by the quote when the cart needs shipping) --}}
      <section id="shipping-method-section" class="co-step hidden">
        <h2 class="co-step-title">{{ __('messages.ShippingMethod') }}</h2>
        <div id="shipping-methods" class="grid gap-3"></div>
        <div id="shipping-methods-empty" class="text-fg-muted text-sm hidden">{{ __('messages.NoShippingForRegion') }}</div>
      </section>
      <hr class="hidden" id="shipping-method-divider" style="display:none">
      @endif

      {{-- 4. Payment --}}
      <section id="payment-section" class="co-step">
        <h2 class="co-step-title">{{ __('messages.PaymentMethod') }}</h2>
            <div class="pay-methods" id="payment-methods">
              {{-- Credit Card (Stripe) --}}
              @unless($guestMode)
              <label class="pay-option {{ $stripeKey ? '' : 'pay-option-disabled' }}" data-method="credit_card">
                <input type="radio" name="payment_method" value="credit_card" class="pay-radio" {{ $stripeKey ? '' : 'disabled' }}>
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="credit-card" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">{{ __('messages.CreditCard') }}</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.PayWithStripe') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  @if($stripeKey)
                  <div class="pay-body" id="stripe-card-wrapper">
                    <div id="stripe-card-element" class="stripe-card-element"></div>
                    <div id="stripe-card-errors" class="text-danger text-xs mt-2" role="alert"></div>
                  </div>
                  @else
                  <div class="pay-body pay-body-warning">
                    <div class="alert alert-warning text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="alert" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.StripeNotConfigured') }}</span>
                    </div>
                  </div>
                  @endif
                </div>
              </label>
              @endunless

              {{-- PayPal --}}
              @if($paypalEnabled)
              <label class="pay-option" data-method="paypal">
                <input type="radio" name="payment_method" value="paypal" class="pay-radio">
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="globe" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">PayPal</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.PayWithPayPal') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  <div class="pay-body">
                    <div class="alert alert-info text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="info" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.PayPalRedirectNotice') }}</span>
                    </div>
                  </div>
                </div>
              </label>
              @endif

              {{-- Paystack --}}
              @if($paystackEnabled)
              <label class="pay-option" data-method="paystack">
                <input type="radio" name="payment_method" value="paystack" class="pay-radio">
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="wallet" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">Paystack</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.PayWithPaystack') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  <div class="pay-body">
                    <div class="alert alert-info text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="info" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.PaystackRedirectNotice') }}</span>
                    </div>
                  </div>
                </div>
              </label>
              @endif

              {{-- Flutterwave --}}
              @if($flutterwaveEnabled)
              <label class="pay-option" data-method="flutterwave">
                <input type="radio" name="payment_method" value="flutterwave" class="pay-radio">
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="globe" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">Flutterwave</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.PayWithFlutterwave') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  <div class="pay-body">
                    <div class="alert alert-info text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="info" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.FlutterwaveRedirectNotice') }}</span>
                    </div>
                  </div>
                </div>
              </label>
              @endif

              {{-- Razorpay --}}
              @if($razorpayEnabled)
              <label class="pay-option" data-method="razorpay">
                <input type="radio" name="payment_method" value="razorpay" class="pay-radio">
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="credit-card" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">Razorpay</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.PayWithRazorpay') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  <div class="pay-body">
                    <div class="alert alert-info text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="info" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.RazorpayRedirectNotice') }}</span>
                    </div>
                  </div>
                </div>
              </label>
              @endif

              {{-- Mobile Money --}}
              @if($mobileMoneyEnabled)
              <label class="pay-option" data-method="mobile_money">
                <input type="radio" name="payment_method" value="mobile_money" class="pay-radio">
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="phone" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">{{ __('messages.MobileMoney') }}</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.MobileMoneyDesc') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                  <div class="pay-body" id="mobile-money-wrapper">
                    <div class="alert alert-info text-xs mb-0 flex items-start gap-2">
                      <x-store.icon name="info" class="w-4 h-4 mt-0.5 shrink-0" />
                      <span>{{ __('messages.MobileMoneyInstructions') }}</span>
                    </div>
                  </div>
                </div>
              </label>

              {{-- /Mobile Money --}}
              @endif

              {{-- Cash on Delivery --}}
              @if($codEnabled)
              <label class="pay-option" data-method="cod">
                <input type="radio" name="payment_method" value="cod" class="pay-radio" checked>
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="cash" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">{{ __('messages.CashOnDelivery') }}</div>
                        <div class="text-xs text-fg-muted">{{ __('messages.CashOnDeliveryDesc') }}</div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                </div>
              </label>
              @endif

              {{-- E-Wallet balance --}}
              @if($walletEnabled)
              <label class="pay-option {{ $walletUsable ? '' : 'pay-option-disabled' }}" data-method="wallet">
                <input type="radio" name="payment_method" value="wallet" class="pay-radio" {{ $walletUsable ? '' : 'disabled' }}>
                <div class="pay-inner">
                  <div class="pay-header">
                    <div class="flex items-center gap-3">
                      <div class="pay-icon"><x-store.icon name="wallet" class="w-5 h-5" /></div>
                      <div>
                        <div class="font-bold text-fg-primary">{{ __('messages.PayWithWallet') }}</div>
                        <div class="text-xs text-fg-muted">
                          {{ __('messages.WalletBalance') }}: {{ $currency }}{{ number_format($walletBalance, 2) }}
                        </div>
                      </div>
                    </div>
                    <span class="pay-check" aria-hidden="true"></span>
                  </div>
                </div>
              </label>
              @endif
            </div>
      </section>
    </div>

    {{-- ===== Order summary (sticky on desktop) ===== --}}
    <aside class="lg:sticky lg:top-24">
      <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-md">
        <div class="px-5 sm:px-6 pt-6 pb-2">
          <h2 class="text-lg font-extrabold tracking-tight text-fg-primary">{{ __('messages.OrderSummary') }}</h2>

          <div id="summary-empty" class="empty-state py-8 hidden">
            <div class="empty-icon"><x-store.icon name="cart" class="w-7 h-7" /></div>
            <p class="mt-2 text-fg-muted">{{ __('messages.YourCartIsEmpty') }}</p>
            <a href="{{ route('store.shop') }}" class="btn btn-secondary mt-3">{{ __('messages.GoToShop') }}</a>
          </div>

          <div id="summary-list" class="divide-y divide-line-subtle"></div>
        </div>

        {{-- Coupon --}}
        <div id="coupon-box" class="px-5 sm:px-6 py-4 border-t border-line-subtle">
          <label class="form-label" for="coupon-input">{{ __('messages.CouponCode') }}</label>
          <div class="flex gap-2">
            <input type="text" id="coupon-input" class="input flex-1 min-w-0" placeholder="{{ __('messages.EnterCouponCode') }}" autocomplete="off">
            <button type="button" id="coupon-apply" class="btn btn-secondary">{{ __('messages.Apply') }}</button>
            <button type="button" id="coupon-remove" class="btn btn-ghost hidden">{{ __('messages.Remove') }}</button>
          </div>
          <div id="coupon-msg" class="text-xs mt-1"></div>
        </div>

        {{-- Totals --}}
        <div class="px-5 sm:px-6 py-5 border-t border-line-subtle space-y-3 text-sm">
          <div class="flex justify-between gap-3">
            <span class="text-fg-secondary">{{ __('messages.Subtotal') }}</span>
            <strong id="sum-subtotal" class="font-semibold text-fg-primary tabular-nums">{{ $currency }}0.00</strong>
          </div>
          <div class="flex justify-between gap-3 text-success" id="sum-discount-row" style="display:none">
            <span>{{ __('messages.Discount') }} <span id="sum-coupon-code" class="text-xs"></span></span>
            <strong id="sum-discount" class="font-semibold tabular-nums">-{{ $currency }}0.00</strong>
          </div>
          <div class="flex justify-between gap-3" id="sum-tax-row" style="display:none">
            <span class="text-fg-secondary">{{ __('messages.Tax') }} <span id="sum-tax-rate" class="text-xs text-fg-muted"></span></span>
            <strong id="sum-tax" class="font-semibold text-fg-primary tabular-nums">{{ $currency }}0.00</strong>
          </div>
          <div class="flex justify-between gap-3" id="sum-shipping-row" style="display:none">
            <span class="text-fg-secondary">{{ __('messages.Shipping') }}</span>
            <strong id="sum-shipping" class="font-semibold text-fg-primary tabular-nums">{{ $currency }}0.00</strong>
          </div>
          <div class="flex justify-between items-baseline gap-3 border-t border-line-subtle pt-4">
            <span class="text-base font-bold text-fg-primary">{{ __('messages.GrandTotal') }}</span>
            <strong id="sum-grand" class="text-2xl font-extrabold text-fg-primary tabular-nums">{{ $currency }}0.00</strong>
          </div>
        </div>

        <hr class="border-0 m-0 h-0" id="payment-divider">

        <div class="px-5 sm:px-6 pb-6">
          <div id="address-error" class="mb-3 rounded-xl border border-danger/30 bg-danger/5 px-4 py-3 text-danger text-sm hidden" role="alert"></div>
          <div id="place-order-section">
            <button class="btn btn-primary btn-lg btn-block" id="btnPlaceOrder">
              <span id="btn-text" class="inline-flex items-center gap-2">
                <x-store.icon name="shield-check" class="w-5 h-5" />{{ __('messages.PlaceOrder') }}
              </span>
              <span id="btn-spinner" class="hidden inline-flex items-center gap-2">
                <svg class="animate-spin w-5 h-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                {{ __('messages.Processing') }}
              </span>
            </button>
          </div>
        </div>
      </div>
    </aside>
  </div>
</div>

<style>
  /* Numbered steps: hidden steps (display:none) don't increment the counter. */
  .co-steps { counter-reset: co-step; }
  .co-step {
    counter-increment: co-step;
    border-radius: 1.75rem;
    border: 1px solid rgb(var(--color-border-subtle));
    background: rgb(var(--color-bg-surface));
    box-shadow: var(--shadow-sm);
    padding: 1.25rem;
  }
  @media (min-width: 640px) { .co-step { padding: 1.75rem; } }
  .co-step-title {
    display: flex; align-items: center; gap: .75rem;
    margin-bottom: 1.25rem;
    font-size: 1.125rem; line-height: 1.5rem; font-weight: 800; letter-spacing: -0.01em;
    color: rgb(var(--color-fg-primary));
  }
  .co-step-title::before {
    content: counter(co-step);
    display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
    width: 2rem; height: 2rem; border-radius: 9999px;
    font-size: .875rem; font-weight: 800;
    background: rgb(var(--color-accent-500));
    color: #fff;
  }

  /* Summary lines: thumb | name + unit price | line total, then qty + remove. */
  .co-line {
    display: grid;
    grid-template-columns: 56px minmax(0, 1fr) auto;
    grid-template-areas: "thumb info total" "thumb actions actions";
    column-gap: .875rem;
    row-gap: .5rem;
    padding: .875rem 0;
  }
  .co-thumb {
    grid-area: thumb;
    width: 56px; height: 56px; object-fit: cover; border-radius: .875rem;
    border: 1px solid rgb(var(--color-border-subtle));
    background: rgb(var(--color-bg-muted));
  }
  .co-line .co-info { grid-area: info; }
  .co-line .js-line { grid-area: total; text-align: end; font-weight: 700; font-variant-numeric: tabular-nums; color: rgb(var(--color-fg-primary)); }
  .co-line .co-actions { grid-area: actions; display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
  .co-line .qty-stepper { border-radius: 9999px; }
  .co-line .qty-stepper button { width: 1.875rem; height: 1.875rem; }
  .co-line .qty-stepper input { width: 2.25rem; height: 1.875rem; }

  /* Payment methods: selectable cards (builds on the shared .pay-option). */
  .pay-methods { display: grid; gap: .75rem; }
  #payment-methods .pay-option {
    position: relative; margin: 0;
    border-width: 1px; border-radius: 1.25rem;
    background: rgb(var(--color-bg-surface));
  }
  #payment-methods .pay-option:has(.pay-radio:checked) {
    border-color: rgb(var(--color-accent-500));
    background: rgb(var(--color-accent-500) / .05);
    box-shadow: 0 0 0 1px rgb(var(--color-accent-500));
  }
  #payment-methods .pay-option:has(.pay-radio:focus-visible) {
    outline: 2px solid rgb(var(--color-accent-500) / .6); outline-offset: 2px;
  }
  .pay-option .pay-radio { position: absolute; opacity: 0; pointer-events: none; }
  .pay-header { display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: 1rem 1.125rem; }
  .pay-icon {
    width: 2.75rem; height: 2.75rem; border-radius: .875rem; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: rgb(var(--color-bg-muted));
    color: rgb(var(--color-fg-secondary));
    transition: background-color .15s, color .15s;
  }
  .pay-option:has(.pay-radio:checked) .pay-icon {
    background: rgb(var(--color-accent-500) / .12);
    color: rgb(var(--color-accent-500));
  }
  .pay-check {
    width: 1.375rem; height: 1.375rem; border-radius: 9999px; flex-shrink: 0;
    border: 2px solid rgb(var(--color-border-strong));
    transition: border-color .15s, box-shadow .15s;
  }
  .pay-option .pay-radio:checked ~ .pay-inner .pay-check {
    border-color: rgb(var(--color-accent-500));
    box-shadow: inset 0 0 0 4px rgb(var(--color-bg-surface)), inset 0 0 0 10px rgb(var(--color-accent-500));
  }
  .pay-body { display: none; padding: 0 1.125rem 1.125rem; }
  .pay-option .pay-radio:checked ~ .pay-inner .pay-body { display: block; }
  .pay-body .alert { border-radius: .875rem; }

  .pay-option-disabled { cursor: not-allowed; }
  .pay-option-disabled .pay-inner { opacity: .55; }
  #payment-methods .pay-option-disabled { background: rgb(var(--color-bg-muted)); }
  #payment-methods .pay-option-disabled:hover { border-color: rgb(var(--color-border-subtle)); }
  .pay-body-warning { display: block !important; }

  /* Shipping methods: selectable cards (rendered by the script below). */
  .ship-option:has(input:checked) {
    border-color: rgb(var(--color-accent-500));
    background: rgb(var(--color-accent-500) / .05);
    box-shadow: 0 0 0 1px rgb(var(--color-accent-500));
  }

  .stripe-card-element {
    padding: .75rem 1rem;
    border: 1px solid rgb(var(--color-border-subtle));
    border-radius: .75rem;
    background: rgb(var(--color-bg-elevated));
    transition: border-color .2s;
  }
  .stripe-card-element.StripeElement--focus {
    border-color: rgb(var(--color-accent-500));
    box-shadow: 0 0 0 3px rgb(var(--color-accent-500) / .18);
  }
  .stripe-card-element.StripeElement--invalid {
    border-color: rgb(var(--color-danger));
  }
</style>

@if($stripeKey)
<script src="https://js.stripe.com/v3/"></script>
@endif

<script>
(function(){
  var currencyMeta = document.querySelector('meta[name="currency"]');
  var csrfMeta     = document.querySelector('meta[name="csrf-token"]');
  var CURRENCY     = currencyMeta ? currencyMeta.content : @json($currency);
  var PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  var CSRF         = csrfMeta ? csrfMeta.content : '';
  var NOIMG        = @json(asset('images/products/no-image.png'));
  var STRIPE_KEY   = @json($stripeKey ?? '');
  var T_PREORDER   = @json(__('messages.PreOrder'));
  var T_REMOVE     = @json(__('messages.Remove'));
  var T_DECR       = @json(__('messages.Decrease'));
  var T_INCR       = @json(__('messages.Increase'));
  var T_QTY        = @json(__('messages.Qty'));

  function fmt(v){ return CURRENCY + Number(v||0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS }); }
  function esc(s){ return String(s || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

  function getCart(){
    if (window.CartLS && typeof window.CartLS.get === 'function') return window.CartLS.get();
    try {
      var raw = JSON.parse(localStorage.getItem('shop.cart.v1')||'{}');
      if (!raw || !Array.isArray(raw.items)) return { items:[], currency:CURRENCY, subtotal:0, grand:0 };
      raw.subtotal = raw.items.reduce(function(a,i){ return a + (Number(i.price)||0)*(Number(i.qty)||0); }, 0);
      raw.grand = raw.subtotal;
      return raw;
    } catch(e){ return { items:[], currency:CURRENCY, subtotal:0, grand:0 }; }
  }

  function extractIds(item){
    var pid  = item.product_id != null ? Number(item.product_id) : null;
    var pvid = item.product_variant_id != null ? Number(item.product_variant_id) : null;
    if (pid == null){
      var parts = String(item.id||'').split(':');
      pid  = Number(parts[0] || 0) || 0;
      pvid = (pvid != null) ? pvid : (parts[1] ? Number(parts[1]) : null);
    }
    return { product_id: pid, product_variant_id: pvid };
  }

  // Server unit prices from the last quote, keyed like the quote's `lines[].key`
  // ("productId" or "productId:variantId"). Customer-tier prices can differ from
  // the list price stored in the cart; the lines must add up to the server subtotal.
  var serverPrices = {};
  function lineKey(it){
    var ids = extractIds(it);
    return ids.product_variant_id != null ? (ids.product_id + ':' + ids.product_variant_id) : String(ids.product_id);
  }
  function unitPrice(it){
    var p = serverPrices[lineKey(it)];
    return (p != null && !isNaN(Number(p))) ? Number(p) : (Number(it.price) || 0);
  }

  var listEl   = document.getElementById('summary-list');
  var emptyEl  = document.getElementById('summary-empty');
  var subEl    = document.getElementById('sum-subtotal');
  var grandEl  = document.getElementById('sum-grand');
  var btn      = document.getElementById('btnPlaceOrder');
  var btnText  = document.getElementById('btn-text');
  var btnSpin  = document.getElementById('btn-spinner');
  var paySec   = document.getElementById('payment-section');
  var payDiv   = document.getElementById('payment-divider');
  var placeSec = document.getElementById('place-order-section');

  var stripe, cardElement;
  if (STRIPE_KEY) {
    stripe = Stripe(STRIPE_KEY);
    var elements = stripe.elements();
    var isDark = document.documentElement.classList.contains('dark');
    cardElement = elements.create('card', {
      style: {
        base: {
          fontSize: '15px',
          color: isDark ? '#e6e7eb' : '#111827',
          fontFamily: 'Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
          '::placeholder': { color: isDark ? '#6b7280' : '#9ca3af' }
        },
        invalid: { color: '#ef4444' }
      }
    });
    cardElement.mount('#stripe-card-element');
    cardElement.on('change', function(event) {
      var errEl = document.getElementById('stripe-card-errors');
      errEl.textContent = event.error ? event.error.message : '';
    });
  }

  function render(){
    renderLines();
    // Pull authoritative subtotal/tax/shipping/total (and shipping methods) from the server.
    if ((getCart().items || []).length) refreshQuote();
  }

  function renderLines(){
    var cart = getCart();

    if (!cart.items || !cart.items.length){
      emptyEl.classList.remove('hidden');
      listEl.innerHTML = '';
      subEl.textContent   = fmt(0);
      grandEl.textContent = fmt(0);
      if (paySec)   paySec.classList.add('hidden');
      if (payDiv)   payDiv.classList.add('hidden');
      if (placeSec) placeSec.classList.add('hidden');
      return;
    }

    emptyEl.classList.add('hidden');
    if (paySec)   paySec.classList.remove('hidden');
    if (payDiv)   payDiv.classList.remove('hidden');
    if (placeSec) placeSec.classList.remove('hidden');
    listEl.innerHTML = '';

    cart.items.forEach(function(it){
      var row = document.createElement('div');
      row.className = 'co-line';
      row.dataset.id = it.id;

      var variantBadge  = it.variant_name ? '<div class="mt-1"><span class="chip chip-sm">'+ esc(it.variant_name) +'</span></div>' : '';
      var preorderBadge = it.is_preorder ? '<div class="mt-1"><span class="chip chip-sm chip-warning">'+ T_PREORDER +'</span></div>' : '';

      row.innerHTML =
        '<img class="co-thumb" src="'+ esc(it.image || NOIMG) +'" alt="'+ esc(it.name||'') +'">' +
        '<div class="co-info min-w-0">' +
          '<div class="text-sm font-semibold text-fg-primary leading-snug line-clamp-2" title="'+ esc(it.name||'') +'">'+ esc(it.name||'') +'</div>' +
          variantBadge +
          preorderBadge +
          '<div class="text-xs text-fg-muted mt-1 tabular-nums">'+ fmt(unitPrice(it)) +'</div>' +
        '</div>' +
        '<div class="js-line text-sm">'+ fmt(unitPrice(it)*(Number(it.qty)||0)) +'</div>' +
        '<div class="co-actions">' +
          '<div class="qty-stepper">' +
            '<button class="js-dec" type="button" aria-label="'+ T_DECR +'">−</button>' +
            '<input type="number" class="js-qty" value="'+ (it.qty||1) +'" min="1" aria-label="'+ T_QTY +'">' +
            '<button class="js-inc" type="button" aria-label="'+ T_INCR +'">+</button>' +
          '</div>' +
          '<button class="js-remove inline-flex items-center justify-center w-8 h-8 rounded-full text-fg-muted hover:text-danger hover:bg-danger/10 transition-colors" type="button" title="'+ T_REMOVE +'" aria-label="'+ T_REMOVE +'">' +
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-4 h-4"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>' +
          '</button>' +
        '</div>';

      listEl.appendChild(row);
    });

    var sub = cart.items.reduce(function(a,i){ return a + unitPrice(i)*(Number(i.qty)||0); }, 0);
    subEl.textContent   = fmt(sub);
    grandEl.textContent = fmt(sub);
  }

  listEl.addEventListener('click', function(e){
    var row = e.target.closest('.co-line'); if(!row) return;
    var id  = row.dataset.id;

    if (e.target.closest('.js-dec')) {
      var inp = row.querySelector('.js-qty');
      var v   = Math.max(1, parseInt(inp.value||'1',10) - 1);
      inp.value = v;
      if (window.CartLS && CartLS.setQty) CartLS.setQty(id, v);
      render();
    }
    if (e.target.closest('.js-inc')) {
      var inp = row.querySelector('.js-qty');
      var v   = Math.max(1, parseInt(inp.value||'1',10) + 1);
      inp.value = v;
      if (window.CartLS && CartLS.setQty) CartLS.setQty(id, v);
      render();
    }
    if (e.target.closest('.js-remove')) {
      if (window.CartLS && CartLS.remove) CartLS.remove(id);
      render();
    }
  });

  listEl.addEventListener('change', function(e){
    var inp = e.target.closest('.js-qty'); if(!inp) return;
    var row = inp.closest('.co-line');
    var id  = row.dataset.id;
    var v   = Math.max(1, parseInt(inp.value||'1',10));
    inp.value = v;
    if (window.CartLS && CartLS.setQty) CartLS.setQty(id, v);
    render();
  });

  window.addEventListener('cart:changed', render);

  function getSelectedPaymentMethod() {
    var checked = document.querySelector('input[name="payment_method"]:checked');
    return checked ? checked.value : 'cod';
  }

  function setLoading(loading) {
    btn.disabled = loading;
    btnText.classList.toggle('hidden', loading);
    btnSpin.classList.toggle('hidden', !loading);
  }

  var IS_GUEST           = @json($guestMode);
  var THANKYOU_URL       = IS_GUEST ? @json(route('store.order_placed')) : "{{ url('/online_store/thank-you') }}";
  var CREATE_URL         = "{{ route('store.orders.store') }}";
  var PAYMENT_INTENT_URL = "{{ route('store.payment.intent') }}";
  var QUOTE_URL          = "{{ route('store.checkout.quote') }}";

  // ---- Address + shipping method + server quote state ----
  var addr = {
    name:    document.getElementById('ship-name'),
    phone:   document.getElementById('ship-phone'),
    address: document.getElementById('ship-address'),
    city:    document.getElementById('ship-city'),
    state:   document.getElementById('ship-state'),
    zip:     document.getElementById('ship-zip'),
    country: document.getElementById('ship-country')
  };
  var shipSection = document.getElementById('shipping-method-section');
  var shipDivider = document.getElementById('shipping-method-divider');
  var shipListEl  = document.getElementById('shipping-methods');
  var shipEmptyEl = document.getElementById('shipping-methods-empty');
  var addrErrEl   = document.getElementById('address-error');
  var taxRow      = document.getElementById('sum-tax-row');
  var taxEl       = document.getElementById('sum-tax');
  var taxRateEl   = document.getElementById('sum-tax-rate');
  var shipRow     = document.getElementById('sum-shipping-row');
  var shipCostEl  = document.getElementById('sum-shipping');

  var quote = { subtotal: 0, tax: 0, tax_rate: 0, shipping_cost: 0, total: 0, shipping_required: false };
  var selectedShipping = null;
  var quoteTimer = null;
  var appliedCoupon = '';

  var couponInput = document.getElementById('coupon-input');
  var couponApply = document.getElementById('coupon-apply');
  var couponRemove = document.getElementById('coupon-remove');
  var couponMsg = document.getElementById('coupon-msg');
  var discountRow = document.getElementById('sum-discount-row');
  var discountEl = document.getElementById('sum-discount');
  var couponCodeEl = document.getElementById('sum-coupon-code');

  function addrVal(k){ return addr[k] ? String(addr[k].value || '').trim() : ''; }

  function buildItems(cart){
    var items = (cart.items || []).map(function(i){
      var ids = extractIds(i);
      return {
        product_id:         Number(ids.product_id || 0),
        product_variant_id: (ids.product_variant_id != null ? Number(ids.product_variant_id) : null),
        qty:                Number(i.qty||1)
      };
    });
    return items.filter(function(x){ return x.product_id > 0 && x.qty > 0; });
  }

  function getSelectedShippingMethod(){
    var checked = document.querySelector('input[name="shipping_method"]:checked');
    return checked ? Number(checked.value) : null;
  }

  function renderShippingMethods(methods){
    if (!shipListEl) return;
    if (!methods || !methods.length){
      shipListEl.innerHTML = '';
      if (shipEmptyEl) shipEmptyEl.classList.remove('hidden');
      selectedShipping = null;
      return;
    }
    if (shipEmptyEl) shipEmptyEl.classList.add('hidden');

    // Keep prior selection if still available, else default to first.
    var ids = methods.map(function(m){ return Number(m.id); });
    if (selectedShipping == null || ids.indexOf(Number(selectedShipping)) === -1) {
      selectedShipping = ids[0];
    }

    shipListEl.innerHTML = methods.map(function(m){
      var checked = Number(m.id) === Number(selectedShipping) ? 'checked' : '';
      return '<label class="ship-option flex items-center justify-between gap-3 px-4 py-3.5 rounded-2xl border border-line-subtle bg-bg-surface cursor-pointer transition-colors hover:border-line-strong">' +
        '<span class="flex items-center gap-3 min-w-0">' +
          '<input type="radio" name="shipping_method" class="radio !w-5 !h-5 shrink-0" value="'+ m.id +'" '+ checked +'>' +
          '<span class="font-semibold text-fg-primary">'+ esc(m.name) +'</span>' +
        '</span>' +
        '<strong class="font-bold text-fg-primary tabular-nums">'+ fmt(m.price) +'</strong>' +
      '</label>';
    }).join('');
  }

  function applyQuote(q){
    quote = q;
    // Discount
    var disc = Number(q.discount || 0);
    if (discountRow) discountRow.style.display = disc > 0 ? '' : 'none';
    if (discountEl) discountEl.textContent = '-' + fmt(disc);
    if (couponCodeEl) couponCodeEl.textContent = q.coupon_code ? ('('+ q.coupon_code +')') : '';
    // Tax
    if (taxRow) taxRow.style.display = (Number(q.tax) > 0) ? '' : 'none';
    if (taxEl)  taxEl.textContent = fmt(q.tax);
    if (taxRateEl) taxRateEl.textContent = Number(q.tax_rate) > 0 ? ('('+ Number(q.tax_rate) +'%)') : '';
    // Shipping
    if (shipRow) shipRow.style.display = (Number(q.shipping_cost) > 0) ? '' : 'none';
    if (shipCostEl) shipCostEl.textContent = fmt(q.shipping_cost);
    // Grand total from server
    grandEl.textContent = fmt(q.total);
    if (subEl) subEl.textContent = fmt(q.subtotal);
  }

  function refreshQuote(){
    var cart = getCart();
    var items = buildItems(cart);
    if (!items.length) return;

    fetch(QUOTE_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify({
        items: items,
        country: addrVal('country'),
        state: addrVal('state'),
        shipping_method_id: getSelectedShippingMethod(),
        coupon_code: appliedCoupon || null
      })
    })
    .then(function(res){ return res.json().then(function(d){ if(!res.ok) throw d; return d; }); })
    .then(function(data){
      // Per-line server prices (tier prices): show them on the lines and write them
      // back to the stored cart so the mini cart / receipt agree. setPrices only
      // saves (-> cart:changed -> render -> one more quote) when a price changed.
      if (Array.isArray(data.lines)) {
        serverPrices = {};
        data.lines.forEach(function(l){ if (l && l.key != null) serverPrices[String(l.key)] = Number(l.price); });
        var byId = {};
        (getCart().items || []).forEach(function(it){ var k = lineKey(it); if (k in serverPrices) byId[String(it.id)] = serverPrices[k]; });
        if (window.CartLS && typeof window.CartLS.setPrices === 'function') window.CartLS.setPrices(byId);
        else renderLines();
      }
      if (shipSection) shipSection.classList.toggle('hidden', !data.shipping_required);
      if (shipDivider) shipDivider.style.display = data.shipping_required ? '' : 'none';
      renderShippingMethods(data.shipping_methods || []);
      // Re-read selection after render then recompute shipping cost locally for display.
      var chosen = getSelectedShippingMethod();
      var cost = 0;
      (data.shipping_methods || []).forEach(function(m){ if (Number(m.id) === Number(chosen)) cost = Number(m.price); });

      var discount = Number(data.discount || 0);
      applyQuote({
        subtotal: data.subtotal,
        discount: discount,
        coupon_code: data.coupon_code,
        tax: data.tax,
        tax_rate: data.tax_rate,
        shipping_cost: cost,
        total: Math.max(0, Number(data.subtotal) - discount) + Number(data.tax) + cost,
        shipping_required: data.shipping_required
      });

      // Coupon feedback.
      if (couponMsg) {
        if (data.coupon_error) {
          couponMsg.textContent = data.coupon_error;
          couponMsg.className = 'text-xs mt-2 text-danger';
          appliedCoupon = ''; // invalid → drop it
          if (couponRemove) couponRemove.classList.add('hidden');
        } else if (data.coupon_code) {
          couponMsg.textContent = @json(__('messages.CouponApplied'));
          couponMsg.className = 'text-xs mt-2 text-success font-semibold';
          if (couponRemove) couponRemove.classList.remove('hidden');
        } else {
          couponMsg.textContent = '';
          if (couponRemove) couponRemove.classList.add('hidden');
        }
      }
    })
    .catch(function(err){ /* keep last known totals on transient errors */ });
  }

  if (couponApply) couponApply.addEventListener('click', function(){
    appliedCoupon = (couponInput.value || '').trim();
    refreshQuote();
  });
  if (couponRemove) couponRemove.addEventListener('click', function(){
    appliedCoupon = ''; if (couponInput) couponInput.value = '';
    if (couponMsg) couponMsg.textContent = '';
    refreshQuote();
  });

  function scheduleQuote(){
    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(refreshQuote, 350);
  }

  // Recompute when the region changes or a shipping method is picked.
  ['country','state'].forEach(function(k){
    if (addr[k]) addr[k].addEventListener('input', scheduleQuote);
  });
  if (shipListEl) shipListEl.addEventListener('change', function(e){
    if (e.target && e.target.name === 'shipping_method') {
      selectedShipping = Number(e.target.value);
      refreshQuote();
    }
  });

  function validateAddress(){
    var missing = [];
    if (!addrVal('name'))    missing.push('name');
    if (!addrVal('phone'))   missing.push('phone');
    if (!addrVal('address')) missing.push('address');
    if (!addrVal('country')) missing.push('country');
    if (missing.length){
      if (addrErrEl){ addrErrEl.textContent = '{{ __("messages.CustomerInfoIncomplete") }}'; addrErrEl.classList.remove('hidden'); }
      return false;
    }
    if (addrErrEl) addrErrEl.classList.add('hidden');
    if (quote.shipping_required && !getSelectedShippingMethod()){
      if (addrErrEl){ addrErrEl.textContent = '{{ __("messages.ShippingMethodRequired") }}'; addrErrEl.classList.remove('hidden'); }
      return false;
    }
    return true;
  }

  if (btn) {
    btn.addEventListener('click', function(){
      var cart = getCart();
      if (!cart.items || !cart.items.length) { alert('{{ __("messages.YourCartIsEmpty") }}'); return; }

      var items = cart.items.map(function(i){
        var ids = extractIds(i);
        return {
          product_id:         Number(ids.product_id || 0),
          product_variant_id: (ids.product_variant_id != null ? Number(ids.product_variant_id) : null),
          qty:                Number(i.qty||1),
          price:              Number(i.price||0),
          name:               i.name || null
        };
      });

      items = items.filter(function(x){ return x.product_id > 0 && x.qty > 0 && x.price >= 0; });
      if (!items.length){ alert('{{ __("messages.YourCartIsEmpty") }}'); return; }

      if (!validateAddress()) { return; }

      var paymentMethod = getSelectedPaymentMethod();
      setLoading(true);

      if (paymentMethod === 'credit_card') {
        handleStripePayment(items, cart);
      } else {
        submitOrder(items, cart, paymentMethod, null);
      }
    });
  }

  function handleStripePayment(items, cart) {
    if (!stripe || !cardElement) {
      alert('Stripe is not available.');
      setLoading(false);
      return;
    }

    // Amount is computed SERVER-side from items + shipping; never sent from here.
    fetch(PAYMENT_INTENT_URL, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': CSRF
      },
      body: JSON.stringify({
        items: buildItems(cart),
        shipping_method_id: getSelectedShippingMethod(),
        country: addrVal('country'),
        state: addrVal('state'),
        coupon_code: appliedCoupon || null
      })
    })
    .then(function(res){
      if (!res.ok) return res.json().then(function(e){ throw e; });
      return res.json();
    })
    .then(function(data){
      return stripe.confirmCardPayment(data.clientSecret, {
        payment_method: { card: cardElement }
      });
    })
    .then(function(result){
      if (result.error) {
        document.getElementById('stripe-card-errors').textContent = result.error.message;
        setLoading(false);
        return;
      }
      if (result.paymentIntent && result.paymentIntent.status === 'succeeded') {
        submitOrder(items, cart, 'credit_card', result.paymentIntent.id);
      } else {
        alert('{{ __("messages.PaymentFailed") }}');
        setLoading(false);
      }
    })
    .catch(function(err){
      console.error(err);
      var msg = (err && (err.message || err.error)) || '{{ __("messages.PaymentFailed") }}';
      alert(msg);
      setLoading(false);
    });
  }

  function submitOrder(items, cart, paymentMethod, stripePaymentIntentId) {
    var payload = {
      items: items,
      payment_method: paymentMethod,
      stripe_payment_intent_id: stripePaymentIntentId,
      shipping_method_id: getSelectedShippingMethod(),
      coupon_code: appliedCoupon || null,
      customer_name: addrVal('name'),
      customer_phone: addrVal('phone'),
      shipping_address: addrVal('address'),
      shipping_city: addrVal('city'),
      shipping_state: addrVal('state'),
      shipping_zip: addrVal('zip'),
      shipping_country: addrVal('country')
    };
    if (IS_GUEST) {
      var emailEl = document.getElementById('ship-email');
      payload.customer_email = emailEl ? (String(emailEl.value || '').trim() || null) : null;
    }

    fetch(CREATE_URL, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': CSRF
      },
      body: JSON.stringify(payload)
    })
    .then(function(res){
      if (!res.ok) return res.json().then(function(e){ throw e || new Error('Request failed'); });
      return res.json();
    })
    .then(function(order){
      var subtotal = cart.items.reduce(function(a,i){ return a + (Number(i.price)||0)*(Number(i.qty)||0); }, 0);
      // Prefer the server-quoted subtotal (customer-tier prices), so the receipt adds up to the order total.
      if (Number(quote.subtotal) > 0) subtotal = Number(quote.subtotal);
      var receipt  = {
        order_id: order.id,
        order_no: order.ref || order.code || ('#'+order.id),
        placed_at: new Date().toISOString(),
        currency: cart.currency || CURRENCY,
        items: cart.items,
        payment_method: paymentMethod,
        payment_status: order.payment_status || 'pending',
        totals: { subtotal: subtotal.toFixed(PRICE_DECIMALS), discount: Number(quote.discount||0).toFixed(PRICE_DECIMALS), tax: Number(quote.tax||0).toFixed(PRICE_DECIMALS), shipping: Number(quote.shipping_cost||0).toFixed(PRICE_DECIMALS), grand: Number(order.total||subtotal).toFixed(PRICE_DECIMALS) }
      };
      try { localStorage.setItem('shop.last_order', JSON.stringify(receipt)); } catch(e){}

      // Redirect gateways (PayPal / Paystack / Flutterwave): the order exists
      // as payment-pending — hand the customer to the gateway to approve.
      // Keep a cart backup so a cancel can restore it.
      if (['paypal', 'paystack', 'flutterwave', 'razorpay'].indexOf(paymentMethod) !== -1 && order.approve_url) {
        try { localStorage.setItem('shop.cart.backup', JSON.stringify(cart)); } catch(e){}
        try { if (window.CartLS && CartLS.clear) CartLS.clear(); else localStorage.removeItem('shop.cart.v1'); } catch(e){}
        window.location.href = order.approve_url;
        return;
      }

      try { if (window.CartLS && CartLS.clear) CartLS.clear(); else localStorage.removeItem('shop.cart.v1'); } catch(e){}
      try { localStorage.removeItem('shop.cart.backup'); } catch(e){}
      window.location.href = THANKYOU_URL;
    })
    .catch(function(err){
      console.error(err);
      var msg = (err && (err.message || err.error)) || '{{ __("messages.CouldNotPlaceOrder") }}';
      if (err && Array.isArray(err.items) && err.items.length) {
        msg = '{{ __("messages.InsufficientStockFor") }}\n' + err.items.map(function(x){
          return (x.name || ('#'+x.product_id)) + ' — {{ __("messages.Available") }}: ' + x.available + ', {{ __("messages.Required") }}: ' + x.required;
        }).join('\n');
      }
      alert(msg);
      setLoading(false);
    });
  }

  // Back from a redirect gateway without paying: restore the backed-up cart
  // (the order that was created for the attempt was cancelled server-side).
  (function(){
    var q = new URLSearchParams(window.location.search);
    var gw = ['paypal', 'paystack', 'flutterwave', 'razorpay'].find(function(g){ return q.get(g); }) || null;
    var st = gw ? q.get(gw) : null;
    if (st !== 'cancelled' && st !== 'failed') return;
    try {
      var backup = JSON.parse(localStorage.getItem('shop.cart.backup') || 'null');
      if (backup && Array.isArray(backup.items) && backup.items.length) {
        localStorage.setItem('shop.cart.v1', JSON.stringify(backup));
      }
      localStorage.removeItem('shop.cart.backup');
    } catch(e){}
    // Clean the query string so a refresh doesn't re-trigger the notice.
    try { history.replaceState(null, '', window.location.pathname); } catch(e){}
    var MSGS = {
      paypal:      { cancelled: @json(__('messages.PayPalCancelled')),      failed: @json(__('messages.PayPalFailed')) },
      paystack:    { cancelled: @json(__('messages.PaystackCancelled')),    failed: @json(__('messages.PaystackFailed')) },
      flutterwave: { cancelled: @json(__('messages.FlutterwaveCancelled')), failed: @json(__('messages.FlutterwaveFailed')) },
      razorpay:    { cancelled: @json(__('messages.RazorpayCancelled')),    failed: @json(__('messages.RazorpayFailed')) }
    };
    alert(MSGS[gw][st]);
  })();

  render();
})();
</script>
@endsection
