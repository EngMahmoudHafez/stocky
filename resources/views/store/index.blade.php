@extends('layouts.store')

@section('content')

@php
  /** @var \App\Models\StoreSetting $s */
  $currency = $s->currency_code ?? '$';
  $nlBtn    = __('messages.Subscribe');
  /** @var \Illuminate\Support\Collection $banners */
  $byPos = collect($banners ?? [])->groupBy('position');
  $printedCenter = false;

  $renderBanners = function($list, $wrapClass = 'block rounded-lg overflow-hidden shadow-sm hover:shadow-md transition-shadow') {
      foreach ($list ?? collect() as $b) {
          $src  = $b->image_url ?? ($b->image ? asset($b->image) : asset('images/brands/no-image.png'));
          $href = $b->link ?: route('store.shop');
          // Intrinsic size reserves the banner's space before it loads (no layout shift).
          $file = public_path(ltrim((string) ($b->image ?: 'images/brands/no-image.png'), '/'));
          $size = is_file($file) ? @getimagesize($file) : false;
          [$w, $h] = $size ? [$size[0], $size[1]] : [1200, 400];
          echo '<a href="'.e($href).'" class="'.e($wrapClass).'"><img src="'.e($src).'" width="'.(int) $w.'" height="'.(int) $h.'" decoding="async" class="w-full h-auto object-cover" alt="'.e($b->title ?? __('messages.Banner')).'"></a>';
      }
  };
@endphp

{{-- ===== TOP ===== --}}
@if(($byPos['top_left'] ?? collect())->count() || ($byPos['top_right'] ?? collect())->count())
  <section class="py-6">
    <div class="container">
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div>{!! $renderBanners($byPos['top_left'] ?? collect()) !!}</div>
        <div>{!! $renderBanners($byPos['top_right'] ?? collect()) !!}</div>
      </div>
    </div>
  </section>
@endif

