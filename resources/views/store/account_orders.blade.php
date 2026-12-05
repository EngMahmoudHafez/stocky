@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? 'USD';
@endphp

<div class="container py-6 lg:py-10" id="orders-app">
  <div class="account-layout grid lg:grid-cols-[260px_minmax(0,1fr)] gap-6 lg:gap-8 items-start">
    @include('store.partials.account-nav')
    <div class="min-w-0 space-y-6">

  <header class="flex items-end justify-between flex-wrap gap-4">
    <div>
      <span class="section-kicker">{{ __('messages.Account') }}</span>
      <h1 class="section-title">{{ __('messages.MyOrders') }}</h1>
      <p class="text-fg-secondary text-sm mt-1.5 m-0">{{ __('messages.TrackOrdersStatus') }}</p>
    </div>
    <a href="{{ url('/online_store/account/returns') }}" class="btn btn-secondary">
      <x-store.icon name="refresh" class="w-4 h-4" />{{ __('messages.MyReturns') }}
    </a>
  </header>

  <div class="card">
    <div class="p-4 sm:p-5 border-b border-line-subtle">
      <div class="flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[12rem]">
          <label class="form-label text-xs" for="ord-q">{{ __('messages.Search') }}</label>
          <div class="relative">
            <x-store.icon name="search" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-fg-muted pointer-events-none" />
            <input type="text" id="ord-q" class="input ps-10" placeholder="{{ __('messages.RefOrDate') }}">
          </div>
        </div>
        <div class="w-full sm:w-44">
          <label class="form-label text-xs" for="ord-status">{{ __('messages.Status') }}</label>
          <select id="ord-status" class="select">
            <option value="">{{ __('messages.All') }}</option>
            <option value="pending">{{ __('messages.pending') }}</option>
            <option value="confirmed">{{ __('messages.confirmed') }}</option>
            <option value="cancelled">{{ __('messages.cancelled') }}</option>
          </select>
        </div>
        <button id="ord-refresh" class="btn btn-primary w-full sm:w-auto">
          <x-store.icon name="refresh" class="w-4 h-4" />{{ __('messages.Update') }}
        </button>
      </div>
    </div>

    <div id="ord-empty" class="empty-state py-14 hidden">
      <div class="empty-icon"><x-store.icon name="package" class="w-7 h-7" /></div>
      <h3>{{ __('messages.NoOrdersYet') }}</h3>
      <a href="{{ route('store.shop') }}" class="btn btn-primary mt-4">
        <x-store.icon name="bag" class="w-4 h-4" />{{ __('messages.GoShopping') }}
      </a>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-sm [&:has(tbody:empty)]:hidden" id="ord-table">
        <thead class="text-fg-muted text-xs">
          <tr class="border-b border-line-subtle">
            <th class="text-start font-semibold px-3 sm:px-5 py-3">{{ __('messages.Ref') }}</th>
            <th class="hidden sm:table-cell text-start font-semibold px-3 sm:px-4 py-3">{{ __('messages.Date') }}</th>
            <th class="text-center font-semibold px-3 sm:px-4 py-3">{{ __('messages.Status') }}</th>
            <th class="text-end font-semibold px-3 sm:px-4 py-3">{{ __('messages.Total') }}</th>
            <th class="text-end font-semibold px-3 sm:px-5 py-3"><span class="sr-only sm:not-sr-only">{{ __('messages.Action') }}</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line-subtle"></tbody>
      </table>
    </div>

    <nav class="px-3 sm:px-5 flex justify-center has-[li]:py-4 has-[li]:border-t has-[li]:border-line-subtle">
      <ul class="pagination m-0 list-none empty:hidden" id="ord-pager"></ul>
    </nav>
  </div>
    </div>
  </div>
</div>

