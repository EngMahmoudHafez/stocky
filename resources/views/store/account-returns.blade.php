@extends('layouts.store')

@section('content')
@php
  use App\Models\StoreSetting;
  $s = $s ?? StoreSetting::first();
  $currency = $s->currency_code ?? '$';
@endphp

<div class="container py-6 lg:py-10" id="returns-app">
  <div class="account-layout grid lg:grid-cols-[260px_minmax(0,1fr)] gap-6 lg:gap-8 items-start">
    @include('store.partials.account-nav')
    <div class="min-w-0 space-y-6">

  <header class="flex items-end justify-between flex-wrap gap-4">
    <div>
      <span class="section-kicker">{{ __('messages.Account') }}</span>
      <h1 class="section-title">{{ __('messages.MyReturns') }}</h1>
      <p class="text-fg-secondary text-sm mt-1.5 m-0">{{ __('messages.ReturnsHistoryHint') }}</p>
    </div>
    <a href="{{ route('account.orders') }}" class="btn btn-secondary">
      <x-store.icon name="package" class="w-4 h-4" />{{ __('messages.MyOrders') }}
    </a>
  </header>

  <div class="card">

      <div id="ret-loading" class="text-center text-fg-muted py-14">
        <span class="spinner spinner-lg"></span>
      </div>

      <div id="ret-empty" class="empty-state py-14 hidden">
        <div class="empty-icon"><x-store.icon name="refresh" class="w-7 h-7" /></div>
        <h3>{{ __('messages.NoReturnsYet') }}</h3>
        <p>{{ __('messages.NoReturnsHint') }}</p>
        <a href="{{ route('account.orders') }}" class="btn btn-secondary mt-2">
          <x-store.icon name="package" class="w-4 h-4" />{{ __('messages.MyOrders') }}
        </a>
      </div>

      <div class="overflow-x-auto hidden" id="ret-table-wrap">
        <table class="w-full text-sm">
          <thead class="text-fg-muted text-xs">
            <tr class="border-b border-line-subtle">
              <th class="text-start font-semibold px-3 sm:px-5 py-3">{{ __('messages.Order') }}</th>
              <th class="hidden md:table-cell text-start font-semibold px-3 sm:px-4 py-3">{{ __('messages.ReturnType') }}</th>
              <th class="hidden md:table-cell text-center font-semibold px-3 sm:px-4 py-3">{{ __('messages.Items') }}</th>
              <th class="text-end font-semibold px-3 sm:px-4 py-3">{{ __('messages.Refund') }}</th>
              <th class="text-center font-semibold px-3 sm:px-4 py-3">{{ __('messages.Status') }}</th>
              <th class="hidden sm:table-cell text-start font-semibold px-3 sm:px-4 py-3">{{ __('messages.Date') }}</th>
              <th class="hidden sm:table-cell text-end font-semibold px-3 sm:px-5 py-3">{{ __('messages.Action') }}</th>
            </tr>
          </thead>
          <tbody id="ret-rows" class="divide-y divide-line-subtle"></tbody>
        </table>
      </div>

  </div>
    </div>
  </div>
</div>

<script>
(function(){
  const cur = document.querySelector('meta[name="currency"]')?.content || '{{ $currency }}';
  const PRICE_DECIMALS = parseInt(document.querySelector('meta[name="price-decimals"]')?.content, 10) || 2;
  const loading = document.getElementById('ret-loading');
  const empty   = document.getElementById('ret-empty');
  const wrap    = document.getElementById('ret-table-wrap');
  const rowsEl  = document.getElementById('ret-rows');

  const TYPE = { cancellation: @json(__('messages.Cancellation')), return: @json(__('messages.ReturnLabel')) };
  const STATUS = {
    requested: @json(__('messages.ReturnStatusRequested')),
    approved:  @json(__('messages.ReturnStatusApproved')),
    rejected:  @json(__('messages.ReturnStatusRejected')),
    refunded:  @json(__('messages.ReturnStatusRefunded')),
  };
  const orderBase = '{{ url('/online_store/account/orders') }}';

  function money(n){ return cur + Number(n||0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS }); }
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
  function statusChip(st){
    const cls = st==='refunded' ? 'chip-success' : st==='approved' ? 'chip-info' : st==='rejected' ? 'chip-danger' : 'chip-warning';
    return `<span class="chip ${cls} whitespace-nowrap">${esc(STATUS[st]||st)}</span>`;
  }
  function fmtDate(s){ return s ? String(s).substring(0,10) : '—'; }

  async function load(){
    try {
      const res = await fetch('{{ route('my_returns.index') }}', { headers:{'Accept':'application/json'} });
      if (!res.ok) throw new Error('not ok');
      const d = await res.json();
      const rows = Array.isArray(d.data) ? d.data : [];
      loading.classList.add('hidden');

      if (!rows.length){ empty.classList.remove('hidden'); return; }

      rowsEl.innerHTML = rows.map(r => `
        <tr class="hover:bg-bg-muted/50 transition-colors">
          <td class="px-3 sm:px-5 py-4">
            <a class="text-fg-primary hover:text-accent-500 dark:hover:text-accent-400 font-bold whitespace-nowrap" href="${orderBase}/${r.order_id}">${esc(r.order_ref)}</a>
            <div class="md:hidden text-xs text-fg-muted mt-0.5">${esc(TYPE[r.type]||r.type)}<span class="sm:hidden"> · ${fmtDate(r.created_at)}</span></div>
          </td>
          <td class="hidden md:table-cell px-3 sm:px-4 py-4 text-fg-secondary">${esc(TYPE[r.type]||r.type)}</td>
          <td class="hidden md:table-cell text-center px-3 sm:px-4 py-4 text-fg-secondary">${r.type==='cancellation' ? '—' : Number(r.items_count||0)}</td>
          <td class="text-end px-3 sm:px-4 py-4 font-bold text-fg-primary whitespace-nowrap">${r.refund_amount>0 ? money(r.refund_amount) : '—'}</td>
          <td class="text-center px-3 sm:px-4 py-4">${statusChip(r.status)}</td>
          <td class="hidden sm:table-cell px-3 sm:px-4 py-4 text-fg-muted whitespace-nowrap">${fmtDate(r.created_at)}</td>
          <td class="hidden sm:table-cell text-end px-3 sm:px-5 py-4">
            <a class="btn btn-secondary btn-sm" href="${orderBase}/${r.order_id}">
              {{ __('messages.View') }}
            </a>
          </td>
        </tr>`).join('');
      wrap.classList.remove('hidden');
    } catch(e){
      loading.classList.add('hidden');
      empty.classList.remove('hidden');
    }
  }

  load();
})();
</script>
@endsection
