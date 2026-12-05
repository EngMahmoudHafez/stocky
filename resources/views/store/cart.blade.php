@extends('layouts.store')

@section('content')
<div class="container pt-8 pb-16 lg:pt-12 lg:pb-20" id="cart-page">
  <div class="mb-8 lg:mb-10">
    <span class="section-kicker">{{ __('messages.Cart') }}</span>
    <h1 class="section-title">{{ __('messages.YourCart') }}</h1>
  </div>

  <div id="cart-empty" class="empty-state py-16 hidden rounded-3xl border border-dashed border-line-strong bg-bg-surface">
    <div class="empty-icon !w-16 !h-16 !bg-accent-500/10 !text-accent-500">
      <x-store.icon name="cart" class="w-8 h-8" />
    </div>
    <h3 class="!text-xl !font-extrabold">{{ __('messages.YourCartEmpty') }}</h3>
    <a href="{{ route('store.shop') }}" class="btn btn-primary btn-lg mt-6">
      <x-store.icon name="bag" class="w-5 h-5" />{{ __('messages.GoToShop') }}
    </a>
  </div>

  <div id="cart-filled" class="hidden">
    <div class="grid lg:grid-cols-[minmax(0,1fr)_380px] gap-6 lg:gap-8 items-start">

      {{-- Lines --}}
      <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm">
        <ul id="cart-body" class="divide-y divide-line-subtle" role="list"></ul>
        <div class="flex items-center justify-between flex-wrap gap-2 px-4 sm:px-6 py-4 border-t border-line-subtle">
          <a href="{{ route('store.shop') }}" class="btn btn-ghost btn-sm -ms-2">
            <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.ContinueShopping') }}
          </a>
          <button type="button" class="btn btn-ghost btn-sm text-danger hover:!text-danger hover:!bg-danger/10" id="btn-clear">
            <x-store.icon name="trash" class="w-4 h-4" />{{ __('messages.ClearCart') }}
          </button>
        </div>
      </div>

      {{-- Summary --}}
      <aside class="lg:sticky lg:top-24">
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-md p-6">
          <h2 class="text-lg font-extrabold tracking-tight text-fg-primary mb-5">{{ __('messages.OrderSummary') }}</h2>
          <dl class="space-y-3 text-sm">
            <div class="flex items-center justify-between gap-3">
              <dt class="text-fg-secondary">{{ __('messages.Subtotal') }}</dt>
              <dd class="font-semibold text-fg-primary tabular-nums"><span id="subtotal-val">$0.00</span></dd>
            </div>
            <div class="flex items-center justify-between gap-3 border-t border-line-subtle pt-4 mt-4">
              <dt class="text-base font-bold text-fg-primary">{{ __('messages.GrandTotal') }}</dt>
              <dd class="text-2xl font-extrabold text-fg-primary tabular-nums"><span id="grand-val">$0.00</span></dd>
            </div>
          </dl>
          <button type="button" class="btn btn-primary btn-lg btn-block mt-6" id="btn-checkout">
            {{ __('messages.Checkout') }}
            <x-store.icon name="arrow-right" class="w-5 h-5 rtl:rotate-180" />
          </button>
          <div class="mt-4 flex items-center justify-center gap-2 text-xs text-fg-muted">
            <x-store.icon name="shield-check" class="w-4 h-4 text-success" />
            <span>{{ __('messages.SecurePayment') }}</span>
          </div>
        </div>
      </aside>
    </div>
  </div>
</div>

