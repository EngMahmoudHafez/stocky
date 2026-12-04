@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? '$';
  use App\Models\StoreSetting;

  $s = $s ?? StoreSetting::first();
@endphp

@php
  $timelineSteps = array_values(array_diff(\App\Models\OnlineOrder::STATUSES, ['cancelled']));
@endphp

<div class="container pt-8 pb-16 lg:pt-12 lg:pb-20" id="order-app" data-order-id="{{ $id ?? request()->route('id') }}">
  <div class="max-w-5xl mx-auto">

    <div class="mb-8 flex items-end justify-between flex-wrap gap-3">
      <div>
        <a href="{{ route('account.orders') }}" class="section-kicker hover:underline">
          <x-store.icon name="arrow-left" class="w-3.5 h-3.5 rtl:rotate-180" />{{ __('messages.BackToOrders') }}
        </a>
        <h1 class="section-title">{{ __('messages.OrderDetails') }}</h1>
      </div>
      <div class="flex gap-2">
        <a class="btn btn-secondary btn-sm" href="{{ route('account.order.invoice', ['id' => $id ?? request()->route('id')]) }}">
          <x-store.icon name="file-text" class="w-4 h-4" />{{ __('messages.DownloadInvoice') }}
        </a>
        <button type="button" class="btn btn-secondary btn-sm" id="btnPrint">
          <x-store.icon name="printer" class="w-4 h-4" />{{ __('messages.Print') }}
        </button>
      </div>
    </div>

    {{-- Header card --}}
    <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm mb-5">
      <div class="p-6 sm:p-8">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <div class="text-xs text-fg-muted">{{ __('messages.Order') }}</div>
            <h2 class="text-2xl font-extrabold tracking-tight text-fg-primary m-0 mt-1 tabular-nums" dir="ltr">
              <span id="o-code">—</span>
            </h2>
            <div class="text-sm text-fg-muted mt-1">
              <span id="o-date">—</span> · <span id="o-time">—</span>
            </div>
          </div>
          <div class="text-end">
            <span id="o-status-badge" class="chip">—</span>
            <div class="text-xs text-fg-muted mt-2 flex items-center gap-1 justify-end">
              <x-store.icon name="package" class="w-3.5 h-3.5" />
              <span id="o-warehouse">—</span>
            </div>
          </div>
        </div>

        {{-- Status timeline (filled from the order JSON) --}}
        <ol id="o-timeline" class="hidden mt-8 grid gap-2" style="grid-template-columns: repeat({{ count($timelineSteps) }}, minmax(0, 1fr));">
          @foreach($timelineSteps as $i => $st)
            <li class="o-step relative flex flex-col items-center gap-2 text-center" data-step="{{ $st }}">
              @if($i > 0)<span class="o-bar absolute top-4 end-1/2 w-full h-0.5 -translate-y-1/2" aria-hidden="true"></span>@endif
              <span class="o-dot relative z-10 w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold">
                <span class="o-num">{{ $i + 1 }}</span>
                <x-store.icon name="check" class="o-check w-4 h-4" />
              </span>
              <span class="o-label text-xs font-semibold leading-tight">{{ __('storefront.status_'.$st) }}</span>
            </li>
          @endforeach
        </ol>
        <div id="o-cancelled" class="hidden mt-6 flex items-center gap-2 rounded-2xl border border-danger/30 bg-danger/5 px-4 py-3 text-sm font-semibold text-danger">
          <x-store.icon name="x" class="w-4 h-4 shrink-0" />{{ __('storefront.status_cancelled') }}
        </div>
      </div>
    </div>

    {{-- Phase 4 – W2-C: shipment tracking (filled from the order JSON) --}}
    <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm mb-5 hidden" id="o-tracking">
      <div class="p-5 sm:p-6 text-sm">
        <div class="flex items-center gap-2 font-bold text-fg-primary mb-3">
          <span class="w-8 h-8 rounded-xl bg-accent-500/10 text-accent-500 inline-flex items-center justify-center shrink-0"><x-store.icon name="truck" class="w-4 h-4" /></span>
          {{ __('storefront.shipment_title') }}
        </div>
        <div class="space-y-2">
          <div class="flex justify-between gap-3 hidden" id="o-carrier-row"><span class="text-fg-muted">{{ __('storefront.carrier') }}</span><span class="font-semibold text-fg-primary" id="o-carrier"></span></div>
          <div class="flex justify-between gap-3 hidden" id="o-tracking-row"><span class="text-fg-muted">{{ __('storefront.tracking_number') }}</span><span class="font-semibold text-fg-primary tabular-nums" id="o-tracking-number" dir="ltr"></span></div>
        </div>
        <a class="btn btn-secondary btn-sm mt-4 hidden" id="o-tracking-link" target="_blank" rel="noopener nofollow">{{ __('storefront.track_shipment') }}</a>
      </div>
    </div>

    {{-- Items + Summary --}}
    <div class="grid lg:grid-cols-[minmax(0,1fr)_360px] gap-5 items-start">
      <div>
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm overflow-hidden">
          <div class="px-5 sm:px-6 py-4 border-b border-line-subtle">
            <h3 class="text-lg font-extrabold tracking-tight text-fg-primary m-0">{{ __('messages.Items') }}</h3>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="text-fg-muted text-xs">
                <tr class="border-b border-line-subtle">
                  <th class="text-start font-semibold px-5 sm:px-6 py-3">{{ __('messages.Product') }}</th>
                  <th class="text-center font-semibold px-3 py-3" style="width:80px">{{ __('messages.Qty') }}</th>
                  <th class="text-end font-semibold px-3 py-3" style="width:120px">{{ __('messages.Price') }}</th>
                  <th class="text-end font-semibold px-5 sm:px-6 py-3" style="width:140px">{{ __('messages.Total') }}</th>
                </tr>
              </thead>
              <tbody id="o-items" class="divide-y divide-line-subtle">
                <tr><td colspan="4" class="text-center text-fg-muted py-6">—</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="space-y-5">
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-md">
          <div class="p-6">
            <h3 class="text-lg font-extrabold tracking-tight text-fg-primary mb-4">{{ __('messages.Summary') }}</h3>
            <ul class="list-none p-0 m-0 space-y-3 text-sm">
              <li class="flex justify-between gap-3">
                <span class="text-fg-secondary">{{ __('messages.Subtotal') }}</span>
                <strong class="font-semibold text-fg-primary tabular-nums" id="o-subtotal">{{ $currency }}0.00</strong>
              </li>
              <li class="flex justify-between gap-3 text-success" id="o-discount-row">
                <span>{{ __('messages.Discount') }}</span>
                <strong class="font-semibold tabular-nums" id="o-discount">-{{ $currency }}0.00</strong>
              </li>
              <li class="flex justify-between gap-3 hidden" id="o-tax-row">
                <span class="text-fg-secondary">{{ __('messages.Tax') }}</span>
                <strong class="font-semibold text-fg-primary tabular-nums" id="o-tax">{{ $currency }}0.00</strong>
              </li>
              <li class="flex justify-between gap-3">
                <span class="text-fg-secondary">{{ __('messages.Shipping') }}</span>
                <strong class="font-semibold text-fg-primary tabular-nums" id="o-shipping">{{ $currency }}0.00</strong>
              </li>
              <li class="flex justify-between items-baseline gap-3 border-t border-line-subtle pt-4">
                <span class="text-base font-bold text-fg-primary">{{ __('messages.Total') }}</span>
                <strong class="text-2xl font-extrabold text-fg-primary tabular-nums" id="o-total">{{ $currency }}0.00</strong>
              </li>
            </ul>
          </div>
        </div>

        {{-- Returns & cancellations --}}
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm hidden" id="o-actions">
          <div class="p-6">
            <h3 class="text-base font-extrabold text-fg-primary mb-3">{{ __('messages.ReturnsAndCancellations') }}</h3>
            <div id="o-open-requests" class="text-sm mb-2"></div>
            <button id="btnCancelOrder" class="btn btn-outline-danger btn-sm hidden">
              <x-store.icon name="x" class="w-4 h-4" />{{ __('messages.CancelOrder') }}
            </button>

            <div id="o-return-block" class="hidden mt-2">
              <div class="text-sm text-fg-muted mb-2">{{ __('messages.SelectItemsToReturn') }}</div>
              <div id="o-return-items" class="space-y-2"></div>
              <textarea id="o-return-reason" class="textarea mt-3" rows="2" placeholder="{{ __('messages.ReturnReasonPlaceholder') }}"></textarea>
              <button id="btnRequestReturn" class="btn btn-primary btn-sm mt-3">
                <x-store.icon name="rotate-ccw" class="w-4 h-4" />{{ __('messages.RequestReturn') }}
              </button>
            </div>
          </div>
        </div>

        {{-- Product reviews (verified purchase) --}}
        <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm hidden" id="o-reviews">
          <div class="p-6">
            <h3 class="text-base font-extrabold text-fg-primary mb-3">{{ __('messages.RateYourPurchase') }}</h3>
            <div id="o-review-items" class="space-y-4"></div>
          </div>
        </div>

        <div class="rounded-3xl border border-line-subtle bg-bg-surface p-6">
          <h3 class="text-sm font-bold text-fg-primary mb-3">{{ __('messages.StatusHelp') }}</h3>
          <ul class="text-sm text-fg-muted m-0 p-0 list-none space-y-2.5">
            <li class="flex items-start gap-2"><span class="chip chip-warning shrink-0">{{ __('storefront.status_pending') }}</span> <span>{{ __('messages.StatusPendingHelp') }}</span></li>
            <li class="flex items-start gap-2"><span class="chip chip-info shrink-0">{{ __('storefront.status_confirmed') }}</span> <span>{{ __('messages.StatusConfirmedHelp') }}</span></li>
            <li class="flex items-start gap-2"><span class="chip chip-danger shrink-0">{{ __('storefront.status_cancelled') }}</span> <span>{{ __('messages.StatusCancelledHelp') }}</span></li>
          </ul>
        </div>
      </div>
    </div>

    {{-- Empty state --}}
    <div id="o-empty" class="empty-state py-12 hidden">
      <div class="empty-icon"><x-store.icon name="receipt" class="w-7 h-7" /></div>
      <h3>{{ __('messages.OrderNotFound') }}</h3>
      <a href="{{ route('account.orders') }}" class="btn btn-secondary mt-4">{{ __('messages.BackToOrders') }}</a>
    </div>

  </div>
