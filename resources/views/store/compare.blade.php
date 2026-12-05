@extends('layouts.store')

@section('content')
@php
  $currency = $s->currency_code ?? '$';
  $dec = \App\utils\helpers::price_decimals();

  $rowVal = function ($p, $key) {
    switch ($key) {
      case 'sku': return $p->code ?: '—';
      case 'brand': return $p->brand->name ?? '—';
      case 'category': return $p->category->name ?? '—';
      case 'weight': return (is_numeric($p->weight) && $p->weight > 0) ? rtrim(rtrim(number_format($p->weight, 3, '.', ''), '0'), '.') : '—';
      case 'dimensions':
        $d = array_filter([$p->length, $p->width, $p->height], fn ($x) => is_numeric($x) && $x > 0);
        return count($d) === 3 ? ($p->length.' × '.$p->width.' × '.$p->height) : '—';
      case 'warranty': return ($p->warranty_period && $p->warranty_unit) ? ($p->warranty_period.' '.$p->warranty_unit) : '—';
    }
    return '—';
  };
  $rows = [
    'brand' => __('messages.Brand'),
    'category' => __('messages.Category'),
    'sku' => __('messages.SKU'),
    'weight' => __('messages.Weight'),
    'dimensions' => __('messages.Dimensions'),
    'warranty' => __('messages.Warranty'),
  ];
@endphp

