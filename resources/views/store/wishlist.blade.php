@extends('layouts.store')

@section('content')
@php $currency = $s->currency_code ?? '$'; @endphp

<div class="container py-8 lg:py-10">
  <div class="flex items-end justify-between flex-wrap gap-4 mb-6 lg:mb-8">
    <div>
      <span class="section-kicker">{{ __('messages.Account') }}</span>
      <h1 class="section-title mt-1">{{ __('messages.MyWishlist') }}</h1>
      <div class="mt-2">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-bg-muted border border-line-subtle text-xs font-semibold text-fg-secondary">
          <x-store.icon name="heart" class="w-3.5 h-3.5 text-danger" />
          <span class="wishlist-count tabular-nums">{{ $products->count() }}</span> {{ __('messages.items') }}
        </span>
      </div>
    </div>
    <a href="{{ route('store.shop') }}" class="btn btn-secondary btn-sm">
      <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.ContinueShopping') }}
    </a>
  </div>

  @if($products->count())
    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
      @foreach($products as $p)
        @include('store.partials.product-card', ['p' => $p, 'currency' => $currency])
      @endforeach
    </div>
  @else
    <div class="rounded-3xl border border-line-subtle bg-bg-surface px-6 py-16 sm:py-20 text-center">
      <div class="mx-auto mb-5 w-16 h-16 rounded-full bg-danger/10 text-danger inline-flex items-center justify-center">
        <x-store.icon name="heart" class="w-7 h-7" />
      </div>
      <h3 class="text-xl font-extrabold tracking-tight text-fg-primary">{{ __('messages.WishlistEmpty') }}</h3>
      <p class="mt-2 text-sm text-fg-muted max-w-sm mx-auto">{{ __('messages.WishlistEmptyHint') }}</p>
      <div class="mt-6">
        <a href="{{ route('store.shop') }}" class="btn btn-primary">
          <x-store.icon name="bag" class="w-4 h-4" />{{ __('messages.StartShopping') }}
        </a>
      </div>
    </div>
  @endif
</div>

@include('store.partials.shop-modals-scripts', ['currency' => $currency])
@endsection
