{{-- layouts/store.blade.php — Tailwind + Alpine shell. Bootstrap 5 removed
     entirely; all dialogs, drawers, tabs, dropdowns use Alpine. --}}
@php
  use Illuminate\Support\Str;

  // Defensive default: SEO helpers call methods on $s (fatal on null), so never
  // let a view that forgot to pass settings take the whole page down.
  $s = $s ?? (\App\Models\StoreSetting::first() ?: new \App\Models\StoreSetting);

  $categories = $categories ?? collect();
  $primary   = $s->primary_color   ?? '#3B82F6';
  $secondary = $s->secondary_color ?? '#22D3EE';
  $title     = $s->seo_meta_title  ?? ($s->store_name ?? __('messages.Store'));
  $desc      = $s->seo_meta_description ?? '';

  // Social links — normalize to [{platform,url}]
  $social = $s->social_links ?? [];
  if (is_string($social)) {
      $d = json_decode($social, true);
      if (json_last_error() === JSON_ERROR_NONE) $social = $d;
  }
  if (!is_array($social)) { $social = []; }
  $isAssoc = !empty($social) && array_keys($social) !== range(0, count($social) - 1);
  if ($isAssoc) {
      $social = collect($social)->map(fn($u,$p)=>['platform'=>$p,'url'=>$u])->values()->all();
  }

  $assetPath = function ($p) {
      if (!$p) return '';
      return Str::startsWith($p, ['/','http://','https://']) ? $p : asset($p);
  };

  $client = Auth::guard('store')->user();

  $accountUrl   = url('/online_store/account');
  $ordersUrl    = url('/online_store/account/orders');
  $logoutUrl    = url('/online_store/logout');
  $loginUrl     = url('/online_store/login');
  $registerUrl  = url('/online_store/register');

  $displayName = $client ? ($client->username ?: ($client->email ?? __('messages.Account'))) : '';
  $initial     = $client ? Str::upper(Str::substr($displayName, 0, 1)) : '';
  $avatar      = $client ? ($client->avatar_path ?? $client->avatar_url ?? null) : null;
  $avatarSrc   = $avatar
                  ? (Str::startsWith($avatar, ['http://','https://','/']) ? $avatar : asset($avatar))
                  : null;

  // Content versions bypass stale asset responses even when deployments preserve timestamps.
  // The content hash is cached per file stat (size/mtime/inode/ctime), not re-hashed per request.
  $cssStore = \App\Support\StoreAssetVersion::url('js/storefront.css');
  $jsStore  = \App\Support\StoreAssetVersion::url('js/storefront.min.js');

  $rtlLocales = ['ar','he','fa','ur'];
  $isRtl = in_array(app()->getLocale(), $rtlLocales);

  $hexToRgbTriplet = function ($hex) {
      $hex = ltrim((string) $hex, '#');
      if (strlen($hex) === 3) $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
      if (strlen($hex) !== 6 || !ctype_xdigit($hex)) return '59 130 246';
      return hexdec(substr($hex,0,2)) . ' ' . hexdec(substr($hex,2,2)) . ' ' . hexdec(substr($hex,4,2));
  };
  $accent500Rgb = $hexToRgbTriplet($primary);
  // Hover/pressed shade: the store colour ~15% darker (was the same colour, so hovers were flat).
  $accent600Rgb = implode(' ', array_map(fn ($c) => (int) round($c * 0.85), explode(' ', $accent500Rgb)));
  $accent400Rgb = $hexToRgbTriplet($secondary);

  // Text-safe accent ("--color-accent-fg") for accent-coloured TEXT. Filled surfaces (btn-primary,
  // topbar, badges with white text) keep the real store colour. Dark mode: mix the store colour
  // toward white until it reads on the dark page (luminance >= 0.30, ~6:1 on bg-base). Light mode:
  // darken a very light store colour until it reads on white (luminance <= 0.18, ~4.5:1).
  $relLum = function (array $c) {
      $f = function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4; };
      return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
  };
  $mixRgb = function (string $triplet, int $target, callable $done) {
      $c = array_map('intval', explode(' ', $triplet));
      for ($t = 0.0; $t <= 1.0001; $t += 0.05) {
          $m = array_map(fn ($v) => (int) round($v + ($target - $v) * $t), $c);
          if ($done($m)) return implode(' ', $m);
      }
      return implode(' ', $m);
  };
  $accentFgLightRgb = $mixRgb($accent500Rgb, 0,   fn ($m) => $relLum($m) <= 0.18);
  $accentFgDarkRgb  = $mixRgb($accent500Rgb, 255, fn ($m) => $relLum($m) >= 0.30);

  $modalRegEnabled = $s->registration_enabled ?? true;
  $modalInviteRequired = $s->require_invite_code ?? false;
  $hidePrices = !$client && ($s->hide_prices_for_guests ?? false);

  // ===== SEO (per-page $seo overrides, else StoreSetting defaults) =====
  $seo        = (isset($seo) && is_array($seo)) ? $seo : [];
  $storeName  = $s->store_name ?: ($s->seo_meta_title ?: __('messages.Store'));
  $seoPage    = $seo['title'] ?? null;
  $seoTpl     = trim((string) ($s->seo_title_template ?? ''));
  if ($seoPage) {
      $seoTitle = $seoTpl !== ''
          ? str_replace(['{page}', '{store}'], [$seoPage, $storeName], $seoTpl)
          : ($seoPage . ' — ' . $storeName);
  } else {
      $seoTitle = $s->seo_meta_title ?: $storeName;
  }
  $seoDesc      = $seo['description'] ?? ($s->seo_meta_description ?? '');
  $seoCanonical = $seo['canonical'] ?? $s->storeUrl(ltrim(request()->getPathInfo(), '/'));
  // Phase 4 – W2-C: one URL per language (default language plain, the other ?lang=xx).
  $seoAlternates = \App\Services\StoreUrls::languageAlternates($seoCanonical, $s);
  $seoCanonical = $seoAlternates[app()->getLocale()] ?? $seoCanonical;
  $seoType      = $seo['type'] ?? 'website';
  $ogImgRaw     = $seo['image'] ?? ($s->logo_path ?: ($s->hero_image_path ?: null));
  $seoImage     = $ogImgRaw ? (Str::startsWith($ogImgRaw, ['http://','https://']) ? $ogImgRaw : asset($ogImgRaw)) : null;
  $seoNoindex   = ! empty($seo['noindex']);
  $seoJsonLd    = $seo['jsonld'] ?? null;
  $orgLogo      = $s->logo_path ? (Str::startsWith($s->logo_path, ['http://','https://']) ? $s->logo_path : asset($s->logo_path)) : null;
  $seoSameAs    = collect($social)->map(fn ($x) => $x['url'] ?? null)->filter()->values()->all();

  // Site-wide JSON-LD (built here so the "@type" keys never hit Blade's @directive parser).
  $ldFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
  $orgLd = array_merge([
      '@context' => 'https://schema.org',
      '@type' => 'Organization',
      'name' => $storeName,
      'url' => $s->canonicalBase(),
  ], $orgLogo ? ['logo' => $orgLogo] : [], $seoSameAs ? ['sameAs' => $seoSameAs] : []);
  $siteLd = [
      '@context' => 'https://schema.org',
      '@type' => 'WebSite',
      'name' => $storeName,
      'url' => $s->canonicalBase(),
      'potentialAction' => [
          '@type' => 'SearchAction',
          'target' => $s->storeUrl('online_store/shop') . '?q={search_term_string}',
          'query-input' => 'required name=search_term_string',
      ],
  ];
  $extraLd = $seoJsonLd ? ((isset($seoJsonLd[0]) && is_array($seoJsonLd[0])) ? $seoJsonLd : [$seoJsonLd]) : [];

  // ===== Menus (admin-managed; fall back to defaults when empty) =====
  $menusData = is_array($s->menus ?? null) ? $s->menus : [];
  $menuItems = function ($key) use ($menusData) {
      $items = $menusData[$key] ?? [];
      if (! is_array($items)) return [];
      return collect($items)
          ->filter(fn ($it) => is_array($it) && trim((string) ($it['label'] ?? '')) !== '')
          ->map(fn ($it) => ['label' => (string) $it['label'], 'url' => \App\Models\StoreSetting::menuItemUrl($it)])
          ->values()->all();
  };
  $headerMenu        = $menuItems('header');
  $footerShopMenu    = $menuItems('footer_shop');
  $footerSupportMenu = $menuItems('footer_support');
