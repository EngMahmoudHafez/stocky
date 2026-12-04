@extends('layouts.store')

{{-- Phase 4 – W2-C: follow an order with its number + the phone used on it. --}}
@section('content')
@php
  $currency = $s->currency_code ?? '$';
  $dec = \App\utils\helpers::price_decimals();
  $money = fn ($v) => $currency.number_format((float) $v, $dec, '.', ',');
@endphp

<section class="border-b border-line-subtle"
         style="background: linear-gradient(135deg, rgb(var(--color-accent-500) / .04), rgb(var(--color-bg-surface)));">
  <div class="container py-6">
    <span class="section-kicker">{{ __('messages.Order') }}</span>
    <h1 class="section-title mt-1">{{ __('storefront.lookup_title') }}</h1>
  </div>
</section>

<div class="container py-8">
  <div class="max-w-2xl mx-auto space-y-6">
    <form method="POST" action="{{ route('store.order_lookup.find') }}" class="card">
      @csrf
      <div class="card-body space-y-3">
        <p class="text-sm text-fg-muted">{{ __('storefront.lookup_hint') }}</p>
        <div class="grid md:grid-cols-2 gap-3">
          <div>
            <label for="lookup-ref" class="form-label text-xs">{{ __('storefront.order_number') }} *</label>
            <input id="lookup-ref" name="ref" type="text" required maxlength="40" dir="ltr" class="input" value="{{ $oldRef }}" placeholder="SO-20260101-0001" autocomplete="off">
          </div>
          <div>
            <label for="lookup-phone" class="form-label text-xs">{{ __('messages.Phone') }} *</label>
            <input id="lookup-phone" name="phone" type="tel" required maxlength="40" dir="ltr" class="input" value="{{ $oldPhone }}" placeholder="01XXXXXXXXX" autocomplete="tel">
          </div>
        </div>
        @if(! empty($error))
          <div class="text-danger text-sm" role="alert">{{ $error }}</div>
        @endif
        @error('ref')<div class="text-danger text-sm" role="alert">{{ $message }}</div>@enderror
        @error('phone')<div class="text-danger text-sm" role="alert">{{ $message }}</div>@enderror
        <button type="submit" class="btn btn-primary">
          <x-store.icon name="search" class="w-4 h-4" />{{ __('storefront.lookup_button') }}
        </button>
      </div>
    </form>

    @isset($order)
      <div class="card" id="lookup-result">
        <div class="card-body space-y-4">
          <div class="flex items-center justify-between flex-wrap gap-2">
            <div>
              <div class="text-xs text-fg-muted">{{ __('storefront.order_number') }}</div>
              <div class="font-semibold" dir="ltr">{{ $order->ref }}</div>
            </div>
            <span class="chip chip-info" data-status="{{ $order->status }}">{{ __('storefront.status_'.$order->status) }}</span>
          </div>

          @include('store.partials.order-tracking', ['order' => $order])

          <div class="divide-y divide-line-subtle">
            @foreach($order->items as $it)
              <div class="flex justify-between gap-3 py-2 text-sm">
                <span>{{ $it->product->name ?? ('#'.$it->product_id) }}@if($it->productVariant) — {{ $it->productVariant->name }}@endif × {{ (float) $it->qty }}</span>
                <span class="whitespace-nowrap">{{ $money($it->line_total) }}</span>
              </div>
            @endforeach
          </div>
          <div class="space-y-1 text-sm">
            @if((float) $order->discount > 0)
              <div class="flex justify-between text-success"><span>{{ __('messages.Discount') }}</span><span>-{{ $money($order->discount) }}</span></div>
            @endif
            @if((float) $order->shipping_cost > 0)
              <div class="flex justify-between"><span>{{ __('messages.Shipping') }}</span><span>{{ $money($order->shipping_cost) }}</span></div>
            @endif
            <div class="flex justify-between font-bold text-base"><span>{{ __('messages.GrandTotal') }}</span><span>{{ $money($order->total) }}</span></div>
          </div>
        </div>
      </div>
    @endisset
  </div>
</div>
@endsection
