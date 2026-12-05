@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? '$';
  $endsAt = optional($sale?->ends_at)->toIso8601String();
@endphp

<section class="pt-6 lg:pt-8">
  <div class="container">
    <div class="relative overflow-hidden rounded-3xl border border-line-subtle px-6 py-8 sm:px-10 lg:px-12 lg:py-10"
         style="background:
           radial-gradient(620px 320px at 0% 0%, rgb(var(--color-accent-500) / .16) 0%, transparent 60%),
           radial-gradient(520px 280px at 100% 100%, rgb(var(--color-accent-500) / .10) 0%, transparent 60%),
           rgb(var(--color-bg-surface));">
      <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">
        <div class="min-w-0">
          <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-accent-500/10 text-accent-500 dark:bg-accent-500/30 dark:text-fg-primary text-xs font-bold">
            <x-store.icon name="lightning" class="w-3.5 h-3.5" />{{ __('messages.FlashSale') }}
          </span>
          <h1 class="mt-4 text-3xl sm:text-4xl lg:text-5xl font-extrabold tracking-tight leading-tight text-fg-primary">{{ $sale->name ?? __('messages.FlashSale') }}</h1>
          @if($products->count())
            <div class="mt-2 text-sm text-fg-secondary">{{ trans_choice('messages.products', $products->count(), ['count' => $products->count()]) }}</div>
          @endif
        </div>

        @if($endsAt)
          <div class="shrink-0 rounded-2xl bg-accent-500 text-white px-6 py-4 shadow-lg" data-flash-ends="{{ $endsAt }}">
            <div class="flex items-center gap-1.5 text-xs font-semibold opacity-80">
              <x-store.icon name="clock" class="w-3.5 h-3.5" />{{ __('messages.EndsIn') }}
            </div>
            <div class="flash-countdown mt-1 text-3xl sm:text-4xl font-extrabold tabular-nums tracking-tight leading-none rtl:text-right" dir="ltr">—</div>
          </div>
        @endif
      </div>
    </div>
  </div>
</section>

<div class="container py-10 lg:py-12">
  @if($products->count())
    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
      @foreach($products as $p)
        @include('store.partials.product-card', ['p' => $p, 'currency' => $currency])
      @endforeach
    </div>
  @else
    <div class="rounded-3xl border border-line-subtle bg-bg-surface px-6 py-16 sm:py-20 text-center">
      <div class="mx-auto mb-5 w-16 h-16 rounded-full bg-accent-500/10 text-accent-500 dark:bg-accent-500/30 dark:text-fg-primary inline-flex items-center justify-center">
        <x-store.icon name="lightning" class="w-7 h-7" />
      </div>
      <h3 class="text-xl font-extrabold tracking-tight text-fg-primary">{{ __('messages.NoFlashSaleRunning') }}</h3>
      <div class="mt-6">
        <a href="{{ route('store.shop') }}" class="btn btn-primary">
          {{ __('messages.GoToShop') }}
          <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
        </a>
      </div>
    </div>
  @endif
</div>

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