@forelse($blocks ?? [] as $block)
  @switch($block['type'])

    @case('hero')
      @php
        $heroImg = $block['image'] ?? $s->hero_image_path;
        // No external placeholder: without a hero image the text panel spans the full width.
        $heroUrl = null;
        if (!empty($heroImg) && is_string($heroImg) && !\Illuminate\Support\Str::startsWith($heroImg, ['http://', 'https://']) && file_exists(public_path($heroImg))) {
            $heroUrl = asset($heroImg);
        } elseif (!empty($heroImg) && is_string($heroImg) && \Illuminate\Support\Str::startsWith($heroImg, ['https://'])) {
            $heroUrl = $heroImg;
        } elseif (file_exists(public_path('store_files/hero_image.jpg'))) {
            $heroUrl = asset('store_files/hero_image.jpg');
        }
        $heroCats = ($categories ?? collect())->take(6);
      @endphp
      <section class="pt-6 lg:pt-8 pb-4">
        <div class="container">
          <div class="relative overflow-hidden rounded-3xl border border-line-subtle"
               style="background:
                 radial-gradient(700px 380px at 0% 0%, rgb(var(--color-accent-500) / .16) 0%, transparent 60%),
                 radial-gradient(600px 320px at 100% 100%, rgb(var(--color-accent-500) / .10) 0%, transparent 60%),
                 rgb(var(--color-bg-surface));">
            <div class="grid {{ $heroUrl ? 'lg:grid-cols-2' : '' }} gap-8 lg:gap-6 items-center p-7 sm:p-10 lg:p-14">
              <div class="{{ $heroUrl ? '' : 'max-w-2xl' }}">
                <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-accent-500/10 text-accent-500 text-xs font-bold">
                  <span class="w-1.5 h-1.5 rounded-full bg-accent-500"></span>{{ $s->store_name ?? __('messages.Shop') }}
                </span>
                <h1 class="mt-5 mb-4 text-4xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight leading-[1.15] text-fg-primary">
                  {{ $block['title'] ?? $s->hero_title }}
                </h1>
                <p class="text-base lg:text-lg leading-8 text-fg-secondary mb-8 max-w-xl">
                  {{ $block['subtitle'] ?? $s->hero_subtitle }}
                </p>
                <div class="flex flex-wrap items-center gap-3">
                  <a href="{{ route('store.shop') }}" class="btn btn-primary btn-lg">
                    {{ __('messages.ShopNow') }}
                    <x-store.icon name="arrow-right" class="w-5 h-5 rtl:rotate-180" />
                  </a>
                  @if($heroCats->count())
                    <a href="#home-categories" class="btn btn-secondary btn-lg">{{ __('messages.Categories') }}</a>
                  @endif
                </div>
              </div>
              @if($heroUrl)
                <div class="relative">
                  <div class="rounded-2xl overflow-hidden shadow-lg bg-bg-muted">
                    <img class="w-full h-auto object-cover max-h-[460px]" src="{{ $heroUrl }}" alt="{{ $s->store_name ?? __('messages.Store') }}" fetchpriority="high" decoding="async">
                  </div>
                </div>
              @endif
            </div>
          </div>

          @if($heroCats->count())
            <div id="home-categories" class="scroll-mt-28 mt-6 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
              @foreach($heroCats as $cat)
                <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($cat)) }}"
                   class="group flex items-center justify-between gap-2 h-16 px-5 rounded-2xl bg-bg-surface border border-line-subtle hover:border-accent-500 hover:shadow-md transition-all">
                  <span class="font-bold text-fg-primary truncate">{{ $cat->name }}</span>
                  <span class="shrink-0 w-8 h-8 rounded-full bg-bg-muted group-hover:bg-accent-500 group-hover:text-white inline-flex items-center justify-center transition-colors">
                    <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
                  </span>
                </a>
              @endforeach
            </div>
          @endif
        </div>
      </section>

      {{-- ===== CENTER ===== --}}
      @if(!$printedCenter && ( ($byPos['center_left'] ?? collect())->count() || ($byPos['center_right'] ?? collect())->count() ))
        <section class="py-6">
          <div class="container">
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div>{!! $renderBanners($byPos['center_left'] ?? collect()) !!}</div>
              <div>{!! $renderBanners($byPos['center_right'] ?? collect()) !!}</div>
            </div>
          </div>
        </section>
        @php $printedCenter = true; @endphp
      @endif
      @break

    @case('collection')
      @php
        $col   = $block['collection'];
        $prods = $block['products'] ?? collect();
        $title = $block['title'] ?? ($col->title ?? $col->name ?? __('messages.Collection'));
      @endphp

      @if($prods->count())
      <section class="py-12 lg:py-16">
        <div class="container">
          <div class="flex items-end justify-between gap-3 mb-6 lg:mb-8">
            <div>
              <span class="section-kicker">{{ __('messages.Collection') }}</span>
              <h2 class="section-title mt-1">{{ $title }}</h2>
            </div>
            <a class="btn btn-secondary btn-sm"
               href="{{ route('store.shop', ['collection' => $col->slug]) }}">
              {{ __('messages.ViewAll') }}
              <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
            </a>
          </div>

          <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
            @foreach($prods as $p)
              @include('store.partials.product-card', ['p' => $p, 'currency' => $currency])
            @endforeach
          </div>
        </div>
      </section>
      @endif
      @break

    @case('best_sellers')
    @case('you_may_like')
      @php
        $prods = $block['products'] ?? collect();
        $secTitle = $block['title'] ?? '';
        $kicker = $block['type'] === 'best_sellers'
            ? __('messages.BestSellers')
            : __('messages.YouMayAlsoLike');
      @endphp
      @if($prods->count())
      <section class="py-12 lg:py-16">
        <div class="container">
          <div class="flex items-end justify-between gap-3 mb-6 lg:mb-8">
            <div>
              <span class="section-kicker">{{ $kicker }}</span>
              <h2 class="section-title mt-1">{{ $secTitle }}</h2>
            </div>
          </div>

          <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
            @foreach($prods as $p)
              @include('store.partials.product-card', ['p' => $p, 'currency' => $currency])
            @endforeach
          </div>
        </div>
      </section>
      @endif
      @break

    @case('flash_sale')
      @php
        $prods = $block['products'] ?? collect();
        $fsTitle = $block['title'] ?? __('messages.FlashSale');
        $endsAt = $block['ends_at'] ?? null;
      @endphp
      @if($prods->count())
      <section class="py-12 lg:py-16 my-6" style="background: linear-gradient(135deg, rgb(var(--color-accent-500) / .08), rgb(var(--color-bg-surface)));">
        <div class="container">
          <div class="flex items-end justify-between gap-3 mb-6 lg:mb-8">
            <div>
              <span class="section-kicker inline-flex items-center gap-1"><x-store.icon name="lightning" class="w-4 h-4" />{{ __('messages.FlashSale') }}</span>
              <h2 class="section-title mt-1">{{ $fsTitle }}</h2>
              @if($endsAt)
                <div class="text-sm text-fg-muted mt-1" data-flash-ends="{{ $endsAt }}">
                  {{ __('messages.EndsIn') }} <span class="flash-countdown font-semibold text-accent-500">—</span>
                </div>
              @endif
            </div>
            <a class="btn btn-secondary btn-sm"
               href="{{ route('store.flash_sales') }}">
              {{ __('messages.ViewAll') }}
              <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
            </a>
          </div>

          <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
            @foreach($prods as $p)
              @include('store.partials.product-card', ['p' => $p, 'currency' => $currency])
            @endforeach
          </div>
        </div>
      </section>
      @endif
      @break

    @case('newsletter')
      @php
        $nlTitle       = $s->newsletter_title       ?? __('messages.GetFreshDealsTitle');
        $nlSubtitle    = $s->newsletter_subtitle    ?? __('messages.GetFreshDealsSubtitle');
        $nlPlaceholder = $s->newsletter_placeholder ?? __('messages.NewsletterEmailPlaceholder');
      @endphp
      <section class="py-12 lg:py-16">
        <div class="container">
          <div class="rounded-3xl border border-line-subtle p-8 lg:p-12"
               style="background: linear-gradient(135deg, rgb(var(--color-accent-500) / .06), rgb(var(--color-bg-surface)));">
            <div class="grid lg:grid-cols-5 gap-6 items-center">
              <div class="lg:col-span-2">
                <h3 class="text-2xl font-bold mb-2">{{ $nlTitle }}</h3>
                <p class="text-fg-secondary text-sm">{{ $nlSubtitle }}</p>
              </div>
              <div class="lg:col-span-3">
                <form id="newsletterForm" class="flex flex-col md:flex-row gap-2">
                  @csrf
                  <input name="email" type="email" id="newsletterEmail" class="input flex-1"
                         placeholder="{{ $nlPlaceholder }}" required>
                  <button id="newsletterBtn" class="btn btn-primary btn-lg shrink-0" type="submit">
                    <x-store.icon name="mail" class="w-5 h-5" />{{ $nlBtn }}
                  </button>
                </form>
                <div id="newsletterMsg" class="text-sm mt-2"></div>
              </div>
            </div>
          </div>
        </div>
      </section>
      @break

  @endswitch
