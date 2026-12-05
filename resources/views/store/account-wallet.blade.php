@extends('layouts.store')

@section('content')
@php
  use App\Models\StoreSetting;
  $s = $s ?? StoreSetting::first();
  $currency = $s->currency_code ?? '$';
@endphp

<div class="container py-6 lg:py-10" id="wallet-app">
  <div class="account-layout grid lg:grid-cols-[260px_minmax(0,1fr)] gap-6 lg:gap-8 items-start">
    @include('store.partials.account-nav')
    <div class="min-w-0 space-y-6">

  <header class="flex items-end justify-between flex-wrap gap-4">
    <div>
      <span class="section-kicker">{{ __('messages.Account') }}</span>
      <h1 class="section-title">{{ __('messages.MyWallet') }}</h1>
      <p class="text-fg-secondary text-sm mt-1.5 m-0">{{ __('messages.WalletHint') }}</p>
    </div>
    <a href="{{ route('account.orders') }}" class="btn btn-secondary">
      <x-store.icon name="package" class="w-4 h-4" />{{ __('messages.MyOrders') }}
    </a>
  </header>

  <div id="wal-loading" class="text-center text-fg-muted py-14">
    <span class="spinner spinner-lg"></span>
  </div>

  <div id="wal-disabled" class="card empty-state py-14 hidden">
    <div class="empty-icon"><x-store.icon name="wallet" class="w-7 h-7" /></div>
    <h3>{{ __('messages.WalletUnavailable') }}</h3>
  </div>

  <div id="wal-content" class="hidden">
    <div class="grid gap-4 grid-cols-[repeat(auto-fit,minmax(260px,1fr))]">

      <!-- Balance -->
      <div class="relative overflow-hidden rounded-3xl border border-line-subtle p-6"
           style="background:
             radial-gradient(420px 220px at 0% 0%, rgb(var(--color-accent-500) / .14) 0%, transparent 60%),
             rgb(var(--color-bg-surface));">
        <span class="w-11 h-11 rounded-2xl bg-accent-500 text-white inline-flex items-center justify-center shadow-md mb-4">
          <x-store.icon name="wallet" class="w-5 h-5" />
        </span>
        <div class="text-fg-muted text-sm">{{ __('messages.WalletBalance') }}</div>
        <div id="wal-balance" class="text-3xl sm:text-4xl font-extrabold tracking-tight text-fg-primary tabular-nums mt-1 leading-tight">—</div>
        <div id="wal-frozen" class="chip chip-warning mt-3 hidden">{{ __('messages.WalletFrozen') }}</div>
      </div>

      <!-- Redeem gift card -->
      <div class="card p-6">
        <span class="w-11 h-11 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center mb-4">
          <x-store.icon name="ticket" class="w-5 h-5" />
        </span>
        <label for="wal-code" class="block font-bold text-fg-primary mb-3">{{ __('messages.RedeemGiftCard') }}</label>
        <div class="flex gap-2">
          <input id="wal-code" type="text" class="input flex-1 min-w-0 uppercase" placeholder="{{ __('messages.GiftCardCode') }}" />
          <button id="wal-redeem-btn" class="btn btn-primary">{{ __('messages.Redeem') }}</button>
        </div>
        <div id="wal-redeem-msg" class="text-sm mt-2"></div>
      </div>

      <!-- Withdraw -->
      <div class="card p-6 hidden" id="wal-withdraw-card">
        <span class="w-11 h-11 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center mb-4">
          <x-store.icon name="cash" class="w-5 h-5" />
        </span>
        <label for="wal-wd-amount" class="block font-bold text-fg-primary mb-3">{{ __('messages.RequestWithdrawal') }}</label>
        <div class="flex gap-2">
          <input id="wal-wd-amount" type="number" step="0.01" min="0" class="input flex-1 min-w-0" placeholder="{{ __('messages.Amount') }}" />
          <button id="wal-wd-btn" class="btn btn-secondary">{{ __('messages.Request') }}</button>
        </div>
        <div id="wal-wd-hint" class="text-xs text-fg-muted mt-1.5"></div>
        <div id="wal-wd-msg" class="text-sm mt-2"></div>
      </div>
    </div>

    <!-- Transactions -->
    <h2 class="text-lg font-extrabold text-fg-primary mt-8 mb-4">{{ __('messages.RecentTransactions') }}</h2>
    <div id="wal-tx-empty" class="card px-5 py-8 text-center text-fg-muted text-sm hidden">{{ __('messages.NoTransactionsYet') }}</div>
    <div class="card overflow-x-auto hidden" id="wal-tx-wrap">
      <table class="w-full text-sm">
        <thead class="text-fg-muted text-xs">
          <tr class="border-b border-line-subtle">
            <th class="text-start font-semibold px-4 sm:px-5 py-3">{{ __('messages.Date') }}</th>
            <th class="text-start font-semibold px-4 py-3">{{ __('messages.Description') }}</th>
            <th class="text-end font-semibold px-4 py-3">{{ __('messages.Amount') }}</th>
            <th class="hidden sm:table-cell text-end font-semibold px-4 sm:px-5 py-3">{{ __('messages.Balance') }}</th>
          </tr>
        </thead>
        <tbody id="wal-tx-rows" class="divide-y divide-line-subtle"></tbody>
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
  const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';

  const loading = document.getElementById('wal-loading');
  const disabled = document.getElementById('wal-disabled');
  const content = document.getElementById('wal-content');

  const SOURCE = {
    checkout: @json(__('messages.WalletSourceCheckout')),
    pos_sale: @json(__('messages.WalletSourcePos')),
    refund: @json(__('messages.WalletSourceRefund')),
    withdrawal: @json(__('messages.WalletSourceWithdrawal')),
    adjustment: @json(__('messages.WalletSourceAdjustment')),
    gift_card: @json(__('messages.WalletSourceGiftCard')),
  };

  let minWithdrawal = 0;

  function money(n){ return cur + Number(n||0).toLocaleString('en-US', { minimumFractionDigits: PRICE_DECIMALS, maximumFractionDigits: PRICE_DECIMALS }); }
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
  function fmtDate(s){ return s ? String(s).substring(0,16).replace('T',' ') : '—'; }

  function renderSummary(d){
    document.getElementById('wal-balance').textContent = money(d.balance);
    if (d.status === 'frozen') document.getElementById('wal-frozen').classList.remove('hidden');

    if (d.withdrawal_enabled){
      document.getElementById('wal-withdraw-card').classList.remove('hidden');
      minWithdrawal = Number(d.min_withdrawal || 0);
      if (minWithdrawal > 0) document.getElementById('wal-wd-hint').textContent =
        @json(__('messages.MinWithdrawalHint')).replace(':min', money(minWithdrawal));
    }

    const rows = Array.isArray(d.transactions) ? d.transactions : [];
    const wrap = document.getElementById('wal-tx-wrap');
    const empty = document.getElementById('wal-tx-empty');
    if (!rows.length){ empty.classList.remove('hidden'); return; }
    document.getElementById('wal-tx-rows').innerHTML = rows.map(t => `
      <tr class="hover:bg-bg-muted/50 transition-colors">
        <td class="px-4 sm:px-5 py-4 text-fg-muted whitespace-nowrap">${fmtDate(t.created_at)}</td>
        <td class="px-4 py-4 text-fg-primary">${esc(SOURCE[t.source]||t.source)}${t.note ? `<div class="text-xs text-fg-muted">${esc(t.note)}</div>` : ''}</td>
        <td class="text-end px-4 py-4 font-bold whitespace-nowrap tabular-nums ${t.type==='credit' ? 'text-success' : 'text-danger'}">
          <span dir="ltr">${t.type==='credit' ? '+' : '-'}${money(t.amount)}</span>
        </td>
        <td class="hidden sm:table-cell text-end px-4 sm:px-5 py-4 text-fg-muted whitespace-nowrap tabular-nums"><span dir="ltr">${money(t.balance_after)}</span></td>
      </tr>`).join('');
    wrap.classList.remove('hidden');
  }

  async function load(){
    try {
      const res = await fetch('{{ route('my_wallet.summary') }}', { headers:{'Accept':'application/json'} });
      loading.classList.add('hidden');
      if (res.status === 403){ disabled.classList.remove('hidden'); return; }
      if (!res.ok) throw new Error('not ok');
      const d = await res.json();
      content.classList.remove('hidden');
      renderSummary(d);
    } catch(e){
      loading.classList.add('hidden');
      disabled.classList.remove('hidden');
    }
  }

  async function post(url, body){
    const res = await fetch(url, {
      method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':CSRF},
      body: JSON.stringify(body||{})
    });
    const d = await res.json().catch(()=>({}));
    return { ok: res.ok, d };
  }

  document.getElementById('wal-redeem-btn').addEventListener('click', async function(){
    const codeEl = document.getElementById('wal-code');
    const msg = document.getElementById('wal-redeem-msg');
    const code = (codeEl.value||'').trim();
    if (!code) return;
    this.disabled = true; msg.textContent = '';
    const { ok, d } = await post('{{ route('my_wallet.redeem') }}', { code });
    this.disabled = false;
    if (ok){
      msg.style.color = 'rgb(var(--color-success))';
      msg.textContent = @json(__('messages.GiftCardRedeemedMsg')).replace(':amount', money(d.credited));
      codeEl.value = '';
      load();
    } else {
      msg.style.color = 'rgb(var(--color-danger))';
      msg.textContent = d.error || @json(__('messages.GiftCardInvalid'));
    }
  });

  const wdBtn = document.getElementById('wal-wd-btn');
  if (wdBtn) wdBtn.addEventListener('click', async function(){
    const amtEl = document.getElementById('wal-wd-amount');
    const msg = document.getElementById('wal-wd-msg');
    const amount = Number(amtEl.value||0);
    if (!amount || amount <= 0) return;
    this.disabled = true; msg.textContent = '';
    const { ok, d } = await post('{{ route('my_wallet.withdraw') }}', { amount });
    this.disabled = false;
    if (ok){
      msg.style.color = 'rgb(var(--color-success))';
      msg.textContent = @json(__('messages.WithdrawalRequestedMsg'));
      amtEl.value = '';
      load();
    } else {
      msg.style.color = 'rgb(var(--color-danger))';
      msg.textContent = d.error || @json(__('messages.Failed'));
    }
  });

  load();
})();
</script>
@endsection
