@extends('layouts.store')

@section('content')
@php
  use App\Models\StoreSetting;
  $s = $s ?? StoreSetting::first();
  $currency = $s->currency_code ?? '$';
@endphp

<div class="container py-6 lg:py-10" id="loyalty-app">
  <div class="account-layout grid lg:grid-cols-[260px_minmax(0,1fr)] gap-6 lg:gap-8 items-start">
    @include('store.partials.account-nav')
    <div class="min-w-0 space-y-6">

  <header class="flex items-end justify-between flex-wrap gap-4">
    <div>
      <span class="section-kicker">{{ __('messages.Account') }}</span>
      <h1 class="section-title">{{ __('messages.MyRewards') }}</h1>
      <p class="text-fg-secondary text-sm mt-1.5 m-0">{{ __('messages.LoyaltyHint') }}</p>
    </div>
    <a href="{{ route('account.orders') }}" class="btn btn-secondary">
      <x-store.icon name="package" class="w-4 h-4" />{{ __('messages.MyOrders') }}
    </a>
  </header>

  <div id="loy-loading" class="text-center text-fg-muted py-14"><span class="spinner spinner-lg"></span></div>

  <div id="loy-content" class="hidden">
    {{-- Points balance --}}
    <div class="relative overflow-hidden rounded-3xl border border-line-subtle p-6 sm:p-8 mb-8"
         style="background:
           radial-gradient(520px 260px at 0% 0%, rgb(var(--color-accent-500) / .14) 0%, transparent 60%),
           rgb(var(--color-bg-surface));">
      <div class="flex items-center justify-between flex-wrap gap-4">
        <div class="flex items-center gap-4">
          <span class="shrink-0 w-14 h-14 rounded-2xl bg-accent-500 text-white inline-flex items-center justify-center shadow-md">
            <x-store.icon name="gift" class="w-7 h-7" />
          </span>
          <div>
            <div class="text-fg-muted text-sm">{{ __('messages.PointsBalance') }}</div>
            <div id="loy-points" class="text-4xl font-extrabold tracking-tight text-fg-primary tabular-nums leading-tight">—</div>
          </div>
        </div>
        <div id="loy-ineligible" class="chip chip-warning hidden">{{ __('messages.LoyaltyNotEligible') }}</div>
      </div>
    </div>

    <h2 class="text-lg font-extrabold text-fg-primary mb-4">{{ __('messages.AvailableRewards') }}</h2>
    <div id="loy-rewards-empty" class="card px-5 py-8 text-center text-fg-muted text-sm mb-8 hidden">{{ __('messages.NoRewardsAvailable') }}</div>
    <div id="loy-rewards" class="grid gap-4 mb-8 grid-cols-[repeat(auto-fill,minmax(230px,1fr))]"></div>

    <h2 class="text-lg font-extrabold text-fg-primary mb-4">{{ __('messages.MyRedemptions') }}</h2>
    <div id="loy-hist-empty" class="card px-5 py-8 text-center text-fg-muted text-sm hidden">{{ __('messages.NoRedemptionsYet') }}</div>
    <div class="card overflow-x-auto hidden" id="loy-hist-wrap">
      <table class="w-full text-sm">
        <thead class="text-fg-muted text-xs">
          <tr class="border-b border-line-subtle">
            <th class="text-start font-semibold px-4 sm:px-5 py-3">{{ __('messages.Date') }}</th>
            <th class="text-start font-semibold px-4 py-3">{{ __('messages.Reward') }}</th>
            <th class="text-end font-semibold px-4 py-3">{{ __('messages.Points') }}</th>
            <th class="text-start font-semibold px-4 py-3">{{ __('messages.Code') }}</th>
            <th class="text-center font-semibold px-4 sm:px-5 py-3">{{ __('messages.Status') }}</th>
          </tr>
        </thead>
        <tbody id="loy-hist-rows" class="divide-y divide-line-subtle"></tbody>
      </table>
    </div>
  </div>
    </div>
  </div>
</div>

