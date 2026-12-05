@extends('layouts.store')

{{-- Phase 4 – W2-C: follow an order with its number + the phone used on it. --}}
@section('content')
@php
  $currency = $s->currency_code ?? '$';
  $dec = \App\utils\helpers::price_decimals();
  $money = fn ($v) => $currency.number_format((float) $v, $dec, '.', ',');
@endphp

@php
  $statusChip = fn ($st) => match ($st) {
      'pending' => 'chip chip-warning',
      'confirmed' => 'chip chip-info',
      'shipped' => 'chip chip-info',
      'delivered' => 'chip chip-success',
      'cancelled' => 'chip chip-danger',
      default => 'chip',
  };
@endphp

<div class="container pt-8 pb-16 lg:pt-12 lg:pb-20">
  <div class="max-w-2xl mx-auto space-y-6">
    <div class="text-center">
      <div class="mx-auto mb-5 w-14 h-14 rounded-2xl bg-accent-500/10 text-accent-500 flex items-center justify-center">
        <x-store.icon name="package" class="w-7 h-7" />
      </div>
      <h1 class="section-title">{{ __('storefront.lookup_title') }}</h1>
      <p class="section-subtitle mx-auto">{{ __('storefront.lookup_hint') }}</p>
    </div>

    <form method="POST" action="{{ route('store.order_lookup.find') }}" class="rounded-3xl border border-line-subtle bg-bg-surface shadow-sm p-6 sm:p-8 space-y-4">
      @csrf
      <div class="grid sm:grid-cols-2 gap-4">
        <div>
          <label for="lookup-ref" class="form-label">{{ __('storefront.order_number') }} <span class="text-danger">*</span></label>
          <input id="lookup-ref" name="ref" type="text" required maxlength="40" dir="ltr" class="input" value="{{ $oldRef }}" placeholder="SO-20260101-0001" autocomplete="off">
        </div>
        <div>
          <label for="lookup-phone" class="form-label">{{ __('messages.Phone') }} <span class="text-danger">*</span></label>
          <input id="lookup-phone" name="phone" type="tel" required maxlength="40" dir="ltr" class="input" value="{{ $oldPhone }}" placeholder="01XXXXXXXXX" autocomplete="tel">
        </div>
      </div>
      @if(! empty($error))
        <div class="rounded-xl border border-danger/30 bg-danger/5 px-4 py-3 text-danger text-sm" role="alert">{{ $error }}</div>
      @endif
      @error('ref')<div class="text-danger text-sm" role="alert">{{ $message }}</div>@enderror
      @error('phone')<div class="text-danger text-sm" role="alert">{{ $message }}</div>@enderror
      <button type="submit" class="btn btn-primary btn-lg btn-block">
        <x-store.icon name="search" class="w-4 h-4" />{{ __('storefront.lookup_button') }}
      </button>
    </form>

    @isset($order)
      @php
        $steps = array_values(array_diff(\App\Models\OnlineOrder::STATUSES, ['cancelled']));
        $current = array_search($order->status, $steps, true);
        $itemsTotal = $order->items->sum(fn ($it) => (float) $it->line_total);
      @endphp
      <div class="rounded-3xl border border-line-subtle bg-bg-surface shadow-md overflow-hidden" id="lookup-result">
        <div class="px-6 sm:px-8 pt-6 pb-5 flex items-start justify-between flex-wrap gap-3 border-b border-line-subtle">
          <div>
            <div class="text-xs text-fg-muted">{{ __('storefront.order_number') }}</div>
            <div class="text-xl font-extrabold tracking-tight text-fg-primary tabular-nums" dir="ltr">{{ $order->ref }}</div>
          </div>
          <span class="{{ $statusChip($order->status) }}" data-status="{{ $order->status }}">{{ __('storefront.status_'.$order->status) }}</span>
        </div>

        <div class="px-6 sm:px-8 py-6 space-y-6">
          {{-- Status timeline --}}
          @if($order->status === 'cancelled')
            <div class="flex items-center gap-2 rounded-2xl border border-danger/30 bg-danger/5 px-4 py-3 text-sm font-semibold text-danger">
              <x-store.icon name="x" class="w-4 h-4 shrink-0" />{{ __('storefront.status_cancelled') }}
            </div>
          @else
            <ol class="grid gap-2" style="grid-template-columns: repeat({{ count($steps) }}, minmax(0, 1fr));">
              @foreach($steps as $i => $st)
                @php $done = $current !== false && $i <= $current; @endphp
                <li class="relative flex flex-col items-center gap-2 text-center" @if($current === $i) aria-current="step" @endif>
                  @if($i > 0)
                    <span class="absolute top-4 end-1/2 w-full h-0.5 -translate-y-1/2 {{ $done ? 'bg-accent-500' : 'bg-line-subtle' }}" aria-hidden="true"></span>
                  @endif
                  <span class="relative z-10 w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold {{ $done ? 'bg-accent-500 text-white' : 'bg-bg-muted text-fg-muted border border-line-subtle' }} {{ $current === $i ? 'ring-4 ring-accent-500/20' : '' }}">
                    @if($done)<x-store.icon name="check" class="w-4 h-4" />@else{{ $i + 1 }}@endif
                  </span>
                  <span class="text-xs font-semibold leading-tight {{ $done ? 'text-fg-primary' : 'text-fg-muted' }}">{{ __('storefront.status_'.$st) }}</span>
                </li>
              @endforeach
            </ol>
          @endif

          @include('store.partials.order-tracking', ['order' => $order])

          <div class="divide-y divide-line-subtle">
            @foreach($order->items as $it)
              <div class="flex justify-between gap-3 py-3 text-sm">
                <span class="min-w-0">
                  <bdi class="font-semibold text-fg-primary">{{ $it->product->name ?? ('#'.$it->product_id) }}</bdi>@if($it->productVariant)<span class="text-fg-secondary"> — <bdi>{{ $it->productVariant->name }}</bdi></span>@endif
                  <span class="text-fg-muted whitespace-nowrap"> × {{ (float) $it->qty }}</span>
                </span>
                <span class="whitespace-nowrap font-semibold text-fg-primary tabular-nums">{{ $money($it->line_total) }}</span>
              </div>
            @endforeach
          </div>
          <div class="space-y-3 text-sm border-t border-line-subtle pt-5">
            <div class="flex justify-between gap-3"><span class="text-fg-secondary">{{ __('messages.Subtotal') }}</span><span class="font-semibold text-fg-primary tabular-nums">{{ $money($itemsTotal) }}</span></div>
            @if((float) $order->discount > 0)
              <div class="flex justify-between gap-3 text-success"><span>{{ __('messages.Discount') }}</span><span class="font-semibold tabular-nums">-{{ $money($order->discount) }}</span></div>
            @endif
            @if((float) $order->tax > 0)
              <div class="flex justify-between gap-3"><span class="text-fg-secondary">{{ __('messages.Tax') }}</span><span class="font-semibold text-fg-primary tabular-nums">{{ $money($order->tax) }}</span></div>
            @endif
            @if((float) $order->shipping_cost > 0)
              <div class="flex justify-between gap-3"><span class="text-fg-secondary">{{ __('messages.Shipping') }}</span><span class="font-semibold text-fg-primary tabular-nums">{{ $money($order->shipping_cost) }}</span></div>
            @endif
            <div class="flex justify-between items-baseline gap-3 border-t border-line-subtle pt-4"><span class="text-base font-bold text-fg-primary">{{ __('messages.GrandTotal') }}</span><span class="text-2xl font-extrabold text-fg-primary tabular-nums">{{ $money($order->total) }}</span></div>
          </div>
        </div>
      </div>
    @endisset
  </div>
</div>
@endsection