<script>
(function(){
  const CURRENCY = document.querySelector('meta[name="currency"]')?.content || @json($currency);
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  const tableBody = document.querySelector('#ord-table tbody');
  const pager     = document.getElementById('ord-pager');
  const emptyBox  = document.getElementById('ord-empty');
  const qInp      = document.getElementById('ord-q');
  const stSel     = document.getElementById('ord-status');
  const btnRef    = document.getElementById('ord-refresh');

  const STATUS_LABELS = {
    pending:   @json(__('messages.pending')),
    confirmed: @json(__('messages.confirmed')),
    cancelled: @json(__('messages.cancelled')),
  };

  function money(n){
    try {
      return new Intl.NumberFormat(undefined, { style: 'currency', currency: CURRENCY, minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS }).format(Number(n || 0));
    } catch(e){
      return (CURRENCY || '$') + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS });
    }
  }

  function esc(s){ return String(s||'').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

  async function fetchOrders(page = 1){
    const params = new URLSearchParams({
      page: page,
      q: (qInp.value || '').trim(),
      status: stSel.value || '',
      mine: '1'
    });

    const urls = [
      '/online_store/my/orders?' + params.toString(),
      '/online_store/orders?' + params.toString()
    ];

    for (const u of urls) {
      try {
        const r = await fetch(u, { headers: { 'Accept': 'application/json' } });
        if (!r.ok) continue;
        const data = await r.json();
        return normalize(data);
      } catch(e){ /* try next */ }
    }
    return { rows: [], total: 0, page: 1, pages: 1 };
  }

  function normalize(resp){
    const rows = Array.isArray(resp) ? resp : (resp.data || resp.rows || []);
    const meta = resp.meta || {};
    return {
      rows,
      total: meta.total ?? rows.length,
      page:  meta.page  ?? 1,
      pages: meta.pages ?? 1
    };
  }

  function rowHtml(o){
    const code   = o.code || o.ref || ('#' + o.id);
    const date   = o.date || o.created_at || '';
    const total  = money(o.total || 0);
    const status = String(o.status || '').toLowerCase();

    const chipCls =
      status === 'confirmed' ? 'chip-success' :
      status === 'pending'   ? 'chip-warning' :
      status === 'cancelled' ? 'chip-danger'  : '';

    const statusLabel = STATUS_LABELS[status] || status || '—';
    const viewUrlBase = @json(url('/online_store/account/orders/'));
    const viewUrl     = viewUrlBase + '/' + o.id;

    return `
      <tr class="hover:bg-bg-muted/50 transition-colors">
        <td class="px-3 sm:px-5 py-4">
          <div class="font-bold text-fg-primary whitespace-nowrap">${esc(code)}</div>
          <div class="sm:hidden text-xs text-fg-muted mt-0.5 whitespace-nowrap">${esc(date)}</div>
        </td>
        <td class="hidden sm:table-cell px-3 sm:px-4 py-4 text-fg-secondary">${esc(date)}</td>
        <td class="text-center px-3 sm:px-4 py-4"><span class="chip ${chipCls} whitespace-nowrap">${esc(statusLabel)}</span></td>
        <td class="text-end font-bold text-fg-primary px-3 sm:px-4 py-4 whitespace-nowrap">${total}</td>
        <td class="text-end px-3 sm:px-5 py-4">
          <a class="btn btn-secondary btn-sm px-3 sm:px-4" href="${viewUrl}" aria-label="{{ __('messages.View') }}">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-4 h-4"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
            <span class="hidden sm:inline">{{ __('messages.View') }}</span>
          </a>
        </td>
      </tr>
    `;
  }

  function renderPager(page, pages){
    pager.innerHTML = '';
    if (pages <= 1) return;

    const make = (p, label, active=false, disabled=false, ariaLabel=null) => {
      const li = document.createElement('li');
      const a = document.createElement('a');
      a.className = 'page-link' + (active ? ' active is-active' : '') + (disabled ? ' disabled is-disabled' : '');
      a.href = '#';
      a.textContent = label;
      if (ariaLabel) a.setAttribute('aria-label', ariaLabel);
      if (active) a.setAttribute('aria-current', 'page');
      if (disabled) a.setAttribute('aria-disabled', 'true');
      a.addEventListener('click', (e) => { e.preventDefault(); if (!disabled && !active) load(p); });
      li.appendChild(a);
      pager.appendChild(li);
    };

    make(Math.max(1, page - 1), '‹', false, page === 1, @json(__('messages.Previous')));
    for (let i = 1; i <= pages; i++) make(i, String(i), i === page, false);
    make(Math.min(pages, page + 1), '›', false, page === pages, @json(__('messages.Next')));
  }

  async function load(page = 1){
    const res = await fetchOrders(page);
    if (!res.rows.length){
      emptyBox.classList.remove('hidden');
      tableBody.innerHTML = '';
      pager.innerHTML = '';
      return;
    }
    emptyBox.classList.add('hidden');
    tableBody.innerHTML = res.rows.map(rowHtml).join('');
    renderPager(res.page, res.pages);
  }

  btnRef.addEventListener('click', () => load(1));
  qInp.addEventListener('keydown', (e) => { if (e.key === 'Enter') load(1); });
  stSel.addEventListener('change', () => load(1));

  load(1);
})();
</script>
@endsection
