@extends('layouts.store')

@section('content')
@php
  $currency   = $s->currency_code ?? '$';
  $total      = $products->total();
  $hasFilters = $catalogFilters || filled($q ?? null) || filled($cat ?? null) || filled($collection ?? null) || filled($min ?? null) || filled($max ?? null);
  $pageTitle  = filled($cat ?? null) ? (optional($categories->firstWhere('id', $cat))->name ?? __('messages.Shop')) : __('messages.Shop');
@endphp

{{-- ===== Page header ===== --}}
<section class="pt-6 lg:pt-8">
  <div class="container">
    <div class="relative overflow-hidden rounded-3xl border border-line-subtle px-6 py-7 sm:px-8 lg:px-10 lg:py-9"
         style="background:
           radial-gradient(520px 260px at 0% 0%, rgb(var(--color-accent-500) / .12) 0%, transparent 60%),
           radial-gradient(420px 220px at 100% 100%, rgb(var(--color-accent-500) / .07) 0%, transparent 60%),
           rgb(var(--color-bg-surface));">
      <nav class="crumbs text-xs mb-3" aria-label="breadcrumb">
        <a href="{{ route('store.index') }}">{{ __('messages.Home') }}</a>
        <x-store.icon name="chevron-right" class="sep w-3.5 h-3.5 rtl:rotate-180" />
        @if($pageTitle !== __('messages.Shop'))
          <a href="{{ route('store.shop') }}">{{ __('messages.Shop') }}</a>
          <x-store.icon name="chevron-right" class="sep w-3.5 h-3.5 rtl:rotate-180" />
        @endif
        <span class="text-fg-primary font-medium truncate">{{ $pageTitle }}</span>
      </nav>

      <div class="flex items-end justify-between flex-wrap gap-5">
        <div class="min-w-0">
          <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-fg-primary leading-tight">{{ $pageTitle }}</h1>
          <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-fg-secondary">
            <span class="inline-flex items-center gap-1.5">
              <x-store.icon name="package" class="w-4 h-4 text-fg-muted" />
              {{ trans_choice('messages.products', $total, ['count' => $total]) }}
            </span>
            @if($hasFilters)
              <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-accent-500/10 text-accent-500 dark:bg-accent-500/30 dark:text-fg-primary text-xs font-semibold">
                <span class="w-1.5 h-1.5 rounded-full bg-accent-500 dark:bg-fg-primary"></span>{{ __('messages.FiltersApplied') }}
              </span>
            @endif
          </div>
        </div>

        <form method="get" action="{{ route('store.shop') }}" class="flex items-center gap-2 w-full sm:w-auto">
          @foreach(request()->except(['sort','page']) as $k => $v)
            @if(is_array($v))
              @foreach($v as $vv)<input type="hidden" name="{{ $k }}[]" value="{{ $vv }}">@endforeach
            @else
              <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
          @endforeach

          <button class="btn btn-secondary shrink-0 lg:hidden" type="button"
                  @click="window.StoreUI.open('filtersDrawer')">
            <x-store.icon name="sliders" class="w-4 h-4" />{{ __('messages.Filters') }}
          </button>

          <label class="flex items-center gap-2 flex-1 min-w-0 sm:flex-none">
            <span class="hidden sm:inline text-sm text-fg-muted whitespace-nowrap">{{ __('messages.Sort') }}</span>
            <select name="sort" class="select w-full sm:w-auto sm:min-w-[10rem] rounded-full font-medium"
                    aria-label="{{ __('messages.Sort') }}" onchange="this.form.submit()">
              <option value="latest" @selected(($sort ?? 'latest') === 'latest')>{{ __('messages.Latest') }}</option>
              <option value="price_asc" @selected($sort === 'price_asc')>{{ __('messages.PriceUp') }}</option>
              <option value="price_desc" @selected($sort === 'price_desc')>{{ __('messages.PriceDown') }}</option>
            </select>
          </label>
          <noscript>
            <button class="btn btn-primary" type="submit">
              <x-store.icon name="refresh" class="w-4 h-4" />{{ __('messages.Update') }}
            </button>
          </noscript>
        </form>
      </div>
    </div>
  </div>
</section>

<div class="container py-8 lg:py-10">
  <div class="grid lg:grid-cols-[272px_1fr] gap-8 lg:gap-10">
    {{-- ===== Sidebar filters (desktop) ===== --}}
    <aside class="hidden lg:block self-start">
      @include('store.partials.filters-card', [
        'q' => $q, 'cat' => $cat, 'collection' => $collection,
        'min' => $min, 'max' => $max, 'sort' => $sort,
        'categories' => $categories, 'collections' => $collections
      ])
    </aside>

    {{-- ===== Main content ===== --}}
    <main class="min-w-0">
      @include('store.partials.shop-product-grid', [
        's' => $s,
        'products' => $products,
        'categories' => $categories,
        'collections' => $collections,
        'q' => $q,
        'cat' => $cat,
        'collection' => $collection,
        'min' => $min,
        'max' => $max,
        'sort' => $sort,
        'currency' => $currency,
      ])
    </main>
  </div>
</div>

{{-- ===== Drawer Filters (mobile) ===== --}}
<div x-data="drawer()" x-cloak id="filtersDrawer">
  <div x-show="isOpen" class="drawer-backdrop"
       x-transition.opacity
       @click="close()"></div>

  <aside class="drawer-panel drawer-end"
         x-show="isOpen"
         x-transition:enter="transition-transform duration-300"
         x-transition:enter-start="translate-x-full rtl:-translate-x-full"
         x-transition:enter-end="translate-x-0"
         x-transition:leave="transition-transform duration-200"
         x-transition:leave-start="translate-x-0"
         x-transition:leave-end="translate-x-full rtl:-translate-x-full"
         role="dialog" aria-modal="true" aria-label="{{ __('messages.Filters') }}">
    <div class="drawer-header px-5 py-4 bg-bg-surface">
      <h5 class="m-0 inline-flex items-center gap-2 text-base font-extrabold text-fg-primary">
        <x-store.icon name="sliders" class="w-4 h-4 text-accent-500 dark:text-fg-secondary" />{{ __('messages.Filters') }}
      </h5>
      <button type="button" class="btn btn-ghost btn-icon btn-sm" @click="close()" aria-label="{{ __('messages.Close') }}">
        <x-store.icon name="x" class="w-5 h-5" />
      </button>
    </div>
    <div class="drawer-body p-5">
      @include('store.partials.filters-card', [
        'q' => $q, 'cat' => $cat, 'collection' => $collection,
        'min' => $min, 'max' => $max, 'sort' => $sort,
        'categories' => $categories, 'collections' => $collections,
        'isDrawer' => true
      ])
    </div>
  </aside>
</div>

@include('store.partials.shop-modals-scripts', ['currency' => $currency])
@endsection