<script>
(function(){
  const cur = document.querySelector('meta[name="currency"]')?.content || '{{ $currency }}';
  const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const loading = document.getElementById('loy-loading');
  const content = document.getElementById('loy-content');

  const TYPE = { gift_card: @json(__('messages.RewardGiftCard')), voucher: @json(__('messages.RewardVoucher')), product: @json(__('messages.RewardProduct')) };
  const STATUS = { issued: @json(__('messages.Issued')), fulfilled: @json(__('messages.Fulfilled')), cancelled: @json(__('messages.Cancelled')) };

  let currentPoints = 0;

  function money(n){ return cur + Number(n||0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pts(n){ return Number(n||0).toLocaleString(); }
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
  function fmtDate(s){ return s ? String(s).substring(0,16).replace('T',' ') : '—'; }

  function rewardCard(r){
    const affordable = currentPoints >= Number(r.points_cost);
    const valueLine = r.type === 'product' ? '' : `<div class="text-xs text-fg-muted mt-1">${esc(TYPE[r.type]||r.type)} · ${money(r.value)}</div>`;
    return `
      <div class="card flex flex-col p-5">
        <span class="w-10 h-10 rounded-xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center mb-3">
          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5A4.8 8 0 0 1 12 8a4.8 8 0 0 1 4.5-5 2.5 2.5 0 0 1 0 5"/></svg>
        </span>
        <div class="font-bold text-fg-primary">${esc(r.name)}</div>
        ${r.description ? `<div class="text-sm text-fg-muted mt-1">${esc(r.description)}</div>` : ''}
        ${valueLine}
        <div class="flex items-center justify-between gap-3 mt-auto pt-4">
          <span class="font-extrabold text-fg-primary tabular-nums">${pts(r.points_cost)} <span class="text-xs font-semibold text-fg-muted">{{ __('messages.Points') }}</span></span>
          <button class="btn btn-primary btn-sm loy-redeem" data-id="${r.id}" ${affordable ? '' : 'disabled'}>
            {{ __('messages.Redeem') }}
          </button>
        </div>
      </div>`;
  }

  function render(d){
    currentPoints = Number(d.points || 0);
    document.getElementById('loy-points').textContent = pts(currentPoints);
    if (!d.eligible) document.getElementById('loy-ineligible').classList.remove('hidden');

    const rewards = Array.isArray(d.rewards) ? d.rewards : [];
    const grid = document.getElementById('loy-rewards');
    if (!rewards.length){ document.getElementById('loy-rewards-empty').classList.remove('hidden'); }
    else { grid.innerHTML = rewards.map(rewardCard).join(''); }

    const tx = Array.isArray(d.transactions) ? d.transactions : [];
    loadHistory();
  }

  async function loadHistory(){
    try {
      const res = await fetch('{{ route('my_loyalty.redemptions') }}', { headers:{'Accept':'application/json'} });
      const d = await res.json();
      const rows = Array.isArray(d.data) ? d.data : [];
      if (!rows.length){ document.getElementById('loy-hist-empty').classList.remove('hidden'); return; }
      document.getElementById('loy-hist-rows').innerHTML = rows.map(r => `
        <tr class="hover:bg-bg-muted/50 transition-colors">
          <td class="px-4 sm:px-5 py-4 text-fg-muted whitespace-nowrap">${fmtDate(r.created_at)}</td>
          <td class="px-4 py-4"><span class="font-semibold text-fg-primary">${esc(r.reward_name)}</span> <span class="text-xs text-fg-muted">(${esc(TYPE[r.reward_type]||r.reward_type)})</span></td>
          <td class="text-end px-4 py-4 font-bold tabular-nums">${pts(r.points_spent)}</td>
          <td class="px-4 py-4 font-mono tabular-nums"><span dir="ltr">${esc(r.code || '—')}</span></td>
          <td class="text-center px-4 sm:px-5 py-4"><span class="chip ${r.status==='fulfilled' ? 'chip-success' : r.status==='cancelled' ? 'chip-danger' : 'chip-info'} whitespace-nowrap">${esc(STATUS[r.status]||r.status)}</span></td>
        </tr>`).join('');
      document.getElementById('loy-hist-wrap').classList.remove('hidden');
    } catch(e){ /* silent */ }
  }

  async function load(){
    try {
      const res = await fetch('{{ route('my_loyalty.summary') }}', { headers:{'Accept':'application/json'} });
      loading.classList.add('hidden');
      if (!res.ok) throw new Error('not ok');
      const d = await res.json();
      content.classList.remove('hidden');
      render(d);
    } catch(e){ loading.classList.add('hidden'); }
  }

  document.addEventListener('click', async function(e){
    const btn = e.target.closest('.loy-redeem');
    if (!btn) return;
    btn.disabled = true;
    try {
      const res = await fetch('{{ route('my_loyalty.redeem') }}', {
        method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},
        body: JSON.stringify({ reward_id: Number(btn.dataset.id) })
      });
      const d = await res.json().catch(()=>({}));
      if (res.ok){
        let msg = @json(__('messages.RewardRedeemedMsg'));
        if (d.code) msg += ' ' + @json(__('messages.YourCode')) + ': ' + d.code;
        alert(msg);
        load();
      } else {
        alert(d.error || @json(__('messages.Failed')));
        btn.disabled = false;
      }
    } catch(err){ btn.disabled = false; }
  });

  load();
})();
</script>
@endsection