</div>

<style>
  .o-step .o-bar { background: rgb(var(--color-border-subtle)); }
  .o-step .o-dot { background: rgb(var(--color-bg-muted)); color: rgb(var(--color-fg-muted)); border: 1px solid rgb(var(--color-border-subtle)); }
  .o-step .o-check { display: none; }
  .o-step .o-label { color: rgb(var(--color-fg-muted)); }
  .o-step.is-done .o-bar { background: rgb(var(--color-accent-500)); }
  .o-step.is-done .o-dot { background: rgb(var(--color-accent-500)); color: #fff; border-color: rgb(var(--color-accent-500)); }
  .o-step.is-done .o-check { display: block; }
  .o-step.is-done .o-num { display: none; }
  .o-step.is-done .o-label { color: rgb(var(--color-fg-primary)); }
  .o-step[aria-current="step"] .o-dot { box-shadow: 0 0 0 4px rgb(var(--color-accent-500) / .2); }
</style>

<script>
(function(){
  const wrap  = document.getElementById('order-app');
  const id    = wrap?.dataset.orderId;
  const cur   = document.querySelector('meta[name="currency"]')?.content || '{{ $currency }}';
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;

  const el = {
    code:      document.getElementById('o-code'),
    date:      document.getElementById('o-date'),
    time:      document.getElementById('o-time'),
    badge:     document.getElementById('o-status-badge'),
    wh:        document.getElementById('o-warehouse'),
    items:     document.getElementById('o-items'),
    subtotal:  document.getElementById('o-subtotal'),
    shipping:  document.getElementById('o-shipping'),
    discount:  document.getElementById('o-discount'),
    total:     document.getElementById('o-total'),
    empty:     document.getElementById('o-empty'),
  };

  const STATUS_LABELS = @json(collect(\App\Models\OnlineOrder::STATUSES)->mapWithKeys(fn ($st) => [$st => __('storefront.status_'.$st)]));
  function money(n){ return cur + Number(n||0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS }); }
  function badgeClass(status){
    status = String(status||'').toLowerCase();
    return status === 'pending'   ? 'chip chip-warning'
         : status === 'confirmed' ? 'chip chip-info'
         : status === 'shipped'   ? 'chip chip-info'
         : status === 'delivered' ? 'chip chip-success'
         : status === 'cancelled' ? 'chip chip-danger'
         : 'chip';
  }
  function escapeHtml(s){ return String(s||'').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

  async function load(){
    if (!id) return showEmpty();
    try{
      const res = await fetch(`/online_store/my/orders/${id}`, { headers:{'Accept':'application/json'} });
      if (!res.ok) throw new Error('not ok');
      const o = await res.json();

      el.code.textContent = o.code || ('#'+o.id);
      el.date.textContent = o.date || '—';
      el.time.textContent = o.time || '—';
      el.wh.textContent   = o.warehouse_name || '—';

      el.badge.className  = badgeClass(o.status);
      el.badge.textContent= STATUS_LABELS[o.status] || o.status || '—';

      // Status timeline: steps up to the current status are done.
      if (o.status === 'cancelled') {
        document.getElementById('o-cancelled')?.classList.remove('hidden');
      } else {
        const tl = document.getElementById('o-timeline');
        const steps = tl ? Array.from(tl.querySelectorAll('[data-step]')) : [];
        const at = steps.findIndex(s => s.dataset.step === o.status);
        if (at > -1) {
          steps.forEach((s, i) => {
            s.classList.toggle('is-done', i <= at);
            if (i === at) s.setAttribute('aria-current', 'step'); else s.removeAttribute('aria-current');
          });
          tl.classList.remove('hidden');
        }
      }

      // Phase 4 – W2-C: carrier + tracking number (textContent only).
      if (o.carrier_name || o.tracking_number) {
        document.getElementById('o-tracking')?.classList.remove('hidden');
        if (o.carrier_name) {
          document.getElementById('o-carrier').textContent = o.carrier_name;
          document.getElementById('o-carrier-row').classList.remove('hidden');
        }
        if (o.tracking_number) {
          document.getElementById('o-tracking-number').textContent = o.tracking_number;
          document.getElementById('o-tracking-row').classList.remove('hidden');
        }
        if (o.tracking_url && /^https?:\/\//i.test(o.tracking_url)) {
          const a = document.getElementById('o-tracking-link');
          a.href = o.tracking_url;
          a.classList.remove('hidden');
        }
      }

      el.items.innerHTML = '';
      if (Array.isArray(o.items) && o.items.length){
        o.items.forEach(it=>{
          const tr = document.createElement('tr');
          tr.innerHTML = `
            <td class="px-5 sm:px-6 py-4 font-semibold text-fg-primary">${escapeHtml(it.name||('#'+it.product_id))}</td>
            <td class="text-center px-3 py-4 text-fg-secondary tabular-nums">${Number(it.qty||0)}</td>
            <td class="text-end px-3 py-4 text-fg-secondary tabular-nums">${money(it.price)}</td>
            <td class="text-end px-5 sm:px-6 py-4 font-bold text-fg-primary tabular-nums">${money((it.price||0)*(it.qty||0))}</td>
          `;
          el.items.appendChild(tr);
        });
      } else {
        el.items.innerHTML = `<tr><td colspan="4" class="text-center text-fg-muted py-6">—</td></tr>`;
      }

      el.subtotal.textContent = money(o.subtotal);
      el.shipping.textContent = money(o.shipping||0);
      el.discount.textContent = '-' + money(o.discount||0);
      document.getElementById('o-discount-row')?.classList.toggle('hidden', !(Number(o.discount) > 0));
      if (Number(o.tax) > 0) {
        document.getElementById('o-tax').textContent = money(o.tax);
        document.getElementById('o-tax-row')?.classList.remove('hidden');
      }
      el.total.textContent    = money(o.total);

    } catch(e){
      showEmpty();
    }
  }

  function showEmpty(){
    el.empty?.classList.remove('hidden');
  }

  document.getElementById('btnPrint')?.addEventListener('click', ()=> window.print());

  // ---- Returns & cancellations ----
  const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const actionsCard = document.getElementById('o-actions');
  const openReqEl   = document.getElementById('o-open-requests');
  const btnCancel   = document.getElementById('btnCancelOrder');
  const returnBlock = document.getElementById('o-return-block');
  const returnItems = document.getElementById('o-return-items');

  async function loadReturns(){
    if (!id) return;
    try {
      const res = await fetch(`/online_store/account/orders/${id}/return-eligibility`, { headers:{'Accept':'application/json'} });
      if (!res.ok) return;
      const d = await res.json();
      let anything = false;

      if (Array.isArray(d.open_requests) && d.open_requests.length){
        anything = true;
        openReqEl.innerHTML = d.open_requests.map(r =>
          `<div class="chip chip-warning">${escapeHtml(r.type)} · ${escapeHtml(r.status)}</div>`).join(' ');
      }

      if (d.can_cancel && d.can_cancel.ok){
        anything = true;
        btnCancel.classList.remove('hidden');
      }

      if (d.can_return && d.can_return.ok && Array.isArray(d.returnable_items) && d.returnable_items.length){
        anything = true;
        returnBlock.classList.remove('hidden');
        returnItems.innerHTML = d.returnable_items.map(it => `
          <label class="flex items-center gap-3 text-sm p-3 rounded-2xl border border-line-subtle cursor-pointer">
            <input type="checkbox" class="checkbox ret-check" data-id="${it.online_order_item_id}" data-max="${it.qty}">
            <span class="flex-1 min-w-0 font-semibold text-fg-primary">${escapeHtml(it.name)}</span>
            <input type="number" class="input ret-qty !h-9 !px-2 text-center" style="width:72px" min="1" max="${it.qty}" value="${it.qty}">
          </label>`).join('');
      }

      if (anything) actionsCard.classList.remove('hidden');
    } catch(e){}
  }

  btnCancel?.addEventListener('click', async ()=>{
    if (!confirm('{{ __("messages.ConfirmCancelOrder") }}')) return;
    btnCancel.disabled = true;
    try {
      const res = await fetch(`/online_store/account/orders/${id}/cancel`, {
        method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},
        body: JSON.stringify({})
      });
      const d = await res.json();
      if (!res.ok) throw d;
      alert(d.message || 'OK');
      window.location.reload();
    } catch(err){
      alert((err && err.error) || '{{ __("messages.Failed") }}');
      btnCancel.disabled = false;
    }
  });

  document.getElementById('btnRequestReturn')?.addEventListener('click', async ()=>{
    const items = [];
    returnItems.querySelectorAll('.ret-check:checked').forEach(chk=>{
      const row = chk.closest('label');
      const qty = Math.max(1, parseInt(row.querySelector('.ret-qty').value||'1',10));
      items.push({ online_order_item_id: Number(chk.dataset.id), qty: qty });
    });
    if (!items.length){ alert('{{ __("messages.SelectItemsToReturn") }}'); return; }
    const reason = document.getElementById('o-return-reason').value;
    try {
      const res = await fetch(`/online_store/account/orders/${id}/return`, {
        method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},
        body: JSON.stringify({ items: items, reason: reason })
      });
      const d = await res.json();
      if (!res.ok) throw d;
      alert(d.message || 'OK');
      window.location.reload();
    } catch(err){
      alert((err && err.error) || '{{ __("messages.Failed") }}');
    }
  });

  // ---- Product reviews (verified purchase) ----
  const reviewsCard = document.getElementById('o-reviews');
  const reviewItemsEl = document.getElementById('o-review-items');
  const T_RATE = @json(__('messages.YourRating'));
  const T_SUBMIT = @json(__('messages.SubmitReview'));
  const T_COMMENT = @json(__('messages.ReviewCommentPlaceholder'));
  const T_STATUS = { pending: @json(__('messages.ReviewPending')), approved: @json(__('messages.ReviewApproved')), rejected: @json(__('messages.ReviewRejected')) };

  const STAR_ON = 'rgb(var(--color-warning))';
  const STAR_OFF = 'rgb(var(--color-border-strong))';
  function starPicker(pid, current){
    var html = '<span class="review-stars" data-pid="'+pid+'">';
    for (var i=1;i<=5;i++){
      html += '<button type="button" class="star-btn" data-v="'+i+'" style="font-size:22px;line-height:1;background:none;border:0;cursor:pointer;color:'+(i<=current?STAR_ON:STAR_OFF)+'">★</button>';
    }
    return html + '</span>';
  }

  async function loadReviews(){
    if (!id) return;
    try {
      const res = await fetch(`/online_store/account/orders/${id}/reviewable`, { headers:{'Accept':'application/json'} });
      if (!res.ok) return;
      const d = await res.json();
      if (!d.eligible || !Array.isArray(d.items) || !d.items.length) return;

      reviewItemsEl.innerHTML = d.items.map(function(it){
        var mine = it.my_review;
        var rating = mine ? mine.rating : 0;
        var statusBadge = mine ? '<span class="chip chip-'+(mine.status==='approved'?'success':mine.status==='rejected'?'danger':'warning')+' chip-sm ms-2">'+(T_STATUS[mine.status]||mine.status)+'</span>' : '';
        return '<div class="review-item border-b border-line-subtle pb-4 last:border-0 last:pb-0" data-pid="'+it.product_id+'">'
          + '<div class="text-sm font-semibold text-fg-primary mb-1">'+escapeHtml(it.name)+statusBadge+'</div>'
          + '<div class="text-xs text-fg-muted mb-1">'+T_RATE+'</div>'
          + starPicker(it.product_id, rating)
          + '<textarea class="textarea mt-2 review-comment" rows="2" placeholder="'+T_COMMENT+'">'+escapeHtml(mine ? (mine.comment||'') : '')+'</textarea>'
          + '<button class="btn btn-primary btn-sm mt-2 btn-submit-review">'+T_SUBMIT+'</button>'
          + '<span class="review-msg text-xs ms-2"></span>'
          + '</div>';
      }).join('');
      reviewsCard.classList.remove('hidden');
    } catch(e){}
  }

  reviewItemsEl && reviewItemsEl.addEventListener('click', async function(e){
    var starBtn = e.target.closest('.star-btn');
    if (starBtn){
      var wrap = starBtn.closest('.review-stars');
      var v = Number(starBtn.dataset.v);
      wrap.dataset.rating = v;
      wrap.querySelectorAll('.star-btn').forEach(function(b){ b.style.color = Number(b.dataset.v) <= v ? STAR_ON : STAR_OFF; });
      return;
    }
    var submitBtn = e.target.closest('.btn-submit-review');
    if (submitBtn){
      var item = submitBtn.closest('.review-item');
      var pid = Number(item.dataset.pid);
      var stars = item.querySelector('.review-stars');
      var rating = Number(stars.dataset.rating || 0);
      var comment = item.querySelector('.review-comment').value;
      var msg = item.querySelector('.review-msg');
      if (!rating){ msg.textContent = @json(__('messages.PleaseSelectRating')); msg.className='review-msg text-xs ms-2 text-danger'; return; }
      submitBtn.disabled = true;
      try {
        var res = await fetch(`/online_store/account/orders/${id}/review`, {
          method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},
          body: JSON.stringify({ product_id: pid, rating: rating, comment: comment })
        });
        var d = await res.json();
        if (!res.ok) throw d;
        msg.textContent = d.message || 'OK';
        msg.className = 'review-msg text-xs ms-2 text-success';
      } catch(err){
        msg.textContent = (err && err.error) || '{{ __("messages.Failed") }}';
        msg.className = 'review-msg text-xs ms-2 text-danger';
      } finally { submitBtn.disabled = false; }
    }
  });

  load();
  loadReturns();
  loadReviews();
})();
</script>
@endsection
