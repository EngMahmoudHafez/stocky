@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? '$';
  use App\Models\StoreSetting;

  $s = $s ?? StoreSetting::first();
@endphp

<div class="container pt-8 pb-16 lg:pt-12 lg:pb-20" id="ty-app">
  <div class="max-w-2xl mx-auto">
    <div id="ty-empty" class="empty-state hidden rounded-3xl border border-dashed border-line-strong bg-bg-surface">
      <div class="empty-icon"><x-store.icon name="cart" class="w-7 h-7" /></div>
      <h3>{{ __('messages.NoRecentOrder') }}</h3>
      <a href="{{ route('store.shop') }}" class="btn btn-primary mt-4">{{ __('messages.GoToShop') }}</a>
    </div>

    <div id="ty-receipt" class="hidden">
      <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-md overflow-hidden">

        {{-- Confirmation --}}
        <div class="px-6 sm:px-10 pt-10 pb-8 text-center border-b border-line-subtle"
             style="background: radial-gradient(520px 240px at 50% 0%, rgb(var(--color-accent-500) / .14), transparent 70%);">
          <div class="mx-auto w-20 h-20 rounded-full flex items-center justify-center bg-success/10 text-success ring-8 ring-success/5">
            <x-store.icon name="check-circle" class="w-11 h-11" stroke="1.75" />
          </div>
          <div class="section-kicker justify-center mt-6 mb-2">{{ __('messages.OrderPlaced') }}</div>
          <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-fg-primary">{{ __('messages.ThankYou') }}</h1>
          <div class="mt-6 flex flex-col items-center gap-2">
            <div class="chip !text-base !font-extrabold !px-4 !py-1.5 !text-fg-primary tabular-nums" id="ty-no" dir="ltr">#—</div>
            <div class="text-fg-muted text-sm" id="ty-date">—</div>
          </div>
        </div>

        <div class="px-6 sm:px-10 py-8 space-y-6">
          <div id="ty-payment-info" class="hidden">
            <div class="flex items-center gap-3 p-4 rounded-2xl bg-bg-muted">
              <span id="ty-payment-icon" class="text-xl w-10 h-10 rounded-xl bg-bg-surface inline-flex items-center justify-center shrink-0"></span>
              <div>
                <div class="font-bold text-sm text-fg-primary" id="ty-payment-label"></div>
                <div class="text-xs" id="ty-payment-status"></div>
              </div>
            </div>
          </div>

          <div>
            <h2 class="text-lg font-extrabold tracking-tight text-fg-primary mb-2">{{ __('messages.OrderSummary') }}</h2>
            <div id="ty-list" class="divide-y divide-line-subtle"></div>
          </div>

          <div class="space-y-3 text-sm border-t border-line-subtle pt-5">
            <div class="flex justify-between gap-3">
              <span class="text-fg-secondary">{{ __('messages.Subtotal') }}</span>
              <strong class="font-semibold text-fg-primary tabular-nums" id="ty-subtotal">{{ $currency }}0.00</strong>
            </div>
            <div class="flex justify-between gap-3 text-success" id="ty-discount-row" style="display:none">
              <span>{{ __('messages.Discount') }}</span>
              <strong class="font-semibold tabular-nums" id="ty-discount">{{ $currency }}0.00</strong>
            </div>
            <div class="flex justify-between gap-3" id="ty-tax-row" style="display:none">
              <span class="text-fg-secondary">{{ __('messages.Tax') }}</span>
              <strong class="font-semibold text-fg-primary tabular-nums" id="ty-tax">{{ $currency }}0.00</strong>
            </div>
            <div class="flex justify-between gap-3" id="ty-shipping-row" style="display:none">
              <span class="text-fg-secondary">{{ __('messages.Shipping') }}</span>
              <strong class="font-semibold text-fg-primary tabular-nums" id="ty-shipping">{{ $currency }}0.00</strong>
            </div>
            <div class="flex justify-between items-baseline gap-3 border-t border-line-subtle pt-4">
              <span class="text-base font-bold text-fg-primary">{{ __('messages.GrandTotal') }}</span>
              <strong class="text-2xl font-extrabold text-fg-primary tabular-nums" id="ty-grand">{{ $currency }}0.00</strong>
            </div>
          </div>

          <div class="flex gap-2 flex-wrap pt-2">
            <a href="{{ route('store.shop') }}" class="btn btn-primary">
              <x-store.icon name="bag" class="w-4 h-4" />{{ __('messages.ContinueShopping') }}
            </a>
            {{-- Phase 4 – W2-C: guests follow their order with order number + phone --}}
            <a href="{{ route('store.order_lookup') }}" class="btn btn-secondary">
              <x-store.icon name="search" class="w-4 h-4" />{{ __('storefront.lookup_title') }}
            </a>
            <button type="button" class="btn btn-ghost" id="ty-print">
              <x-store.icon name="printer" class="w-4 h-4" />{{ __('messages.Print') }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <div class="text-xs text-fg-muted text-center mt-4">
      {{ __('messages.ReceiptSavedInBrowser') }}
    </div>
  </div>
</div>

<style>
  .ty-thumb { width:56px; height:56px; object-fit:cover; border-radius:.875rem; border:1px solid rgb(var(--color-border-subtle)); background: rgb(var(--color-bg-muted)); flex-shrink:0; }
  .ty-line  { display:flex; align-items:center; gap:.875rem; padding:.875rem 0; }
</style>

<script>
(function(){
  const CURRENCY = document.querySelector('meta[name="currency"]')?.content || @json($currency);
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  const NOIMG    = @json(asset('images/products/no-image.png'));
  const fmt = v => CURRENCY + Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS });
  function esc(s){ return String(s || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

  const empty   = document.getElementById('ty-empty');
  const wrap    = document.getElementById('ty-receipt');
  const noEl    = document.getElementById('ty-no');
  const dateEl  = document.getElementById('ty-date');
  const listEl  = document.getElementById('ty-list');
  const subEl   = document.getElementById('ty-subtotal');
  const grandEl = document.getElementById('ty-grand');
  const printBtn= document.getElementById('ty-print');

  let rec = null;
  try { rec = JSON.parse(localStorage.getItem('shop.last_order') || 'null'); } catch(e){ rec = null; }

  // Landing here from a captured/verified gateway payment (PayPal, Paystack,
  // Flutterwave): the receipt was pending before the redirect — reflect paid.
  const gwQuery = new URLSearchParams(window.location.search);
  if (rec && ['paypal', 'paystack', 'flutterwave', 'razorpay'].some(g => gwQuery.get(g) === 'paid')) {
    rec.payment_status = 'paid';
    try { localStorage.setItem('shop.last_order', JSON.stringify(rec)); } catch(e){}
    try { localStorage.removeItem('shop.cart.backup'); } catch(e){}
  }

  if (!rec || !Array.isArray(rec.items) || !rec.items.length){
    empty.classList.remove('hidden');
    return;
  }

  wrap.classList.remove('hidden');
  noEl.textContent = '#' + (rec.order_no || '—');

  const dt = new Date(rec.placed_at || Date.now());
  const htmlLang = document.documentElement.getAttribute('lang') || undefined;
  dateEl.textContent = htmlLang ? dt.toLocaleString(htmlLang) : dt.toLocaleString();

  listEl.innerHTML = '';
  rec.items.forEach(it => {
    const name = esc(it.name || '');
    const line = document.createElement('div');
    line.className = 'ty-line';
    line.innerHTML = `
      <img class="ty-thumb" src="${esc(it.image || NOIMG)}" alt="${name}">
      <div class="flex-1 min-w-0">
        <div class="text-sm font-semibold text-fg-primary leading-snug line-clamp-2" title="${name}">${name}</div>
        <div class="text-xs text-fg-muted mt-0.5">{{ __('messages.Qty') }}: ${Number(it.qty||0)}</div>
      </div>
      <div class="text-sm font-bold text-fg-primary tabular-nums">${fmt((Number(it.price)||0) * (Number(it.qty)||0))}</div>
    `;
    listEl.appendChild(line);
  });

  const subtotal = Number(rec.totals?.subtotal || 0);
  subEl.textContent   = fmt(subtotal);
  grandEl.textContent = fmt(Number(rec.totals?.grand ?? subtotal));
  [['discount', 'ty-discount', '-'], ['tax', 'ty-tax', ''], ['shipping', 'ty-shipping', '']].forEach(function (r) {
    const v = Number(rec.totals?.[r[0]] || 0);
    const row = document.getElementById(r[1] + '-row');
    if (!row || !(v > 0)) return;
    row.style.display = '';
    document.getElementById(r[1]).textContent = r[2] + fmt(v);
  });

  const paymentInfo  = document.getElementById('ty-payment-info');
  const paymentIcon  = document.getElementById('ty-payment-icon');
  const paymentLabel = document.getElementById('ty-payment-label');
  const paymentStat  = document.getElementById('ty-payment-status');

  if (rec.payment_method && paymentInfo) {
    paymentInfo.classList.remove('hidden');
    const methodMap = {
      credit_card:  { icon: '💳', label: @json(__('messages.CreditCard')) },
      mobile_money: { icon: '📱', label: @json(__('messages.MobileMoney')) },
      cod:          { icon: '💵', label: @json(__('messages.CashOnDelivery')) }
    };
    const pm = methodMap[rec.payment_method] || { icon: '💰', label: rec.payment_method };
    paymentIcon.textContent  = pm.icon;
    paymentLabel.textContent = pm.label;

    const statusMap = {
      paid:    { text: @json(__('messages.Paid')),          cls: 'text-success' },
      pending: { text: @json(__('messages.PaymentPending')), cls: 'text-warning' }
    };
    const ps = statusMap[rec.payment_status] || statusMap.pending;
    paymentStat.textContent = ps.text;
    paymentStat.className   = 'text-xs font-semibold ' + ps.cls;
  }

  printBtn?.addEventListener('click', () => window.print());
})();
</script>

@endsection