@endphp
<!doctype html>
<html lang="{{ str_replace('_','-', app()->getLocale() ?? 'en') }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
  <meta charset="utf-8" />
  <title>{{ $seoTitle }}</title>
  <meta name="description" content="{{ $seoDesc }}" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link rel="canonical" href="{{ $seoCanonical }}" />
  @if($seoNoindex)<meta name="robots" content="noindex, nofollow" />@else
  @foreach($seoAlternates as $hl => $hlUrl)
  <link rel="alternate" hreflang="{{ $hl }}" href="{{ $hlUrl }}" />
  @endforeach
  @endif
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <meta name="currency" content="{{ $s->currency_code ?? '$' }}">
  <meta name="price-decimals" content="{{ \App\utils\helpers::price_decimals() }}">

  {{-- Open Graph --}}
  <meta property="og:type" content="{{ $seoType }}" />
  <meta property="og:site_name" content="{{ $storeName }}" />
  <meta property="og:title" content="{{ $seoTitle }}" />
  <meta property="og:description" content="{{ $seoDesc }}" />
  <meta property="og:url" content="{{ $seoCanonical }}" />
  <meta property="og:locale" content="{{ app()->getLocale() }}" />
  @if($seoImage)<meta property="og:image" content="{{ $seoImage }}" />@endif

  {{-- Twitter card --}}
  <meta name="twitter:card" content="{{ $seoImage ? 'summary_large_image' : 'summary' }}" />
  <meta name="twitter:title" content="{{ $seoTitle }}" />
  <meta name="twitter:description" content="{{ $seoDesc }}" />
  @if($seoImage)<meta name="twitter:image" content="{{ $seoImage }}" />@endif

  {{-- JSON-LD: Organization + WebSite (site-wide) + per-page --}}
  <script type="application/ld+json">{!! json_encode($orgLd, $ldFlags) !!}</script>
  <script type="application/ld+json">{!! json_encode($siteLd, $ldFlags) !!}</script>
  @foreach($extraLd as $ld)
    <script type="application/ld+json">{!! json_encode($ld, $ldFlags) !!}</script>
  @endforeach

  {{-- Per-request config for the cached storefront bundle + theme bootstrap (runs before paint, no FOUC) --}}
  <script>
    window.__LOGGED_IN__ = @json((bool) $client);
    window.__ALLOW_OVERSELLING__ = @json($s->allow_overselling ?? true);
    window.__HIDE_PRICES__ = @json($hidePrices);
    window.__SHOW_STOCK__ = @json($s->show_stock ?? true);
    window.__MSG_ONLY_X_STOCK__ = @json(__('messages.Only_x_available_in_stock'));
    window.__MSG_MAX_ADDED__ = @json(__('messages.Max_stock_added_to_cart'));
    window.__MSG_ALREADY_MAX__ = @json(__('messages.Already_max_in_cart'));
    window.__MSG_ADDED__ = @json(__('messages.Added'));
    try { if (localStorage.getItem('store.theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}
  </script>

  @if(!empty($s->favicon_path))
    <link rel="icon" href="{{ $assetPath($s->favicon_path) }}" />
  @endif

  {{-- PWA --}}
  <link rel="manifest" href="/manifest-store.webmanifest">
  <meta name="theme-color" content="{{ $primary }}">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="{{ $s->store_name ?? 'Store' }}">
  <link rel="apple-touch-icon" href="{{ \App\Support\StoreAssetVersion::url('pwa_images/pwa-icon-192.png', true) }}">

  {{-- Fonts — one family per language: Cairo for Arabic (it has Latin too), Inter otherwise --}}
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet"
        href="https://fonts.googleapis.com/css2?family={{ $isRtl ? 'Cairo:wght@400;500;600;700;800' : 'Inter:wght@400;500;600;700;800' }}&display=swap">

  {{-- Storefront bundle --}}
  <link rel="stylesheet" href="{{ $cssStore }}">

  <style>
    :root {
      --color-accent-500: {{ $accent500Rgb }};
      --color-accent-400: {{ $accent400Rgb }};
      --color-accent-600: {{ $accent600Rgb }};
      --color-accent-glow: rgb({{ $accent500Rgb }} / 0.35);
      --color-accent-fg: {{ $accentFgLightRgb }};
    }
    .dark { --color-accent-glow: rgb({{ $accent500Rgb }} / 0.45); --color-accent-fg: {{ $accentFgDarkRgb }}; }

    body { font-family: {{ $s->font_family ?? 'Inter, system-ui, sans-serif' }}; }
    @if($isRtl)
    /* Arabic storefront: Cairo first, then the store font. */
    body { font-family: 'Cairo', {{ $s->font_family ?? 'Inter, system-ui, sans-serif' }}; }
    @endif


    {!! $s->custom_css ?? '' !!}
  </style>
</head>
<body x-data class="bg-bg-base text-fg-primary antialiased min-h-screen flex flex-col">

  {{-- Topbar --}}
  <div class="bg-accent-500 text-white text-xs font-medium">
    <div class="container flex items-center justify-center md:justify-between gap-3 h-9">
      <div class="truncate">{{ $s->topbar_text_left ?? __('messages.TopbarLeft') }}</div>
      <div class="hidden md:flex items-center gap-2">
        <span class="px-2 py-0.5 rounded-full bg-white/20 text-[11px] font-bold">{{ __('messages.New') }}</span>
        <span>{{ $s->topbar_text_right ?? __('messages.TopbarRight') }}</span>
      </div>
    </div>
  </div>

  {{-- Header --}}
  <header class="sticky top-0 z-40 bg-bg-surface/90 backdrop-blur-md border-b border-line-subtle">
    <div class="container">
      <div class="flex items-center gap-3 h-[4.5rem]">

        {{-- Mobile menu trigger --}}
        <button type="button"
                class="lg:hidden btn btn-ghost btn-icon"
                @click="window.StoreUI.open('mobileCategorySidebar')"
                aria-label="{{ __('messages.Menu') }}">
          <x-store.icon name="menu" class="w-6 h-6" />
        </button>

        {{-- Logo --}}
        <a href="{{ route('store.index') }}" class="flex items-center gap-2 shrink-0">
          @if(!empty($s->logo_path))
            <img src="{{ $assetPath($s->logo_path) }}" alt=""
                 class="h-9 max-w-[160px] object-contain">
            <span class="font-bold text-lg">{{ $s->store_name }}</span>
          @else
            <span class="font-extrabold text-xl tracking-tight">{{ $s->store_name ?? __('messages.Store') }}</span>
          @endif
        </a>

        {{-- Desktop nav (admin-managed main menu, else defaults) --}}
        <nav class="hidden lg:flex items-center ms-2">
          @if(!empty($headerMenu))
            @foreach($headerMenu as $mi)
              <a href="{{ $mi['url'] }}"
                 class="px-3.5 h-10 inline-flex items-center text-sm font-semibold text-fg-secondary hover:text-fg-primary hover:bg-bg-muted rounded-full transition-colors">
                {{ $mi['label'] }}
              </a>
            @endforeach
          @else
            <a href="{{ route('store.index') }}"
               class="px-3.5 h-10 inline-flex items-center text-sm font-semibold text-fg-secondary hover:text-fg-primary hover:bg-bg-muted rounded-full transition-colors">
              {{ __('messages.Home') }}
            </a>
            <a href="{{ route('store.shop') }}"
               class="px-3.5 h-10 inline-flex items-center text-sm font-semibold text-fg-secondary hover:text-fg-primary hover:bg-bg-muted rounded-full transition-colors">
              {{ __('messages.Shop') }}
            </a>
            <a href="{{ route('store.contact') }}"
               class="px-3.5 h-10 inline-flex items-center text-sm font-semibold text-fg-secondary hover:text-fg-primary hover:bg-bg-muted rounded-full transition-colors">
              {{ __('messages.Support') }}
            </a>
          @endif
        </nav>

        {{-- Search (desktop) --}}
        <div class="hidden md:flex flex-1 max-w-xl mx-4 relative"
             x-data="searchBox('{{ route('store.search.suggestions') }}')"
             @click.outside="results = []">
          <form action="{{ route('store.shop') }}" method="GET" class="w-full relative">
            <x-store.icon name="search"
                          class="absolute start-3 top-1/2 -translate-y-1/2 w-5 h-5 text-fg-muted" />
            <input type="text" name="q" id="store-search-input"
                   class="input ps-10 pe-4"
                   autocomplete="off"
                   placeholder="{{ __('messages.SearchProducts') }}"
                   value="{{ request('q') }}"
                   x-model="q"
                   @input.debounce.250ms="fetch">
            <div x-show="results.length" x-cloak class="store-suggest max-h-96">
              <template x-for="p in results" :key="p.id">
                <a :href="p.url" class="store-suggest-item">
                  <img :src="p.image_url" :alt="p.name" class="w-11 h-11 rounded-lg object-cover bg-bg-muted shrink-0" loading="lazy" decoding="async">
                  <div class="flex-1 min-w-0">
                    <div class="text-sm font-medium truncate" x-text="p.name"></div>
                    <div class="text-xs text-fg-muted" x-text="p.code || ''"></div>
                    <div class="text-sm font-mono text-accent-500"
                         x-text="window.__HIDE_PRICES__ ? '' : ('{{ $s->currency_code ?? '$' }}' + p.display_price)"></div>
                  </div>
                </a>
              </template>
            </div>
          </form>
        </div>

        {{-- Actions cluster --}}
        <div class="ms-auto flex items-center gap-1">

          {{-- Mobile search --}}
          <button type="button"
                  class="md:hidden btn btn-ghost btn-icon"
                  @click="window.StoreUI.open('mobileSearchOverlay')"
                  aria-label="{{ __('messages.Search') }}">
            <x-store.icon name="search" class="w-5 h-5" />
          </button>

          {{-- Theme toggle --}}
          <button type="button"
                  class="btn btn-ghost btn-icon"
                  onclick="window.StoreTheme && window.StoreTheme.toggle()"
                  aria-label="{{ __('messages.ToggleTheme') }}"
                  title="{{ __('messages.ToggleTheme') }}">
            <x-store.icon name="moon" class="w-5 h-5 inline dark:hidden" />
            <x-store.icon name="sun"  class="w-5 h-5 hidden dark:inline" />
          </button>

          {{-- Language --}}
          @php $curLocale = app()->getLocale(); @endphp
          <div class="relative hidden md:block" x-data="dropdown()" @click.outside="close" @keydown.escape.window="close">
            <button type="button" class="btn btn-ghost h-10 px-3 text-sm font-semibold gap-1.5" @click="toggle"
                    :aria-expanded="open.toString()" aria-haspopup="true">
              <x-store.icon name="globe" class="w-4 h-4" />{{ strtoupper($curLocale) }}
              <x-store.icon name="chevron-down" class="w-3 h-3 transition-transform" ::class="open && 'rotate-180'" />
            </button>
            <div x-show="open" x-cloak
                 x-transition.origin.top class="store-menu end-0 w-44">
              @foreach(['ar' => 'العربية', 'en' => 'English'] as $lc => $lcName)
                <a class="store-menu-item {{ $curLocale === $lc ? 'is-active' : '' }}" href="{{ \App\Services\StoreUrls::switchLanguageUrl($lc) }}" hreflang="{{ $lc }}" lang="{{ $lc }}">
                  <span class="store-menu-code">{{ strtoupper($lc) }}</span>{{ $lcName }}
                  @if($curLocale === $lc)<x-store.icon name="check" class="w-4 h-4 ms-auto text-accent-500" />@endif
                </a>
              @endforeach
            </div>
          </div>

          {{-- Account --}}
          @if($client)
            <div class="relative hidden md:block" x-data="dropdown()" @click.outside="close" @keydown.escape.window="close">
              <button type="button" class="btn btn-ghost h-10 ps-1.5 pe-3 gap-2" @click="toggle"
                      :aria-expanded="open.toString()" aria-haspopup="true">
                @if($avatarSrc)
                  <img src="{{ $avatarSrc }}" alt="" class="w-7 h-7 rounded-full object-cover" decoding="async">
                @else
                  <span class="w-7 h-7 rounded-full bg-accent-500/10 text-accent-500 text-xs font-bold inline-flex items-center justify-center">{{ $initial }}</span>
                @endif
                <span class="text-sm font-semibold max-w-[9rem] truncate">{{ Str::limit($displayName, 14) }}</span>
                <x-store.icon name="chevron-down" class="w-3 h-3" />
              </button>
              <div x-show="open" x-cloak
                   x-transition.origin.top class="store-menu end-0 w-64">
                <div class="flex items-center gap-3 px-3 pt-2 pb-3 mb-1 border-b border-line-subtle">
                  @if($avatarSrc)
                    <img src="{{ $avatarSrc }}" alt="" class="w-10 h-10 rounded-full object-cover" decoding="async">
                  @else
                    <span class="w-10 h-10 shrink-0 rounded-full bg-accent-500 text-white text-sm font-bold inline-flex items-center justify-center">{{ $initial }}</span>
                  @endif
                  <div class="min-w-0">
                    <div class="text-sm font-bold text-fg-primary truncate">{{ $displayName }}</div>
                    @if(!empty($client->email) && $client->email !== $displayName)
                      <div class="text-xs text-fg-muted truncate" dir="ltr">{{ $client->email }}</div>
                    @endif
                  </div>
                </div>
                <a class="store-menu-item" href="{{ $accountUrl }}">
                  <x-store.icon name="user" class="w-4 h-4" />{{ __('messages.Profile') }}
                </a>
                <a class="store-menu-item" href="{{ $ordersUrl }}">
                  <x-store.icon name="package" class="w-4 h-4" />{{ __('messages.Orders') }}
                </a>
                <a class="store-menu-item" href="{{ url('/online_store/account/wishlist') }}">
                  <x-store.icon name="heart" class="w-4 h-4" />{{ __('messages.MyWishlist') }}
                  <span class="wishlist-count ms-auto text-xs text-fg-muted"></span>
                </a>
                <a class="store-menu-item" href="{{ url('/online_store/account/returns') }}">
                  <x-store.icon name="rotate-ccw" class="w-4 h-4" />{{ __('messages.MyReturns') }}
                </a>
                @if(optional($s ?? \App\Models\StoreSetting::first())->wallet_enabled)
                <a class="store-menu-item" href="{{ url('/online_store/account/wallet') }}">
                  <x-store.icon name="wallet" class="w-4 h-4" />{{ __('messages.MyWallet') }}
                </a>
                @endif
                <a class="store-menu-item" href="{{ url('/online_store/account/rewards') }}">
                  <x-store.icon name="gift" class="w-4 h-4" />{{ __('messages.MyRewards') }}
                </a>
                <div class="border-t border-line-subtle my-1.5"></div>
                <form method="POST" action="{{ $logoutUrl }}">
                  @csrf
                  <button type="submit" class="store-menu-item w-full text-start text-danger hover:text-danger">
                    <x-store.icon name="log-out" class="w-4 h-4" />{{ __('messages.Logout') }}
                  </button>
                </form>
              </div>
            </div>
          @else
            <a href="{{ $loginUrl }}" class="hidden md:inline-flex btn btn-secondary btn-sm">
              <x-store.icon name="user" class="w-4 h-4" />{{ __('messages.SignIn') }}
            </a>
          @endif

          {{-- Cart --}}
          <button type="button"
                  class="btn btn-primary h-10 px-4 relative"
                  @click="window.StoreUI.open('miniCart')"
                  aria-label="{{ __('messages.Cart') }}">
            <x-store.icon name="cart" class="w-5 h-5" />
            <span class="hidden sm:inline ms-1">{{ __('messages.Cart') }}</span>
            <span class="cart-count inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-white text-accent-500 text-[11px] font-bold ms-1">0</span>
          </button>
        </div>
      </div>
    </div>

    {{-- Horizontal category bar (home & shop only) --}}
    @if(!empty($showCategoryBar) && $categories->count())
      <div class="hidden lg:block border-t border-line-subtle">
        <div class="container">
          <ul class="flex flex-wrap items-center gap-1 py-2">
            @foreach($categories as $category)
              <li class="relative group shrink-0">
                <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($category)) }}"
                   class="px-3.5 h-8 inline-flex items-center gap-1 text-sm font-medium rounded-full transition-colors {{ request('category') == $category->id ? 'text-accent-500 bg-accent-500/10' : 'text-fg-secondary hover:text-fg-primary hover:bg-bg-muted' }}">
                  {{ $category->name }}
                  @if(($category->subcategories ?? collect())->count())
                    <x-store.icon name="chevron-down" class="w-3 h-3" />
                  @endif
                </a>
                @if(($category->subcategories ?? collect())->count())
                  <div class="hidden group-hover:block absolute top-full start-0 pt-1 z-30">
                    <div class="min-w-[14rem] bg-bg-elevated border border-line-subtle rounded-xl shadow-lg p-1.5">
                      @foreach($category->subcategories as $sub)
                        <a href="{{ route('store.shop', ['category' => $category->id, 'sub_category' => $sub->id]) }}"
                           class="block px-3 py-2 text-sm rounded-lg text-fg-primary hover:bg-bg-muted hover:text-accent-500">
                          {{ $sub->name }}
                        </a>
                      @endforeach
                    </div>
                  </div>
                @endif
              </li>
            @endforeach
          </ul>
        </div>
      </div>
    @endif
  </header>

  {{-- Vehicle Fitment selector bar (only when the feature is enabled) --}}
  @include('store.partials.vehicle-selector')

  {{-- Mobile Category Sidebar (Alpine drawer) --}}
  <div id="mobileCategorySidebar" x-data="drawer({ side: 'start' })" @keydown.window="onEsc">
    <template x-teleport="body">
      <div x-show="isOpen" x-cloak class="fixed inset-0 z-[60]">
        <div x-show="isOpen" x-transition.opacity
             class="drawer-backdrop" @click="close"></div>
        <aside x-show="isOpen"
               x-transition:enter="transition ease-smooth duration-base"
               x-transition:enter-start="-translate-x-full rtl:translate-x-full"
               x-transition:enter-end="translate-x-0"
               x-transition:leave="transition ease-smooth duration-fast"
               x-transition:leave-start="translate-x-0"
               x-transition:leave-end="-translate-x-full rtl:translate-x-full"
               class="drawer-panel drawer-start store-sheet" role="dialog" aria-modal="true" aria-label="{{ __('messages.Menu') }}">
          <div class="drawer-header">
            <a href="{{ route('store.index') }}" class="flex items-center gap-2 min-w-0">
              @if(!empty($s->logo_path))
                <img src="{{ $assetPath($s->logo_path) }}" alt="" class="h-8 max-w-[120px] object-contain" decoding="async">
              @endif
              <span class="font-extrabold text-lg tracking-tight truncate">{{ $s->store_name ?? __('messages.Store') }}</span>
            </a>
            <button type="button" class="btn btn-ghost btn-icon" @click="close" aria-label="{{ __('messages.Close') }}">
              <x-store.icon name="x" class="w-5 h-5" />
            </button>
          </div>

          <div class="px-4 pt-4 pb-3">
            <div class="relative" x-data="searchBox('{{ route('store.search.suggestions') }}')"
                 @click.outside="results = []">
              <form action="{{ route('store.shop') }}" method="GET" class="relative">
                <x-store.icon name="search" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-fg-muted" />
                <input type="text" name="q" class="input ps-11 bg-bg-muted border-transparent"
                       placeholder="{{ __('messages.SearchProducts') }}"
                       autocomplete="off"
                       x-model="q"
                       @input.debounce.250ms="fetch">
                <div x-show="results.length" x-cloak class="store-suggest max-h-80">
                  <template x-for="p in results" :key="p.id">
                    <a :href="p.url" class="store-suggest-item">
                      <img :src="p.image_url" :alt="p.name" class="w-10 h-10 rounded-lg object-cover bg-bg-muted shrink-0" loading="lazy" decoding="async">
                      <div class="flex-1 min-w-0">
                        <div class="text-sm font-medium truncate" x-text="p.name"></div>
                        <div class="text-sm font-semibold text-accent-500 tabular-nums"
                             x-text="window.__HIDE_PRICES__ ? '' : ('{{ $s->currency_code ?? '$' }}' + p.display_price)"></div>
                      </div>
                    </a>
                  </template>
                </div>
              </form>
            </div>
          </div>

          <div class="drawer-body px-3 pt-0 pb-4">
            {{-- Main links (admin menu, else defaults) --}}
            <nav class="pb-3 mb-3 border-b border-line-subtle">
              @if(!empty($headerMenu))
                @foreach($headerMenu as $mi)
                  <a href="{{ $mi['url'] }}" class="store-sheet-link">{{ $mi['label'] }}</a>
                @endforeach
              @else
                <a href="{{ route('store.index') }}" class="store-sheet-link"><x-store.icon name="home" class="w-5 h-5 text-fg-muted" />{{ __('messages.Home') }}</a>
                <a href="{{ route('store.shop') }}" class="store-sheet-link"><x-store.icon name="grid" class="w-5 h-5 text-fg-muted" />{{ __('messages.Shop') }}</a>
                <a href="{{ route('store.shop', ['deals' => 1]) }}" class="store-sheet-link"><x-store.icon name="tag" class="w-5 h-5 text-fg-muted" />{{ __('messages.Deals') }}</a>
                <a href="{{ route('store.contact') }}" class="store-sheet-link"><x-store.icon name="message" class="w-5 h-5 text-fg-muted" />{{ __('messages.Support') }}</a>
              @endif
            </nav>

            @if($categories->count())
              <div class="px-3 pb-2 text-xs font-bold uppercase tracking-wider text-fg-muted">{{ __('messages.Categories') }}</div>
              <ul class="space-y-0.5" x-data="sidebarMenu()">
                @foreach($categories as $category)
                  <li>
                    <div class="store-cat-row">
                      <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($category)) }}" class="store-cat-link">
                        {{ $category->name }}
                      </a>
                      @if(($category->subcategories ?? collect())->count())
                        <button type="button" class="store-cat-toggle"
                                @click="toggle({{ $category->id }})" :aria-expanded="is({{ $category->id }}).toString()"
                                aria-label="{{ $category->name }}">
                          <x-store.icon name="chevron-down" class="w-4 h-4" ::class="is({{ $category->id }}) && 'rotate-180'" />
                        </button>
                      @endif
                    </div>
                    @if(($category->subcategories ?? collect())->count())
                      <ul x-show="is({{ $category->id }})" x-cloak x-collapse class="store-subcats">
                        @foreach($category->subcategories as $sub)
                          <li>
                            <a href="{{ route('store.shop', ['category' => $category->id, 'sub_category' => $sub->id]) }}">
                              {{ $sub->name }}
                            </a>
                          </li>
                        @endforeach
                      </ul>
                    @endif
                  </li>
                @endforeach
              </ul>
            @endif
          </div>

          <div class="drawer-footer space-y-3">
            <div class="flex items-center gap-2">
              <div class="store-segment flex-1" role="group" aria-label="Language">
                @foreach(['ar' => 'العربية', 'en' => 'English'] as $lc => $lcName)
                  <a href="{{ \App\Services\StoreUrls::switchLanguageUrl($lc) }}" hreflang="{{ $lc }}" lang="{{ $lc }}"
                     class="store-segment-item {{ app()->getLocale() === $lc ? 'is-active' : '' }}">{{ $lcName }}</a>
                @endforeach
              </div>
              <button type="button" class="btn btn-secondary btn-icon shrink-0"
                      onclick="window.StoreTheme && window.StoreTheme.toggle()"
                      aria-label="{{ __('messages.ToggleTheme') }}">
                <x-store.icon name="moon" class="w-5 h-5 inline dark:hidden" />
                <x-store.icon name="sun"  class="w-5 h-5 hidden dark:inline" />
              </button>
            </div>
            @if($client)
              <a href="{{ $accountUrl }}" class="btn btn-secondary btn-block">
                <x-store.icon name="user" class="w-4 h-4" />{{ __('messages.MyAccount') }}
              </a>
            @else
              <a href="{{ $loginUrl }}" class="btn btn-primary btn-block">
                <x-store.icon name="log-in" class="w-4 h-4" />{{ __('messages.SignIn') }}
              </a>
            @endif
          </div>
        </aside>
      </div>
    </template>
  </div>

  {{-- Mobile search overlay (Alpine dialog) --}}
  <div id="mobileSearchOverlay" x-data="dialog()" @keydown.window="onEsc">
    <template x-teleport="body">
      <div x-show="isOpen" x-cloak
           x-transition:enter="transition ease-smooth duration-base" x-transition:enter-start="opacity-0 translate-y-2"
           x-transition:enter-end="opacity-100 translate-y-0"
           x-transition:leave="transition ease-smooth duration-fast" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
           class="fixed inset-0 z-[60] bg-bg-base md:hidden overflow-y-auto overscroll-contain"
           x-ref="panel" role="dialog" aria-modal="true" aria-label="{{ __('messages.Search') }}">
        <div class="sticky top-0 bg-bg-surface border-b border-line-subtle">
          <div class="container py-3"
               x-data="searchBox('{{ route('store.search.suggestions') }}')">
            <div class="flex items-center gap-2">
              <form action="{{ route('store.shop') }}" method="GET" class="flex-1 relative">
                <x-store.icon name="search" class="absolute start-3.5 top-1/2 -translate-y-1/2 w-5 h-5 text-fg-muted" />
                <input type="search" name="q" class="input ps-11 bg-bg-muted border-transparent"
                       autocomplete="off" enterkeyhint="search"
                       placeholder="{{ __('messages.SearchProducts') }}"
                       x-model="q"
                       @input.debounce.250ms="fetch"
                       x-ref="field">
              </form>
              <button type="button" class="btn btn-ghost h-11 px-3" @click="close()">
                {{ __('messages.Cancel') }}
              </button>
            </div>
            <div x-show="results.length" x-cloak class="mt-3 -mx-1 space-y-0.5">
              <template x-for="p in results" :key="p.id">
                <a :href="p.url" class="store-suggest-item rounded-xl">
                  <img :src="p.image_url" :alt="p.name" class="w-12 h-12 rounded-xl object-cover bg-bg-muted shrink-0" loading="lazy" decoding="async">
                  <div class="flex-1 min-w-0">
                    <div class="text-sm font-semibold truncate" x-text="p.name"></div>
                    <div class="text-sm font-semibold text-accent-500 tabular-nums"
                         x-text="window.__HIDE_PRICES__ ? '' : ('{{ $s->currency_code ?? '$' }}' + p.display_price)"></div>
                  </div>
                  <x-store.icon name="chevron-right" class="w-4 h-4 text-fg-muted rtl:rotate-180" />
                </a>
              </template>
            </div>
          </div>
        </div>
        @if($categories->count())
          <div class="container py-5">
            <div class="text-xs font-bold uppercase tracking-wider text-fg-muted mb-3">{{ __('messages.Categories') }}</div>
            <div class="flex flex-wrap gap-2">
              @foreach($categories->take(10) as $category)
                <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($category)) }}" class="store-chip-link">
                  {{ $category->name }}
                </a>
              @endforeach
            </div>
          </div>
        @endif
      </div>
    </template>
  </div>

  {{-- Page content --}}
  <main class="flex-1 pb-20 lg:pb-0">
    @yield('content')
  </main>

  {{-- Mobile bottom tab bar --}}
  @php
    $isHome = request()->routeIs('store.index');
    $isShop = request()->routeIs('store.shop') || request()->routeIs('store.category.show');
    $isAcct = request()->routeIs('store.account*') || str_contains(url()->current(), '/online_store/account');
  @endphp
  <nav class="store-tabbar lg:hidden" aria-label="{{ __('messages.Menu') }}">
    <div class="grid grid-cols-5 h-16">
      <a href="{{ route('store.index') }}" class="store-tab {{ $isHome ? 'is-active' : '' }}" @if($isHome) aria-current="page" @endif>
        <span class="store-tab-icon"><x-store.icon name="home" class="w-5 h-5" /></span>
        <span class="store-tab-label">{{ __('messages.Home') }}</span>
      </a>
      <a href="{{ route('store.shop') }}" class="store-tab {{ $isShop ? 'is-active' : '' }}" @if($isShop) aria-current="page" @endif>
        <span class="store-tab-icon"><x-store.icon name="grid" class="w-5 h-5" /></span>
        <span class="store-tab-label">{{ __('messages.Shop') }}</span>
      </a>
      <button type="button" class="store-tab" @click="window.StoreUI.open('mobileSearchOverlay')">
        <span class="store-tab-icon"><x-store.icon name="search" class="w-5 h-5" /></span>
        <span class="store-tab-label">{{ __('messages.Search') }}</span>
      </button>
      <button type="button" class="store-tab" @click="window.StoreUI.open('miniCart')">
        <span class="store-tab-icon relative">
          <x-store.icon name="cart" class="w-5 h-5" />
          <span class="cart-count store-tab-badge">0</span>
        </span>
        <span class="store-tab-label">{{ __('messages.Cart') }}</span>
      </button>
      @if($client)
        <a href="{{ $accountUrl }}" class="store-tab {{ $isAcct ? 'is-active' : '' }}" @if($isAcct) aria-current="page" @endif>
          <span class="store-tab-icon"><x-store.icon name="user" class="w-5 h-5" /></span>
          <span class="store-tab-label">{{ __('messages.Account') }}</span>
        </a>
      @else
        <a href="{{ $loginUrl }}" class="store-tab">
          <span class="store-tab-icon"><x-store.icon name="user" class="w-5 h-5" /></span>
          <span class="store-tab-label">{{ __('messages.SignIn') }}</span>
        </a>
      @endif
    </div>
  </nav>

  {{-- Footer --}}
  @php
    $contactEmail   = trim((string) ($s->contact_email ?? ''));
    $contactPhone   = trim((string) ($s->contact_phone ?? ''));
    $contactAddress = trim((string) ($s->contact_address ?? ''));
    $hasContact     = $contactEmail !== '' || $contactPhone !== '' || $contactAddress !== '';
  @endphp
  <footer class="store-footer">
    <div class="container pt-14 pb-8">
      <div class="grid grid-cols-2 md:grid-cols-12 gap-x-8 gap-y-10">
        {{-- Brand + about + social --}}
        <div class="col-span-2 md:col-span-12 lg:col-span-4">
          <a href="{{ route('store.index') }}" class="inline-flex items-center gap-2 mb-4">
            @if(!empty($s->logo_path))
              <img src="{{ $assetPath($s->logo_path) }}" alt="" class="h-9 max-w-[150px] object-contain" loading="lazy" decoding="async">
              <span class="font-bold text-lg">{{ $s->store_name }}</span>
            @else
              <span class="font-extrabold text-xl tracking-tight">{{ $s->store_name ?? __('messages.Store') }}</span>
            @endif
          </a>
          <p class="text-sm leading-7 text-fg-secondary max-w-sm">{{ $s->footer_text ?? __('messages.FooterAbout') }}</p>

          @if(!empty($social))
            <div class="flex flex-wrap items-center gap-2 mt-5" aria-label="{{ __('messages.FollowUs') }}">
              @foreach($social as $item)
                @php
                  $platform = is_array($item) ? ($item['platform'] ?? '') : (is_string($item) ? $item : '');
                  $url      = is_array($item) ? ($item['url'] ?? '#') : '#';
                  $iconName = strtolower(trim($platform));
                  if ($iconName === 'x') $iconName = 'twitter-x';
                @endphp
                @if($platform && $url)
                  <a href="{{ $url }}" target="_blank" rel="noopener"
                     aria-label="{{ ucfirst($platform) }}" title="{{ ucfirst($platform) }}"
                     class="store-social">
                    <x-store.icon :name="$iconName" class="w-4 h-4" />
                  </a>
                @endif
              @endforeach
            </div>
          @endif
        </div>

        {{-- Shop --}}
        <div class="lg:col-span-2 {{ $hasContact ? 'md:col-span-3' : 'md:col-span-4' }}">
          <h2 class="store-footer-title">{{ __('messages.Shop') }}</h2>
          <ul class="store-footer-links">
            @if(!empty($footerShopMenu))
              @foreach($footerShopMenu as $mi)
                <li><a href="{{ $mi['url'] }}">{{ $mi['label'] }}</a></li>
              @endforeach
            @else
              <li><a href="{{ route('store.shop') }}">{{ __('messages.AllProducts') }}</a></li>
              <li><a href="{{ route('store.shop', ['deals' => 1]) }}">{{ __('messages.Deals') }}</a></li>
              @foreach($categories->take(4) as $fcat)
                <li><a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($fcat)) }}">{{ $fcat->name }}</a></li>
              @endforeach
            @endif
          </ul>
        </div>

        {{-- Support --}}
        <div class="lg:col-span-2 {{ $hasContact ? 'md:col-span-3' : 'md:col-span-4' }}">
          <h2 class="store-footer-title">{{ __('messages.Support') }}</h2>
          <ul class="store-footer-links">
            @if(!empty($footerSupportMenu))
              @foreach($footerSupportMenu as $mi)
                <li><a href="{{ $mi['url'] }}">{{ $mi['label'] }}</a></li>
              @endforeach
            @else
              <li><a href="{{ route('store.contact') }}">{{ __('messages.ContactUs') }}</a></li>
              <li><a href="{{ route('store.order_lookup') }}">{{ __('storefront.lookup_title') }}</a></li>
            @endif
          </ul>
        </div>

        {{-- Account --}}
        <div class="lg:col-span-2 {{ $hasContact ? 'md:col-span-3' : 'md:col-span-4' }}">
          <h2 class="store-footer-title">{{ __('messages.MyAccount') }}</h2>
          <ul class="store-footer-links">
            @if($client)
              <li><a href="{{ $accountUrl }}">{{ __('messages.Profile') }}</a></li>
              <li><a href="{{ $ordersUrl }}">{{ __('messages.Orders') }}</a></li>
              <li><a href="{{ url('/online_store/account/wishlist') }}">{{ __('messages.MyWishlist') }}</a></li>
            @else
              <li><a href="{{ $loginUrl }}">{{ __('messages.SignIn') }}</a></li>
              @if($modalRegEnabled)
                <li><a href="{{ $registerUrl }}">{{ __('messages.CreateAccount') }}</a></li>
              @endif
            @endif
          </ul>
        </div>

        {{-- Contact (only when the store has contact details) --}}
        @if($hasContact)
          <div class="col-span-2 md:col-span-3 lg:col-span-2">
            <h2 class="store-footer-title">{{ __('messages.ContactUs') }}</h2>
            <ul class="space-y-3 text-sm text-fg-secondary">
              @if($contactPhone !== '')
                <li><a href="tel:{{ preg_replace('/[^0-9+]/', '', $contactPhone) }}" class="inline-flex items-center gap-2 hover:text-accent-500" dir="ltr">
                  <x-store.icon name="phone" class="w-4 h-4 text-fg-muted shrink-0" />{{ $contactPhone }}</a></li>
              @endif
              @if($contactEmail !== '')
                <li><a href="mailto:{{ $contactEmail }}" class="inline-flex items-center gap-2 hover:text-accent-500 break-all">
                  <x-store.icon name="mail" class="w-4 h-4 text-fg-muted shrink-0" />{{ $contactEmail }}</a></li>
              @endif
              @if($contactAddress !== '')
                <li class="flex items-start gap-2">
                  <x-store.icon name="map-pin" class="w-4 h-4 text-fg-muted shrink-0 mt-0.5" /><span>{{ $contactAddress }}</span></li>
              @endif
            </ul>
          </div>
        @endif
      </div>

      {{-- Trust strip --}}
      <div class="mt-12 grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div class="store-trust">
          <span class="store-trust-icon"><x-store.icon name="shield-check" class="w-5 h-5" /></span>
          <span class="text-sm font-semibold">{{ __('messages.SecurePayment') }}</span>
        </div>
        <div class="store-trust">
          <span class="store-trust-icon"><x-store.icon name="truck" class="w-5 h-5" /></span>
          <span class="text-sm font-semibold">{{ __('messages.FastShipping') }}</span>
        </div>
      </div>

      {{-- Bottom bar --}}
      <div class="mt-8 pt-6 border-t border-line-subtle flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-fg-muted">
        @include('partials.brand-credit')
        <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
          @if($s->cookie_consent_enabled ?? true)
            <button type="button" class="hover:text-fg-primary transition-colors" onclick="window.openCookieSettings && window.openCookieSettings()">{{ __('messages.CookieSettings') }}</button>
          @endif
          <span class="inline-flex items-center gap-1">
            <x-store.icon name="globe" class="w-3.5 h-3.5" />
            @foreach(['ar' => 'العربية', 'en' => 'English'] as $lc => $lcName)
              <a href="{{ \App\Services\StoreUrls::switchLanguageUrl($lc) }}" hreflang="{{ $lc }}" lang="{{ $lc }}"
                 class="px-1 {{ app()->getLocale() === $lc ? 'text-fg-primary font-semibold' : 'hover:text-fg-primary' }}">{{ $lcName }}</a>
            @endforeach
          </span>
        </div>
      </div>
    </div>
  </footer>

  {{-- Mini Cart (Alpine drawer + miniCart renderer) --}}
  <div id="miniCart" x-data="drawer({ side: 'end' })" @keydown.window="onEsc">
    <template x-teleport="body">
      <div x-show="isOpen" x-cloak class="fixed inset-0 z-[60]">
        <div x-show="isOpen" x-transition.opacity class="drawer-backdrop" @click="close"></div>
        <aside x-show="isOpen"
               x-transition:enter="transition ease-smooth duration-base"
               x-transition:enter-start="translate-x-full rtl:-translate-x-full"
               x-transition:enter-end="translate-x-0"
               x-transition:leave="transition ease-smooth duration-fast"
               x-transition:leave-start="translate-x-0"
               x-transition:leave-end="translate-x-full rtl:-translate-x-full"
               class="drawer-panel drawer-end store-sheet"
               role="dialog" aria-modal="true" aria-label="{{ __('messages.YourCart') }}"
               x-data="miniCart()">
          <div class="drawer-header">
            <h2 class="text-lg font-bold flex items-center gap-2">
              {{ __('messages.YourCart') }}
              <span x-show="items.length" x-cloak class="chip chip-accent chip-sm tabular-nums"
                    x-text="items.reduce((a, i) => a + (Number(i.qty) || 0), 0)"></span>
            </h2>
            <button type="button" class="btn btn-ghost btn-icon" @click="close" aria-label="{{ __('messages.Close') }}">
              <x-store.icon name="x" class="w-5 h-5" />
            </button>
          </div>

          <div class="drawer-body">
            <template x-if="!items.length">
              <div class="empty-state">
                <div class="empty-icon"><x-store.icon name="bag" class="w-6 h-6" /></div>
                <h3>{{ __('messages.YourCartEmpty') }}</h3>
                <a href="{{ route('store.shop') }}" class="btn btn-primary mt-2">
                  {{ __('messages.StartShopping') }}
                  <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
                </a>
              </div>
            </template>

            <div id="mc-list" class="space-y-3">
              <template x-for="it in items" :key="it.id">
                <div class="store-cart-line" :data-id="it.id">
                  <img :src="it.image || '{{ asset('images/products/no-image.png') }}'" :alt="it.name"
                       class="w-20 h-20 rounded-xl object-cover bg-bg-muted shrink-0" loading="lazy" decoding="async">
                  <div class="flex-1 min-w-0 flex flex-col">
                    <div class="flex items-start gap-2">
                      <div class="flex-1 min-w-0">
                        <div class="text-sm font-semibold leading-snug line-clamp-2" x-text="it.name"></div>
                        <div class="text-xs text-fg-muted tabular-nums mt-0.5" x-text="hidePrices ? '' : money(it.price)"></div>
                      </div>
                      <button type="button" class="w-8 h-8 -mt-1 -me-1 inline-flex items-center justify-center rounded-full text-fg-muted hover:text-danger hover:bg-danger/10 transition-colors"
                              @click="remove(it)" aria-label="{{ __('messages.Remove') }}">
                        <x-store.icon name="trash" class="w-4 h-4" />
                      </button>
                    </div>
                    <div class="flex items-center justify-between gap-2 mt-auto pt-2">
                      <div class="qty-stepper store-qty-pill">
                        <button type="button" @click="dec(it)" aria-label="-"><x-store.icon name="minus" class="w-3 h-3" /></button>
                        <input type="number" class="text-center" :value="it.qty" min="1"
                               :max="maxFor(it)"
                               @change="setQty(it, $event.target.value)">
                        <button type="button" @click="inc(it)" aria-label="+"><x-store.icon name="plus" class="w-3 h-3" /></button>
                      </div>
                      <span class="text-sm font-bold tabular-nums" x-text="lineTotal(it)"></span>
                    </div>
                  </div>
                </div>
              </template>
            </div>
          </div>

          <div class="drawer-footer" x-show="items.length">
            <div class="flex justify-between text-sm text-fg-secondary">
              <span>{{ __('messages.Subtotal') }}</span>
              <strong id="mc-subtotal" class="font-semibold tabular-nums text-fg-primary" x-text="money(subtotal)">$0.00</strong>
            </div>
            <div class="flex justify-between items-baseline mt-2">
              <span class="font-bold">{{ __('messages.GrandTotal') }}</span>
              <strong id="mc-grand" class="text-xl font-extrabold tabular-nums text-fg-primary" x-text="money(grand)">$0.00</strong>
            </div>
            <button id="mc-checkout" type="button" class="btn btn-primary btn-lg btn-block mt-4"
                    @click="checkout('{{ route('checkout') }}')">
              {{ __('messages.Checkout') }}
              <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
            </button>
            <div class="flex items-center justify-between mt-3 text-sm">
              <button type="button" class="font-semibold text-fg-secondary hover:text-fg-primary" @click="close">{{ __('messages.ContinueShopping') }}</button>
              <button id="mc-clear" type="button" class="font-medium text-fg-muted hover:text-danger" @click="clear">{{ __('messages.Clear') }}</button>
            </div>
          </div>
        </aside>
      </div>
    </template>
  </div>

  {{-- Auth dialog (Alpine). Guests only: every opener checks window.__LOGGED_IN__ first. --}}
  @unless($client)
  <div id="authModal" x-data="dialog()" @keydown.window="onEsc">
    <template x-teleport="body">
      <div x-show="isOpen" x-cloak class="fixed inset-0 z-[70] overflow-y-auto overscroll-contain">
        <div x-show="isOpen" x-transition.opacity class="fixed inset-0 bg-black/60 backdrop-blur-sm" @click="close"></div>
        <div class="relative min-h-full flex items-center justify-center p-4">
        <div x-show="isOpen"
             x-transition:enter="transition ease-smooth duration-base"
             x-transition:enter-start="opacity-0 translate-y-6 scale-95"
             x-transition:enter-end="opacity-100 translate-y-0 scale-100"
             class="auth-panel" x-ref="panel" role="dialog" aria-modal="true"
             x-data="tabs('login')">

          {{-- Close button floating --}}
          <button type="button"
                  class="auth-close"
                  @click="close"
                  aria-label="{{ __('messages.Close') }}">
            <x-store.icon name="x" class="w-5 h-5" />
          </button>

          {{-- Hero strip --}}
          <div class="auth-hero">
            <div class="auth-hero-badge">
              <x-store.icon name="user" class="w-6 h-6" />
            </div>
            <h3 class="auth-hero-title" x-text="is('login')
              ? @js(__('messages.WelcomeBack'))
              : @js(__('messages.JoinUs'))"></h3>
            <p class="auth-hero-sub" x-text="is('login')
              ? @js(__('messages.SignInContinueCheckout'))
              : @js(__('messages.CreateStoreAccountFaster'))"></p>
          </div>

          {{-- Tabs --}}
          @if($modalRegEnabled)
            <div class="auth-tabs" role="tablist">
              <button type="button" class="auth-tab" :class="is('login') && 'is-active'"
                      role="tab" :aria-selected="is('login')" @click="set('login')">
                <x-store.icon name="log-in" class="w-4 h-4" />
                <span>{{ __('messages.SignIn') }}</span>
              </button>
              <button type="button" class="auth-tab" :class="is('register') && 'is-active'"
                      role="tab" :aria-selected="is('register')" @click="set('register')">
                <x-store.icon name="user-plus" class="w-4 h-4" />
                <span>{{ __('messages.Register') }}</span>
              </button>
              <span class="auth-tab-indicator" :class="is('register') && 'right'"></span>
            </div>
          @endif

          {{-- Login --}}
          <div x-show="is('login')" class="auth-body">
            <form method="POST" action="{{ route('store.login') }}" class="space-y-4">
              @csrf
              <input type="hidden" name="redirect" value="{{ route('checkout') }}">

              <div class="auth-field">
                <label class="auth-label">{{ __('messages.Email') }}</label>
                <div class="auth-input-wrap">
                  <x-store.icon name="mail" class="auth-input-icon w-4 h-4" />
                  <input type="email" name="email" class="auth-input" required
                         autocomplete="email" placeholder="you@example.com">
                </div>
              </div>

              <div class="auth-field" x-data="{ show: false }">
                <label class="auth-label">{{ __('messages.Password') }}</label>
                <div class="auth-input-wrap">
                  <x-store.icon name="lock" class="auth-input-icon w-4 h-4" />
                  <input :type="show ? 'text' : 'password'" name="password" class="auth-input auth-input-pw"
                         required autocomplete="current-password" placeholder="••••••••">
                  <button type="button" class="auth-eye" @click="show = !show"
                          :aria-label="show ? 'Hide password' : 'Show password'" tabindex="-1">
                    <x-store.icon name="eye" class="w-4 h-4" x-show="!show" />
                    <x-store.icon name="eye-off" class="w-4 h-4" x-show="show" x-cloak />
                  </button>
                </div>
              </div>

              <div class="flex items-center justify-between text-sm">
                <label class="flex items-center gap-2 cursor-pointer select-none">
                  <input class="checkbox" type="checkbox" name="remember">
                  <span class="text-fg-secondary">{{ __('messages.RememberMe') }}</span>
                </label>
                <a href="{{ route('store.password.request') }}" class="font-semibold text-accent-500 hover:text-accent-600">{{ __('messages.ForgotPassword') }}</a>
              </div>

              <button type="submit" class="btn btn-primary btn-block btn-lg auth-submit">
                <x-store.icon name="log-in" class="w-5 h-5" />
                <span>{{ __('messages.SignIn') }}</span>
              </button>
            </form>
          </div>

          {{-- Register --}}
          @if($modalRegEnabled)
            <div x-show="is('register')" x-cloak class="auth-body">
              <form method="POST" action="{{ route('store.register') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="redirect" value="{{ route('checkout') }}">

                <div class="auth-field">
                  <label class="auth-label">{{ __('messages.FullName') }}</label>
                  <div class="auth-input-wrap">
                    <x-store.icon name="user" class="auth-input-icon w-4 h-4" />
                    <input type="text" name="name" class="auth-input" required autocomplete="name">
                  </div>
                </div>

                <div class="auth-field">
                  <label class="auth-label">{{ __('messages.Email') }}</label>
                  <div class="auth-input-wrap">
                    <x-store.icon name="mail" class="auth-input-icon w-4 h-4" />
                    <input type="email" name="email" class="auth-input" required autocomplete="email">
                  </div>
                </div>

                <div class="grid md:grid-cols-2 gap-3">
                  <div class="auth-field">
                    <label class="auth-label">{{ __('messages.Phone') }}</label>
                    <div class="auth-input-wrap">
                      <x-store.icon name="phone" class="auth-input-icon w-4 h-4" />
                      <input type="tel" name="phone" class="auth-input" required autocomplete="tel">
                    </div>
                  </div>
                  <div class="auth-field">
                    <label class="auth-label">{{ __('messages.Address') }}</label>
                    <div class="auth-input-wrap">
                      <x-store.icon name="map-pin" class="auth-input-icon w-4 h-4" />
                      <input type="text" name="address" class="auth-input" required autocomplete="street-address">
                    </div>
                  </div>
                </div>

                @if($modalInviteRequired)
                  <div class="auth-field">
                    <label class="auth-label">{{ __('messages.InviteCode') }}</label>
                    <div class="auth-input-wrap">
                      <x-store.icon name="ticket" class="auth-input-icon w-4 h-4" />
                      <input type="text" name="invite_code" class="auth-input" required
                             placeholder="{{ __('messages.EnterInviteCode') }}">
                    </div>
                    <div class="text-xs text-fg-muted mt-1">{{ __('messages.InviteCodeRequired') }}</div>
                  </div>
                @endif

                <div class="grid md:grid-cols-2 gap-3">
                  <div class="auth-field" x-data="{ show: false }">
                    <label class="auth-label">{{ __('messages.Password') }}</label>
                    <div class="auth-input-wrap">
                      <x-store.icon name="lock" class="auth-input-icon w-4 h-4" />
                      <input :type="show ? 'text' : 'password'" name="password"
                             class="auth-input auth-input-pw" required autocomplete="new-password">
                      <button type="button" class="auth-eye" @click="show = !show" tabindex="-1"
                              :aria-label="show ? 'Hide password' : 'Show password'">
                        <x-store.icon name="eye" class="w-4 h-4" x-show="!show" />
                    <x-store.icon name="eye-off" class="w-4 h-4" x-show="show" x-cloak />
                      </button>
                    </div>
                  </div>
                  <div class="auth-field">
                    <label class="auth-label">{{ __('messages.ConfirmPassword') }}</label>
                    <div class="auth-input-wrap">
                      <x-store.icon name="lock" class="auth-input-icon w-4 h-4" />
                      <input type="password" name="password_confirmation" class="auth-input" required
                             autocomplete="new-password">
                    </div>
                  </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg auth-submit">
                  <x-store.icon name="user-plus" class="w-5 h-5" />
                  <span>{{ __('messages.CreateAccount') }}</span>
                </button>
              </form>
            </div>
          @endif

          {{-- Phase 4 – W2-C: guest checkout (COD) when the store allows it --}}
          @if(($s->guest_checkout_enabled ?? false) && ! $client)
            <div class="px-6 pb-5">
              <div class="auth-or" aria-hidden="true"></div>
              <a href="{{ route('store.checkout.guest') }}" class="btn btn-secondary btn-block">
                <x-store.icon name="bag" class="w-4 h-4" />{{ __('storefront.guest_continue') }}
              </a>
              <p class="text-xs text-fg-muted text-center mt-2">{{ __('storefront.guest_continue_hint') }}</p>
            </div>
          @endif

          <div class="auth-foot">
            <span class="inline-flex items-center gap-1.5 text-xs text-fg-muted">
              <x-store.icon name="shield-check" class="w-3.5 h-3.5 text-success" />
              {{ __('messages.SecurePayment') }}
            </span>
          </div>
        </div>
        </div>
      </div>
    </template>
  </div>
  @endunless

  {{-- Stock toast --}}
  <div id="store-stock-toast" class="hidden store-toast" role="alert"></div>

  {{-- Phase 4 – W2-C: WhatsApp click-to-chat (store setting "WhatsApp number") --}}
  @php $waChatUrl = app(\App\Services\StoreWhatsApp::class)->chatUrl($s, $waProduct['name'] ?? null, $waProduct['url'] ?? null); @endphp
  @if($waChatUrl)
    <a href="{{ $waChatUrl }}" class="store-wa-float" id="store-wa-float" target="_blank" rel="noopener" aria-label="{{ __('storefront.wa_button') }}" title="{{ __('storefront.wa_button') }}">
      <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48 0 1.46 1.07 2.88 1.22 3.08.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.7.63.71.23 1.36.2 1.87.12.57-.09 1.76-.72 2-1.41.25-.7.25-1.29.17-1.41-.07-.13-.27-.2-.57-.35M12.05 21.5h-.01a9.4 9.4 0 0 1-4.8-1.31l-.34-.2-3.57.93.95-3.48-.22-.36a9.4 9.4 0 0 1-1.44-5.02c0-5.2 4.24-9.43 9.44-9.43 2.52 0 4.89.98 6.67 2.77a9.37 9.37 0 0 1 2.76 6.67c0 5.2-4.23 9.43-9.44 9.43m8.03-17.46A11.27 11.27 0 0 0 12.05.72C5.8.72.7 5.8.7 12.07c0 2 .52 3.95 1.52 5.67L.6 23.28l5.68-1.49a11.33 11.33 0 0 0 5.77 1.47h.01c6.26 0 11.35-5.09 11.35-11.35 0-3.03-1.18-5.88-3.33-8.02"/></svg>
    </a>
  @endif

  {{-- Storefront bundle (Alpine + theme + cart + UI components) --}}
  <script src="{{ $jsStore }}" defer></script>

  @if($s->cookie_consent_enabled ?? true)
    @include('store.partials.cookie-consent')
  @endif

  @include('store.partials.popups')
  @include('store.partials.quote-request')

  {!! $s->custom_js ?? '' !!}
</body>
</html>