<div class="container py-8 lg:py-10">
  <div class="flex items-end justify-between flex-wrap gap-4 mb-6 lg:mb-8">
    <div>
      <span class="section-kicker">{{ __('messages.Shop') }}</span>
      <h1 class="section-title mt-1">{{ __('messages.CompareProducts') }}</h1>
      <div class="text-sm text-fg-muted mt-1">{{ $products->count() }} {{ __('messages.items') }}</div>
    </div>
    <div class="flex flex-wrap gap-2">
      @if($products->count())
        <button type="button" id="cmpClear" class="btn btn-secondary btn-sm hover:!text-danger">
          <x-store.icon name="trash" class="w-4 h-4" />{{ __('messages.ClearAll') }}
        </button>
      @endif
      <a href="{{ route('store.shop') }}" class="btn btn-secondary btn-sm">
        <x-store.icon name="arrow-left" class="w-4 h-4 rtl:rotate-180" />{{ __('messages.ContinueShopping') }}
      </a>
    </div>
  </div>

  @if($products->count())
    <div class="rounded-2xl border border-line-subtle bg-bg-surface shadow-sm overflow-hidden">
      <div class="overflow-x-auto">
      <table class="w-full border-collapse text-sm" style="min-width:640px;">
        <thead>
          <tr>
            <th class="sticky start-0 z-10 bg-bg-surface text-start align-bottom p-4 w-28 sm:w-40 text-fg-muted font-normal"></th>
            @foreach($products as $p)
              @php
                $pf = $p->productGalleryFilenames();
                $img = ($pf && $pf[0]) ? asset('images/products/'.$pf[0]) : asset('images/products/no-image.png');
                $price = (float) ($p->display_price ?? $p->price ?? 0);
                $vp = collect($p->relationLoaded('variants') ? $p->variants : [])->map(function ($v) use ($currency, $dec) {
                  $f = (float) ($v->display_price ?? $v->price ?? 0);
                  return ['id' => (int) $v->id, 'name' => (string) $v->name, 'price' => (float) $v->price, 'display_price' => $f,
                          'display_price_formatted' => $currency.number_format($f, $dec, '.', ','),
                          'image' => (! empty($v->image) && $v->image !== 'no-image.png') ? asset('images/products/'.$v->image) : null, 'stock' => (int) max(0, $v->stock ?? 0)];
                })->values();
                $pStock = collect($p->relationLoaded('variants') ? $p->variants : [])->isEmpty() ? (int) max(0, $p->stock ?? 0) : null;
              @endphp
              <th class="p-4 align-top text-start font-normal" style="width:220px;">
                <div class="relative">
                  <button type="button" class="cmp-remove absolute top-2 end-2 z-10 w-8 h-8 inline-flex items-center justify-center rounded-full bg-bg-surface/90 border border-line-subtle text-fg-muted shadow-sm hover:text-danger hover:border-danger/40 transition-colors" data-id="{{ $p->id }}" aria-label="{{ __('messages.Remove') }}">
                    <x-store.icon name="x" class="w-4 h-4" />
                  </button>
                  <a href="{{ route('store.product.show', \App\Services\StoreUrls::productParam($p)) }}" class="block rounded-2xl overflow-hidden bg-bg-muted aspect-square mb-3">
                    <img src="{{ $img }}" alt="{{ $p->name }}" class="w-full h-full object-cover" loading="lazy" decoding="async">
                  </a>
                  <a href="{{ route('store.product.show', \App\Services\StoreUrls::productParam($p)) }}" class="font-semibold text-fg-primary hover:text-accent-500 dark:hover:text-fg-secondary line-clamp-2 leading-snug min-h-[2.5rem]">{{ $p->name }}</a>
                  <div class="price text-lg mt-1">{{ $currency }}{{ number_format($price, $dec, '.', ',') }}</div>
                  <button type="button"
                          class="js-add-to-cart btn btn-primary btn-sm btn-block mt-3"
                          data-id="{{ $p->id }}"
                          data-name="{{ e($p->name) }}"
                          data-price="{{ number_format($price, $dec, '.', '') }}"
                          data-image="{{ $img }}"
                          data-currency="{{ $currency }}"
                          data-qty="1"
                          data-product-id="{{ $p->id }}"
                          data-product-image="{{ $img }}"
                          data-variants='@json($vp)'
                          data-stock="{{ $pStock !== null ? $pStock : '' }}"
                          data-added-label="{{ __('messages.Added') }}">
                    <x-store.icon name="cart" class="w-4 h-4" />{{ __('messages.AddToCart') }}
                  </button>
                </div>
              </th>
            @endforeach
          </tr>
        </thead>
        <tbody>
          @foreach($rows as $key => $label)
            <tr class="border-t border-line-subtle {{ $loop->odd ? 'bg-bg-muted/40' : '' }}">
              <td class="sticky start-0 z-10 p-4 text-xs font-semibold uppercase tracking-wider text-fg-muted whitespace-nowrap {{ $loop->odd ? 'bg-bg-muted' : 'bg-bg-surface' }}">{{ $label }}</td>
              @foreach($products as $p)
                <td class="p-4 text-start text-fg-primary">{{ $rowVal($p, $key) }}</td>
              @endforeach
            </tr>
          @endforeach
        </tbody>
      </table>
      </div>
    </div>
  @else
    <div class="rounded-3xl border border-line-subtle bg-bg-surface px-6 py-16 sm:py-20 text-center">
      <div class="mx-auto mb-5 w-16 h-16 rounded-full bg-accent-500/10 text-accent-500 dark:bg-accent-500/30 dark:text-fg-primary inline-flex items-center justify-center">
        <x-store.icon name="refresh" class="w-7 h-7" />
      </div>
      <h3 class="text-xl font-extrabold tracking-tight text-fg-primary">{{ __('messages.NothingToCompare') }}</h3>
      <p class="mt-2 text-sm text-fg-muted max-w-sm mx-auto">{{ __('messages.NothingToCompareHint') }}</p>
      <div class="mt-6">
        <a href="{{ route('store.shop') }}" class="btn btn-primary">
          <x-store.icon name="bag" class="w-4 h-4" />{{ __('messages.StartShopping') }}
        </a>
      </div>
    </div>
  @endif
</div>

@include('store.partials.shop-modals-scripts', ['currency' => $currency])

<script>
(function(){
  var CMP_KEY = 'shop.compare.v1';
  function cmpGet(){ try { return JSON.parse(localStorage.getItem(CMP_KEY) || '[]'); } catch(e){ return []; } }
  function cmpSet(a){ try { localStorage.setItem(CMP_KEY, JSON.stringify(a)); } catch(e){} }
  var COMPARE_URL = @json(route('store.compare'));

  // Keep localStorage in sync with what the server actually rendered.
  var rendered = @json($products->pluck('id')->map(fn ($v) => (int) $v)->values());
  cmpSet(rendered);

  document.querySelectorAll('.cmp-remove').forEach(function(btn){
    btn.addEventListener('click', function(){
      var id = Number(btn.getAttribute('data-id'));
      var a = cmpGet().filter(function(x){ return Number(x) !== id; });
      cmpSet(a);
      window.location.href = a.length ? (COMPARE_URL + '?ids=' + a.join(',')) : COMPARE_URL;
    });
  });
  var clear = document.getElementById('cmpClear');
  if (clear){ clear.addEventListener('click', function(){ cmpSet([]); window.location.href = COMPARE_URL; }); }
})();
</script>
@endsection
