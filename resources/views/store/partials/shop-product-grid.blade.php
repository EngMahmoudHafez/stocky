@php
  $currency   = $currency ?? ($s->currency_code ?? '$');
  $hasFilters = filled($q ?? null) || filled($cat ?? null) || filled($collection ?? null) || filled($min ?? null) || filled($max ?? null);
  $chipCls    = 'inline-flex items-center gap-1.5 h-8 ps-3 pe-2 rounded-full text-xs font-semibold bg-bg-surface border border-line-subtle text-fg-secondary hover:border-accent-500 hover:text-accent-500 dark:hover:text-fg-primary transition-colors';
  $chipX      = 'inline-flex items-center justify-center w-4 h-4 rounded-full bg-bg-muted';
@endphp

{{-- Applied filter chips --}}
@if($hasFilters)
  <div class="flex flex-wrap items-center gap-2 mb-6">
    @if(filled($q))
      <a href="{{ route('store.shop', request()->except('q','page')) }}" class="{{ $chipCls }}">
        <x-store.icon name="search" class="w-3.5 h-3.5 opacity-70" /> "{{ $q }}"
        <span class="{{ $chipX }}"><x-store.icon name="x" class="w-3 h-3" /></span>
      </a>
    @endif
    @if(filled($cat))
      @php $catName = optional($categories->firstWhere('id', $cat))->name ?? $cat; @endphp
      <a href="{{ route('store.shop', request()->except('category','page')) }}" class="{{ $chipCls }}">
        <x-store.icon name="tag" class="w-3.5 h-3.5 opacity-70" /> {{ $catName }}
        <span class="{{ $chipX }}"><x-store.icon name="x" class="w-3 h-3" /></span>
      </a>
    @endif
    @if(filled($collection))
      @php
        $coObj  = $collections->first(fn($c) => (string)$c->slug === (string)$collection || (string)$c->id === (string)$collection);
        $coName = $coObj->title ?? $collection;
      @endphp
      <a href="{{ route('store.shop', request()->except('collection','page')) }}" class="{{ $chipCls }}">
        <x-store.icon name="package" class="w-3.5 h-3.5 opacity-70" /> {{ $coName }}
        <span class="{{ $chipX }}"><x-store.icon name="x" class="w-3 h-3" /></span>
      </a>
    @endif
    @if(filled($min))
      <a href="{{ route('store.shop', request()->except('min','page')) }}" class="{{ $chipCls }}">
        {{ __('messages.Min') }}: <span class="tabular-nums">{{ $currency }}{{ number_format((float)$min, \App\utils\helpers::price_decimals()) }}</span>
        <span class="{{ $chipX }}"><x-store.icon name="x" class="w-3 h-3" /></span>
      </a>
    @endif
    @if(filled($max))
      <a href="{{ route('store.shop', request()->except('max','page')) }}" class="{{ $chipCls }}">
        {{ __('messages.Max') }}: <span class="tabular-nums">{{ $currency }}{{ number_format((float)$max, \App\utils\helpers::price_decimals(), '.', ',') }}</span>
        <span class="{{ $chipX }}"><x-store.icon name="x" class="w-3 h-3" /></span>
      </a>
    @endif
    <a href="{{ route('store.shop') }}" class="inline-flex items-center gap-1 h-8 px-2 text-xs font-semibold text-danger hover:underline underline-offset-4">
      <x-store.icon name="x" class="w-3.5 h-3.5" /> {{ __('messages.ResetAll') }}
    </a>
  </div>
@endif

