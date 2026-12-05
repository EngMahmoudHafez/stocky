{{-- "My Account" navigation. Only lists account features that exist in the app;
     add new items here as their pages are built.
     Desktop (lg+): a clean sticky card with an active pill.
     Mobile: a horizontally scrolling pill bar above the page content. --}}
@php
  use App\Models\StoreSetting;
  $accNav = $accNav ?? StoreSetting::first();
  $walletEnabled = (bool) optional($accNav)->wallet_enabled;

  $items = [
    ['label' => __('messages.Dashboard'),      'icon' => 'home',       'url' => route('account'),          'active' => request()->routeIs('account'),        'show' => true],
    ['label' => __('messages.Orders'),         'icon' => 'package',    'url' => route('account.orders'),   'active' => request()->routeIs('account.orders'), 'show' => true],
    ['label' => __('messages.MyReturns'),      'icon' => 'refresh',    'url' => route('account.returns'),  'active' => request()->routeIs('account.returns'),'show' => true],
    ['label' => __('messages.MyRewards'),      'icon' => 'gift',       'url' => route('account.rewards'),  'active' => request()->routeIs('account.rewards'),'show' => true],
    ['label' => __('messages.MyWallet'),       'icon' => 'wallet',     'url' => route('account.wallet'),   'active' => request()->routeIs('account.wallet'), 'show' => $walletEnabled],
    ['label' => __('messages.MyWishlist'),     'icon' => 'heart',      'url' => route('store.wishlist'),   'active' => request()->routeIs('store.wishlist'), 'show' => true],
    ['label' => __('messages.Addresses'),      'icon' => 'map-pin',    'url' => route('account').'#address',          'active' => false,               'show' => true],
    ['label' => __('messages.AccountDetails'), 'icon' => 'user',       'url' => route('account').'#account-details', 'active' => false,               'show' => true],
  ];
@endphp

<aside class="account-nav min-w-0 lg:sticky lg:top-28 lg:rounded-2xl lg:border lg:border-line-subtle lg:bg-bg-surface lg:p-3 lg:shadow-sm">
  <div class="account-nav-title hidden lg:block px-3 pt-2 pb-3 text-xs font-bold uppercase tracking-widest text-fg-muted">{{ __('messages.MyAccount') }}</div>
  <nav class="account-nav-list -mx-4 px-4 lg:mx-0 lg:px-0 flex lg:flex-col gap-2 lg:gap-1 overflow-x-auto lg:overflow-visible pb-1 lg:pb-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
    @foreach($items as $it)
      @if($it['show'])
        <a href="{{ $it['url'] }}"
           @if($it['active']) aria-current="page" @endif
           class="account-nav-link {{ $it['active'] ? 'is-active bg-accent-500 text-white lg:bg-accent-500/10 lg:text-accent-500 lg:dark:bg-accent-500/40 lg:dark:text-fg-primary border-transparent font-semibold' : 'bg-bg-surface lg:bg-transparent text-fg-secondary hover:text-fg-primary hover:bg-bg-muted border-line-subtle font-medium' }}
                  shrink-0 inline-flex items-center gap-2.5 h-10 lg:h-11 px-4 lg:px-3 rounded-full lg:rounded-xl border lg:border-0 text-sm whitespace-nowrap no-underline transition-colors">
          <x-store.icon :name="$it['icon']" class="w-4 h-4 shrink-0 {{ $it['active'] ? '' : 'lg:text-fg-muted' }}" />
          <span>{{ $it['label'] }}</span>
        </a>
      @endif
    @endforeach
    <form method="POST" action="{{ route('store.logout') }}" class="m-0 shrink-0 lg:mt-2 lg:pt-2 lg:border-t lg:border-line-subtle">
      @csrf
      <button type="submit" class="account-nav-link account-nav-logout w-full inline-flex items-center gap-2.5 h-10 lg:h-11 px-4 lg:px-3 rounded-full lg:rounded-xl border border-line-subtle lg:border-0 bg-bg-surface lg:bg-transparent text-sm font-medium text-danger hover:bg-danger/10 whitespace-nowrap cursor-pointer transition-colors">
        <x-store.icon name="log-out" class="w-4 h-4 shrink-0" />
        <span>{{ __('messages.Logout') }}</span>
      </button>
    </form>
  </nav>
</aside>
<script>
  // Mobile pill bar: bring the active item into view (works for LTR and RTL).
  (function () {
    var nav = document.currentScript.previousElementSibling.querySelector('.account-nav-list');
    var active = nav && nav.querySelector('.account-nav-link.is-active');
    if (!active || nav.scrollWidth <= nav.clientWidth) return;
    var n = nav.getBoundingClientRect(), a = active.getBoundingClientRect();
    nav.scrollLeft += (a.left + a.width / 2) - (n.left + n.width / 2);
  })();
</script>