@empty

  @if(!$printedCenter && ( ($byPos['center_left'] ?? collect())->count() || ($byPos['center_right'] ?? collect())->count() ))
    <section class="py-6">
      <div class="container">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div>{!! $renderBanners($byPos['center_left'] ?? collect()) !!}</div>
          <div>{!! $renderBanners($byPos['center_right'] ?? collect()) !!}</div>
        </div>
      </div>
    </section>
    @php $printedCenter = true; @endphp
  @endif
@endforelse

@if(!$printedCenter && ( ($byPos['center_left'] ?? collect())->count() || ($byPos['center_right'] ?? collect())->count() ))
  <section class="py-6">
    <div class="container">
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div>{!! $renderBanners($byPos['center_left'] ?? collect()) !!}</div>
        <div>{!! $renderBanners($byPos['center_right'] ?? collect()) !!}</div>
      </div>
    </div>
  </section>
@endif

@if(($byPos['footer_left'] ?? collect())->count() || ($byPos['footer_right'] ?? collect())->count())
  <section class="py-10">
    <div class="container">
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div>{!! $renderBanners($byPos['footer_left'] ?? collect()) !!}</div>
        <div>{!! $renderBanners($byPos['footer_right'] ?? collect()) !!}</div>
      </div>
    </div>
  </section>
@endif

{{-- Quick-view + variant-picker + newsletter logic --}}
@include('store.partials.home-modals-scripts', ['currency' => $currency, 'nlBtn' => $nlBtn])

<script>
(function(){
  function pad(n){ return String(n).padStart(2,'0'); }
  function tick(){
    document.querySelectorAll('[data-flash-ends]').forEach(function(el){
      var ends = new Date(el.getAttribute('data-flash-ends')).getTime();
      var out = el.querySelector('.flash-countdown');
      if (!out || isNaN(ends)) return;
      var diff = Math.max(0, Math.floor((ends - Date.now())/1000));
      var d = Math.floor(diff/86400), h = Math.floor((diff%86400)/3600), m = Math.floor((diff%3600)/60), s = diff%60;
      out.textContent = (d>0 ? d+'d ' : '') + pad(h)+':'+pad(m)+':'+pad(s);
    });
  }
  tick(); setInterval(tick, 1000);
})();
</script>

@endsection