<script>
(function(){
  const $empty       = document.getElementById('cart-empty');
  const $filled      = document.getElementById('cart-filled');
  const $body        = document.getElementById('cart-body');
  const $subtotal    = document.getElementById('subtotal-val');
  const $grand       = document.getElementById('grand-val');
  const $btnClear    = document.getElementById('btn-clear');
  const $btnCheckout = document.getElementById('btn-checkout');

  const CURRENCY   = document.querySelector('meta[name="currency"]')?.content || '$';
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  const NOIMG      = @json(asset('images/products/no-image.png'));
  const T_REMOVE   = @json(__('messages.Remove'));
  const T_DECR     = @json(__('messages.Decrease'));
  const T_INCR     = @json(__('messages.Increase'));
  const T_VARIANT  = @json(__('messages.Variant'));
  const HIDE_PRICES = !!window.__HIDE_PRICES__;

  function money(val, currency) {
    const sym = currency || CURRENCY;
    return sym + Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS });
  }

  function escapeHtml(s){
    return String(s || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
  }

  function variantBadge(it){
    const pill = (txt) => `<span class="chip">${txt}</span>`;
    if (it.variant_name && String(it.variant_name).trim()) {
      return pill(escapeHtml(it.variant_name));
    }
    if (it.product_variant_id) {
      return pill(`${T_VARIANT} #${String(it.product_variant_id)}`);
    }
    if (typeof it.id === 'string' && it.id.includes(':')) {
      const parts = it.id.split(':');
      if (parts[1]) return pill(`${T_VARIANT} #${parts[1]}`);
    }
    return '';
  }

  function render() {
    const cart = (window.CartLS && window.CartLS.get) ? CartLS.get() : {items:[], currency:CURRENCY, subtotal:0, grand:0};

    if (!cart.items.length) {
      $empty.classList.remove('hidden');
      $filled.classList.add('hidden');
      return;
    }
    $empty.classList.add('hidden');
    $filled.classList.remove('hidden');

    $body.innerHTML = '';
    for (const it of cart.items) {
      const tr = document.createElement('li');
      tr.dataset.id = it.id;
      tr.className = 'flex gap-4 p-4 sm:p-6';

      const vBadge   = variantBadge(it);
      const imgSrc   = it.image || NOIMG;
      const safeName = escapeHtml(it.name);
      const allowOverselling = window.__ALLOW_OVERSELLING__ !== false;
      const maxAttr = (!allowOverselling && it.stock != null) ? ' max="' + Math.max(1, Number(it.stock)) + '"' : '';

      tr.innerHTML = `
        <img src="${imgSrc}" alt="${safeName}" class="w-20 h-20 sm:w-24 sm:h-24 shrink-0 object-cover rounded-2xl bg-bg-muted border border-line-subtle">
        <div class="flex-1 min-w-0 flex flex-col gap-3">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="font-bold text-fg-primary leading-snug line-clamp-2">${safeName}</div>
              ${vBadge ? `<div class="mt-1.5">${vBadge}</div>` : ''}
              <div class="text-sm text-fg-muted mt-1 tabular-nums">${HIDE_PRICES ? '—' : money(it.price, it.currency)}</div>
            </div>
            <button type="button" class="js-remove shrink-0 inline-flex items-center justify-center w-9 h-9 -mt-1 -me-1 rounded-full text-fg-muted hover:text-danger hover:bg-danger/10 transition-colors" title="${T_REMOVE}" aria-label="${T_REMOVE}">
              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-4 h-4"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
            </button>
          </div>
          <div class="flex items-center justify-between gap-3 mt-auto">
            <div class="qty-stepper rounded-full">
              <button class="js-dec !w-9 !h-9" type="button" aria-label="${T_DECR}">−</button>
              <input type="number" class="js-qty !h-9" min="1"${maxAttr} value="${it.qty}" aria-label="{{ __('messages.Qty') }}">
              <button class="js-inc !w-9 !h-9" type="button" aria-label="${T_INCR}">+</button>
            </div>
            <div class="text-base font-extrabold text-fg-primary tabular-nums js-line">${HIDE_PRICES ? '—' : money((Number(it.price)||0) * (Number(it.qty)||0), it.currency)}</div>
          </div>
        </div>
      `;
      $body.appendChild(tr);
    }

    $subtotal.textContent = HIDE_PRICES ? '—' : money(cart.subtotal, cart.currency);
    $grand.textContent    = HIDE_PRICES ? '—' : money(cart.grand, cart.currency);
  }

  document.addEventListener('click', (e) => {
    const row = e.target.closest('#cart-body [data-id]');
    if (!row) return;

    if (e.target.closest('.js-dec')) {
      const input = row.querySelector('.js-qty');
      input.value = Math.max(1, parseInt(input.value || '1', 10) - 1);
      CartLS.setQty(row.dataset.id, parseInt(input.value, 10));
      render(); return;
    }
    if (e.target.closest('.js-inc')) {
      const input = row.querySelector('.js-qty');
      input.value = Math.max(1, parseInt(input.value || '1', 10) + 1);
      CartLS.setQty(row.dataset.id, parseInt(input.value, 10));
      render(); return;
    }
    if (e.target.closest('.js-remove')) {
      CartLS.remove(row.dataset.id);
      render(); return;
    }
  });

  document.addEventListener('change', (e) => {
    const input = e.target.closest('.js-qty');
    if (!input) return;
    const row = input.closest('#cart-body [data-id]');
    if (!row) return;
    const val = Math.max(1, parseInt(input.value || '1', 10));
    input.value = val;
    CartLS.setQty(row.dataset.id, val);
    render();
  });

  $btnClear?.addEventListener('click', () => {
    CartLS.clear();
    render();
  });

  $btnCheckout?.addEventListener('click', (e)=>{
    e.preventDefault();
    const CHECKOUT_URL = @json(route('checkout'));
    if (window.__LOGGED_IN__) {
      window.location.href = CHECKOUT_URL;
    } else if (window.StoreUI) {
      window.StoreUI.open('authModal');
    } else {
      window.location.href = @json(route('store.login.show', [], false));
    }
  });

  render();
  window.addEventListener('cart:changed', render);
})();
</script>
@endsection