@if($products->count())
  <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
    @foreach($products as $p)
      @include('store.partials.product-card', ['p' => $p, 'currency' => $currency, 'eager' => $loop->index < 4])
    @endforeach
  </div>

  @php $products->appends(request()->except('page')); @endphp
  @if ($products->hasPages())
    @php
      $pgBase     = 'inline-flex items-center justify-center min-w-10 h-10 px-3 rounded-full text-sm font-semibold tabular-nums transition-colors select-none';
      $pgIdle     = $pgBase.' bg-bg-surface border border-line-subtle text-fg-secondary hover:border-line-strong hover:text-fg-primary';
      $pgActive   = $pgBase.' bg-accent-500 border border-accent-500 text-white shadow-sm';
      $pgDisabled = $pgBase.' border border-line-subtle text-fg-muted opacity-40 pointer-events-none';
    @endphp
    <div class="mt-12 pt-8 border-t border-line-subtle flex flex-col items-center gap-4">
      <nav aria-label="Product pagination">
        <ul class="flex flex-wrap items-center justify-center gap-1.5">
          @if ($products->onFirstPage())
            <li><span class="{{ $pgDisabled }}" aria-disabled="true" aria-label="{{ __('messages.Previous') }}"><x-store.icon name="chevron-left" class="w-4 h-4 rtl:rotate-180" /></span></li>
          @else
            <li><a class="{{ $pgIdle }}" rel="prev" href="{{ $products->previousPageUrl() }}" aria-label="{{ __('messages.Previous') }}"><x-store.icon name="chevron-left" class="w-4 h-4 rtl:rotate-180" /></a></li>
          @endif
          @php
            $current = $products->currentPage();
            $last    = $products->lastPage();
            $window  = 1;
            $pages   = collect([1, $last])->merge(range(max(1, $current - $window), min($last, $current + $window)))->unique()->sort()->values();
            $prev = null;
          @endphp
          @foreach ($pages as $page)
            @if(!is_null($prev) && $page - $prev > 1)
              <li><span class="inline-flex items-center justify-center w-8 h-10 text-fg-muted">…</span></li>
            @endif
            @if ($page == $current)
              <li><span class="{{ $pgActive }}" aria-current="page">{{ $page }}</span></li>
            @else
              <li><a class="{{ $pgIdle }}" href="{{ $products->url($page) }}">{{ $page }}</a></li>
            @endif
            @php $prev = $page; @endphp
          @endforeach
          @if ($products->hasMorePages())
            <li><a class="{{ $pgIdle }}" rel="next" href="{{ $products->nextPageUrl() }}" aria-label="{{ __('messages.Next') }}"><x-store.icon name="chevron-right" class="w-4 h-4 rtl:rotate-180" /></a></li>
          @else
            <li><span class="{{ $pgDisabled }}" aria-disabled="true" aria-label="{{ __('messages.Next') }}"><x-store.icon name="chevron-right" class="w-4 h-4 rtl:rotate-180" /></span></li>
          @endif
        </ul>
      </nav>
      @if($products->total() > 0)
        <div class="text-xs text-fg-muted">
          {{ __('messages.Showing') }}
          <strong class="text-fg-secondary tabular-nums">{{ $products->firstItem() }}</strong>–<strong class="text-fg-secondary tabular-nums">{{ $products->lastItem() }}</strong>
          {{ __('messages.of') }} <strong class="text-fg-secondary tabular-nums">{{ $products->total() }}</strong> {{ __('messages.productsLower') }}
        </div>
      @endif
    </div>
  @endif
@else
  <div class="rounded-3xl border border-line-subtle bg-bg-surface px-6 py-16 sm:py-20 text-center">
    <div class="mx-auto mb-5 w-16 h-16 rounded-full bg-accent-500/10 text-accent-500 dark:bg-accent-500/30 dark:text-fg-primary inline-flex items-center justify-center">
      <x-store.icon name="search" class="w-7 h-7" />
    </div>
    <h3 class="text-xl font-extrabold tracking-tight text-fg-primary">{{ __('messages.NoProductsFound') }}</h3>
    <p class="mt-2 text-sm text-fg-muted max-w-sm mx-auto">{{ __('messages.TryAdjustingFiltersOrBrowseAll') }}</p>
    <div class="mt-6 flex flex-wrap items-center justify-center gap-2">
      <a href="{{ route('store.shop') }}" class="btn btn-primary">
        <x-store.icon name="refresh" class="w-4 h-4" />{{ __('messages.ClearFilters') }}
      </a>
      <a href="{{ route('store.index') }}" class="btn btn-secondary">{{ __('messages.Home') }}</a>
    </div>
  </div>
@endif
