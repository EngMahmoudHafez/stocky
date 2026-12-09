@extends('layouts.store')

@section('content')
@php
  /** @var \App\Models\StoreSetting $s */
  /** @var \App\Models\Product $product */
  $p = $product;
  $currency = $s->currency_code ?? '$';
  $dec = \App\utils\helpers::price_decimals();

  // ----- Gallery -----
  $galleryFilenames = $p->productGalleryFilenames();
  $galleryUrls = collect($galleryFilenames)
    ->map(fn ($f) => $f ? asset('images/products/'.$f) : null)
    ->filter()->values()->all();
  $primaryFile = $p->primaryProductImageFilename();
  $imgUrl = $primaryFile ? asset('images/products/'.$primaryFile) : asset('images/products/no-image.png');
  // Phase 4 – W2-C: WebP copies for the main photo when they exist (the JS drops srcset when the photo is swapped).
  $imgSrcset = app(\App\Services\StoreImageVariants::class)->srcset($primaryFile);
  if (empty($galleryUrls)) { $galleryUrls = [$imgUrl]; }

  // ----- Pricing -----
  $minPrice = (float) ($p->display_price ?? ($p->price ?? 0));
  // Original (pre-discount) final price for a "was" strikethrough — from
  // the same unit-price function as display_price (CheckoutService).
  $original = round((float) ($p->list_display_price ?? $minPrice), 2);
  $compareAt = isset($p->compare_at_price) ? (float) $p->compare_at_price : ($original > $minPrice + 0.01 ? $original : null);
  // The unit an online order sells in (قطعة، كيلو، متر…), shown next to the price.
  $saleUnitName = trim((string) optional($p->unitSale)->name);

  // ----- Variants -----
  $variants = collect($p->relationLoaded('variants') ? $p->variants : collect($p->variants ?? []));
  $variantPayload = $variants->map(function ($v) use ($currency, $dec) {
    $final = (float) ($v->display_price ?? ($v->price ?? 0));
    return [
      'id' => (int) ($v->id ?? 0),
      'name' => (string) ($v->name ?? ''),
      'color' => $v->color,
      'size' => $v->size,
      'price' => (float) ($v->price ?? 0),
      'display_price' => $final,
      'display_price_formatted' => $currency.number_format($final, $dec, '.', ','),
      'image' => (! empty($v->image) && $v->image !== 'no-image.png') ? asset('images/products/'.$v->image) : null,
      'stock' => (int) max(0, $v->stock ?? $v->qty ?? 0),
    ];
  })->values();
  $productStock = $variants->isEmpty() ? (int) max(0, $p->stock ?? 0) : null;

  // ----- Availability -----
  $allowOverselling = (bool) ($s->allow_overselling ?? true);
  $isPreorder = (bool) ($p->is_preorder ?? false);
  $preorderAlways = (bool) ($p->preorder_always ?? false);
  $preorderDate = $p->preorder_available_date ? $p->preorder_available_date->format('M d, Y') : null;
  $quoteOnly = (($p->type ?? '') === 'is_service') || (bool) ($p->is_classified ?? false);
  $hidePrices = ! Auth::guard('store')->check() && ($s->hide_prices_for_guests ?? false);

  if ($variants->isEmpty()) {
    $isAvailable = $allowOverselling || ($productStock !== null && $productStock > 0);
  } else {
    $isAvailable = $allowOverselling || $variantPayload->contains(fn ($v) => ($v['stock'] ?? 0) > 0);
  }
  $isPreorderActive = false;
  if ($isPreorder) {
    $outOfStock = $variants->isEmpty()
      ? ($productStock !== null && $productStock <= 0)
      : ! $variantPayload->contains(fn ($v) => ($v['stock'] ?? 0) > 0);
    if ($preorderAlways || $outOfStock) { $isPreorderActive = true; $isAvailable = true; }
  }

  // ----- Variant picker: one row per attribute (colour swatches, buttons for the rest) -----
  // A variant can be bought when its AVAILABLE stock (store warehouses minus
  // reservations, attached by the controller) is > 0, or when overselling /
  // pre-order makes stock irrelevant. Every value is listed (a sold-out one
  // is crossed out, not hidden) so "notify me" can target it.
  $sellsWithoutStock = $allowOverselling || $isPreorderActive;
  $variantPayload = $variantPayload->map(fn ($v) => $v + ['buyable' => $sellsWithoutStock || $v['stock'] > 0])->values();
  $picker = \App\Services\Catalog\StorefrontVariants::build($variantPayload, \App\Services\StoreSwatches::sanitize($s->color_swatches ?? []));
  $pickerAxes = $picker['axes'];
  $variantPayload = $picker['variants'];
  $structuredVariants = count($pickerAxes) > 0;
  $firstVariant = $structuredVariants
    ? $variantPayload->first(fn ($v) => $v['buyable'])
    : $variantPayload->first();
  // Selected value per axis: the first buyable variant's, else the first value of the first axis only.
  $selOpts = $structuredVariants
    ? ($firstVariant['opts'] ?? [optional($pickerAxes[0]['values'][0] ?? null)['value']])
    : [];
  // First paint matches what the script draws: a value with no variant under the
  // choices above is hidden, one with nothing buyable is crossed out.
  $optionState = function (int $axis, string $value) use ($variantPayload, $selOpts) {
    $list = $variantPayload->filter(function ($v) use ($axis, $value, $selOpts) {
      for ($i = 0; $i < $axis; $i++) {
        if (($selOpts[$i] ?? null) !== null && (string) $v['opts'][$i] !== (string) $selOpts[$i]) {
          return false;
        }
      }
      return (string) $v['opts'][$axis] === $value;
    });
    return ['hidden' => $list->isEmpty(), 'ok' => $list->contains(fn ($v) => $v['buyable'])];
  };

  // "Notify me when available" (W2-C)
  $notifyEmail = optional(optional(Auth::guard('store')->user())->client)->email ?? optional(Auth::guard('store')->user())->email;
  $notifyNeeded = ! $sellsWithoutStock && ! $quoteOnly && (
    $variants->isEmpty() ? ($productStock !== null && $productStock <= 0)
                         : ($firstVariant === null || ! $firstVariant['buyable'])
  );

  // ----- Tags -----
  $tags = collect(is_array($p->tags ?? null) ? $p->tags : [])
    ->map(fn ($t) => trim((string) $t))->filter()->values();

  // ----- FAQs -----
  $faqs = collect(is_array($p->faqs ?? null) ? $p->faqs : [])
    ->map(fn ($f) => is_array($f) ? ['question' => trim((string) ($f['question'] ?? '')), 'answer' => trim((string) ($f['answer'] ?? ''))] : null)
    ->filter(fn ($f) => $f && $f['question'] !== '')->values();

  // ----- Specification rows -----
  // The shop's own specs (الخامة، السعة التخزينية، بلد المنشأ…), then the fixed fields.
  $attributeSpecs = app(\App\Services\Catalog\ProductSpecs::class)->forStorefront((int) $p->id);
  if ($attributeSpecs->isEmpty()) {
    // Not linked yet: the material / season columns.
    $attributeSpecs = collect(['material', 'season'])->filter(fn ($f) => filled($p->$f))
      ->map(fn ($f) => ['name' => __('catalog.'.$f), 'value' => $p->$f, 'unit' => null])->values();
  }
  $specs = [];
  if ($p->code) $specs[] = [__('messages.SKU'), $p->code];
  if ($p->brand) $specs[] = [__('messages.Brand'), $p->brand->name];
  foreach ($attributeSpecs as $spec) $specs[] = [$spec['name'], trim($spec['value'].' '.($spec['unit'] ?? ''))];
  if ($p->category) $specs[] = [__('messages.Category'), $p->category->name];
  if ($p->subCategory) $specs[] = [__('messages.SubCategory'), $p->subCategory->name];
  if (is_numeric($p->weight) && $p->weight > 0) $specs[] = [__('messages.Weight'), rtrim(rtrim(number_format($p->weight, 3, '.', ''), '0'), '.')];
  $dims = array_filter([$p->length, $p->width, $p->height], fn ($d) => is_numeric($d) && $d > 0);
  if (count($dims) === 3) $specs[] = [__('messages.Dimensions'), $p->length.' × '.$p->width.' × '.$p->height];
  if ($p->warranty_period && $p->warranty_unit) $specs[] = [__('messages.Warranty'), $p->warranty_period.' '.$p->warranty_unit];
  if ($p->manufacturer) $specs[] = [__('messages.Manufacturer'), $p->manufacturer];
  if ($p->generic_name) $specs[] = [__('messages.GenericName'), $p->generic_name];
  if ($p->strength) $specs[] = [__('messages.Strength'), $p->strength];
  if ($p->dosage_form) $specs[] = [__('messages.DosageForm'), $p->dosage_form];
  if ($p->pack_size) $specs[] = [__('messages.PackSize'), $p->pack_size];

  $returnDays = (int) ($s->return_window_days ?? 14);
  $productUrl = route('store.product.show', \App\Services\StoreUrls::productParam($p));
  // Phase 4 – W2-C: the floating WhatsApp button (layout) mentions this product.
  $waProduct = ['name' => $p->name, 'url' => $productUrl];
@endphp

@php
  // WhatsApp inquiry card (same number + message as the floating button in the layout).
  $pdpWaUrl = app(\App\Services\StoreWhatsApp::class)->chatUrl($s, $p->name, $productUrl);
  $discountPct = ($compareAt && $compareAt > 0) ? round(($compareAt - $minPrice) / $compareAt * 100) : 0;
@endphp

<div class="container pt-4 pb-14 lg:pt-6 lg:pb-20">

  {{-- Breadcrumb --}}
  <nav class="crumbs flex-wrap gap-1.5 text-xs sm:text-sm mb-5 lg:mb-7">
    <a href="{{ route('store.index') }}" class="hover:text-accent-fg">{{ __('messages.Home') }}</a>
    <x-store.icon name="chevron-right" class="w-3.5 h-3.5 rtl:rotate-180" />
    <a href="{{ route('store.shop') }}" class="hover:text-accent-fg">{{ __('messages.Shop') }}</a>
    @if($p->category)
      <x-store.icon name="chevron-right" class="w-3.5 h-3.5 rtl:rotate-180" />
      <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($p->category)) }}" class="hover:text-accent-fg">{{ $p->category->name }}</a>
    @endif
    <x-store.icon name="chevron-right" class="w-3.5 h-3.5 rtl:rotate-180" />
    <span class="text-fg-primary font-medium truncate max-w-[14rem] sm:max-w-xs">{{ $p->name }}</span>
  </nav>

  <div class="grid lg:grid-cols-12 gap-8 lg:gap-12 xl:gap-16 items-start">

    {{-- ===== Gallery (sticky on desktop) ===== --}}
    <div class="lg:col-span-7 lg:sticky lg:top-36 min-w-0">
      <div class="relative w-full aspect-square lg:max-w-[max(420px,calc(100vh-15rem))] lg:mx-auto rounded-3xl overflow-hidden bg-bg-surface border border-line-subtle flex items-center justify-center">
        <img id="pdpMainImg" src="{{ $imgUrl }}" alt="{{ $p->name }}"@if($imgSrcset) srcset="{{ $imgSrcset }}" sizes="(min-width: 1024px) 50vw, 100vw" onerror="if(this.srcset){this.removeAttribute('srcset')}"@endif
             class="w-full h-full object-contain cursor-zoom-in" fetchpriority="high" decoding="async">
        @if($discountPct > 0 && ! $hidePrices)
          <span class="absolute top-4 start-4 inline-flex items-center h-8 px-3 rounded-full bg-badge-deal text-white text-xs font-bold shadow-sm">-{{ $discountPct }}%</span>
        @endif
      </div>
      @if(count($galleryUrls) > 1)
        <div class="mt-3 flex gap-2.5 overflow-x-auto pb-1 snap-x lg:max-w-[max(420px,calc(100vh-15rem))] lg:mx-auto">
          @foreach($galleryUrls as $gi => $g)
            <button type="button"
                    class="pdp-thumb shrink-0 snap-start w-16 h-16 sm:w-20 sm:h-20 rounded-2xl overflow-hidden border-2 bg-bg-surface transition-colors {{ $gi === 0 ? 'border-accent-500' : 'border-line-subtle' }}"
                    data-full="{{ $g }}" aria-label="{{ $p->name }} ({{ $gi + 1 }})">
              <img src="{{ $g }}" alt="" loading="lazy" decoding="async" class="w-full h-full object-cover">
            </button>
          @endforeach
        </div>
      @endif
    </div>

    {{-- ===== Summary ===== --}}
    <div class="lg:col-span-5 min-w-0">
      @if($p->brand)
        <div class="section-kicker">{{ $p->brand->name }}</div>
      @endif
      <h1 class="text-[1.75rem] sm:text-3xl lg:text-4xl font-extrabold tracking-tight leading-tight text-fg-primary">{{ $p->name }}</h1>

      {{-- Rating (server-rendered, refined by JS) --}}
      <div class="mt-3 flex items-center gap-2 text-sm">
        @php $avg = (float) ($reviewStats['average'] ?? 0); $rc = (int) ($reviewStats['count'] ?? 0); @endphp
        <span id="pdpStars" class="text-warning text-base leading-none tracking-[1px]">
          {!! str_repeat('★', (int) round($avg)).str_repeat('☆', 5 - (int) round($avg)) !!}
        </span>
        <a href="#pdpTabReviews" class="text-fg-muted hover:text-accent-fg js-tab-link" data-tab="reviews">
          <span id="pdpReviewMeta">@if($rc > 0){{ $avg }} · {{ $rc }} {{ __('messages.Reviews') }}@else{{ __('messages.NoReviewsYet') }}@endif</span>
        </a>
      </div>

      {{-- Price --}}
      @unless($hidePrices)
        <div class="mt-5 flex items-baseline gap-3 flex-wrap">
          <span id="pdpPrice" class="price text-3xl lg:text-[2rem] font-extrabold tracking-tight">{{ $currency }}{{ number_format($minPrice, $dec, '.', ',') }}</span>
          @if($saleUnitName !== '')<span class="pdp-unit text-sm text-fg-muted font-medium">/ {{ $saleUnitName }}</span>@endif
          @if($compareAt)
            <span id="pdpCompare" class="price-compare text-base lg:text-lg">{{ $currency }}{{ number_format($compareAt, $dec, '.', ',') }}</span>
            <span class="chip chip-danger text-xs font-bold">-{{ $discountPct }}%</span>
          @endif
        </div>
      @endunless

      {{-- Short description --}}
      @if($p->note)
        <p class="mt-4 text-[15px] text-fg-secondary leading-7">
          {{ \Illuminate\Support\Str::limit(strip_tags($p->note), 260) }}
        </p>
      @endif

      <div class="hr-subtle my-6"></div>

      {{-- Variants --}}
      @if($structuredVariants)
        <div class="mb-6 space-y-5" id="pdpSwatches">
          @foreach($pickerAxes as $ai => $axis)
            @php
              $selValue = $selOpts[$ai] ?? null;
              $axisTitle = $axis['name'].($axis['unit'] ? ' ('.$axis['unit'].')' : '');
              $selLabel = optional(collect($axis['values'])->firstWhere('value', $selValue))['label'];
            @endphp
            <div class="pdp-axis" data-axis="{{ $ai }}">
              <div class="flex items-center justify-between gap-3 mb-2.5">
                <div class="text-sm text-fg-secondary" id="pdpAxisLabel{{ $ai }}">{{ $axisTitle }}: <span class="pdp-axis-name font-bold text-fg-primary" data-choose="{{ __('storefront.choose_attribute', ['name' => $axis['name']]) }}">{{ $selLabel ?? __('storefront.choose_attribute', ['name' => $axis['name']]) }}</span></div>
                @if($sizeGuide && $axis['code'] === 'size')
                  <button type="button" id="pdpSizeGuideBtn" class="inline-flex items-center gap-1.5 text-sm font-semibold text-fg-secondary hover:text-accent-fg underline-offset-4 hover:underline">
                    <x-store.icon name="ruler" class="w-4 h-4" /><span>{{ __('messages.SizeGuide') }}</span>
                  </button>
                @endif
              </div>
              <div class="flex flex-wrap {{ $axis['type'] === 'color' ? 'gap-2.5' : 'gap-2' }}" role="group" aria-labelledby="pdpAxisLabel{{ $ai }}">
                @foreach($axis['values'] as $val)
                  @php
                    $isSel = $val['value'] === $selValue;
                    $state = $optionState($ai, (string) $val['value']);
                    $optLabel = $val['label'].($state['ok'] ? '' : ' — '.__('storefront.sold_out'));
                  @endphp
                  @if($axis['type'] === 'color')
                    <button type="button"
                            class="pdp-opt pdp-swatch {{ $val['hex'] ? 'pdp-swatch-hex' : ($val['image'] ? 'pdp-swatch-img' : 'pdp-swatch-chip') }} {{ $isSel ? 'is-selected' : '' }} {{ $state['ok'] ? '' : 'is-unavailable' }}"
                            data-axis="{{ $ai }}" data-value="{{ $val['value'] }}" data-label="{{ $val['label'] }}" @if($state['hidden']) hidden @endif
                            aria-pressed="{{ $isSel ? 'true' : 'false' }}" aria-disabled="{{ $state['ok'] ? 'false' : 'true' }}" aria-label="{{ $optLabel }}" title="{{ $val['label'] }}">
                      @if($val['hex'])
                        <span class="pdp-swatch-dot" style="background-color: {{ $val['hex'] }}" aria-hidden="true"></span>
                      @elseif($val['image'])
                        <img src="{{ $val['image'] }}" alt="" loading="lazy" class="pdp-swatch-thumb">
                      @else
                        <span>{{ $val['label'] }}</span>
                      @endif
                    </button>
                  @else
                    <button type="button"
                            class="pdp-opt pdp-size {{ $isSel ? 'is-selected' : '' }} {{ $state['ok'] ? '' : 'is-unavailable' }}"
                            data-axis="{{ $ai }}" data-value="{{ $val['value'] }}" data-label="{{ $val['label'] }}" @if($state['hidden']) hidden @endif
                            aria-pressed="{{ $isSel ? 'true' : 'false' }}" aria-disabled="{{ $state['ok'] ? 'false' : 'true' }}" aria-label="{{ $optLabel }}">{{ $val['label'] }}</button>
                  @endif
                @endforeach
              </div>
            </div>
          @endforeach
        </div>
      @elseif($variants->isNotEmpty())
        <div class="mb-6">
          <div class="text-sm text-fg-secondary mb-2.5">{{ __('messages.Options') }}</div>
          <div id="pdpVariants" class="flex flex-wrap gap-2">
            @foreach($variantPayload as $vi => $v)
              <button type="button"
                      class="pdp-variant {{ $vi === 0 ? 'is-selected' : '' }} {{ $v['buyable'] ? '' : 'is-unavailable' }}"
                      aria-pressed="{{ $vi === 0 ? 'true' : 'false' }}"
                      aria-disabled="{{ $v['buyable'] ? 'false' : 'true' }}"
                      data-index="{{ $vi }}"
                      data-variant-id="{{ $v['id'] }}"
                      data-price="{{ number_format($v['display_price'], $dec, '.', '') }}"
                      data-price-formatted="{{ $v['display_price_formatted'] }}"
                      data-stock="{{ $v['stock'] }}"
                      data-image="{{ $v['image'] }}">
                {{ $v['name'] }}
              </button>
            @endforeach
          </div>
        </div>
      @endif

      {{-- Vehicle Fitment badge --}}
      @if(($fitmentInfo['enabled'] ?? false) && ($fitmentInfo['has_fitments'] ?? false))
        <div id="pdpFitBanner"
             class="mb-5 text-sm rounded-2xl border px-4 py-3 flex items-center gap-2.5 flex-wrap
                    @if(($fitmentInfo['fits'] ?? null) === true) border-success/40 text-success bg-success/10
                    @elseif(($fitmentInfo['fits'] ?? null) === false) border-danger/40 text-danger bg-danger/10
                    @else border-line-subtle text-fg-secondary bg-bg-muted @endif">
          <svg class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 11l1.5-4.5A2 2 0 0 1 8.4 5h7.2a2 2 0 0 1 1.9 1.5L19 11"/><path d="M4 16v-3a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v3"/><circle cx="7.5" cy="16" r="1.5"/><circle cx="16.5" cy="16" r="1.5"/></svg>
          @if(($fitmentInfo['fits'] ?? null) === true)
            <span>{{ __('messages.FitsYourVehicle') }} — {{ $fitmentInfo['vehicle']['label'] ?? '' }}</span>
          @elseif(($fitmentInfo['fits'] ?? null) === false)
            <span>{{ __('messages.DoesNotFitVehicle') }} ({{ $fitmentInfo['vehicle']['label'] ?? '' }})</span>
          @else
            <span>{{ __('messages.SelectVehicleToCheckFit') }}</span>
            <button type="button" class="font-semibold underline underline-offset-4 hover:text-accent-fg"
                    onclick="window.dispatchEvent(new CustomEvent('open-vehicle-selector'))">
              {{ __('messages.SelectYourVehicle') }}
            </button>
          @endif
        </div>
      @endif

      {{-- Availability --}}
      @if(($s->show_stock ?? true) && ! $quoteOnly)
        <div class="mb-4 text-sm font-medium text-fg-secondary flex items-center gap-2" id="pdpStockLine">
          @if($isPreorderActive)
            <span class="stock-dot stock-dot-low"></span>
            <span>{{ $preorderDate ? __('messages.PreorderAvailableOn', ['date' => $preorderDate]) : __('messages.PreorderAvailable') }}</span>
          @elseif($isAvailable)
            <span class="stock-dot stock-dot-ok"></span>
            <span id="pdpStockText">@if($variants->isEmpty() && $productStock !== null && ! $allowOverselling){{ __('messages.X_in_stock', ['count' => $productStock]) }}@else{{ __('messages.InStock') }}@endif</span>
          @else
            <span class="stock-dot stock-dot-out"></span>
            <span>{{ __('messages.OutOfStock') }}</span>
          @endif
        </div>
      @endif

      {{-- Notify me when available (W2-C) --}}
      @unless($quoteOnly || $sellsWithoutStock)
        <form id="pdpNotify" class="mb-5 rounded-2xl border border-line-subtle bg-bg-muted/60 p-4 sm:p-5 {{ $notifyNeeded ? '' : 'hidden' }}"
              data-variant-id="{{ $firstVariant['id'] ?? '' }}" novalidate>
          <div class="flex items-start gap-3 mb-3">
            <span class="shrink-0 w-9 h-9 rounded-full bg-accent-500/10 text-accent-fg inline-flex items-center justify-center"><x-store.icon name="bell" class="w-4 h-4" /></span>
            <div>
              <div class="text-sm font-bold text-fg-primary">{{ __('storefront.notify_title') }}</div>
              <div class="text-xs text-fg-muted mt-0.5 leading-5" id="pdpNotifyHint">{{ __('storefront.notify_hint') }}</div>
            </div>
          </div>
          <div class="flex gap-2 flex-wrap">
            <label for="pdpNotifyEmail" class="sr-only">{{ __('storefront.email') }}</label>
            <input id="pdpNotifyEmail" type="email" required maxlength="190" autocomplete="email" dir="ltr"
                   class="input rounded-full flex-1 min-w-[180px]" value="{{ $notifyEmail }}" placeholder="name@example.com">
            <button type="submit" class="btn btn-primary" id="pdpNotifyBtn">
              <x-store.icon name="mail" class="w-4 h-4" />{{ __('storefront.notify_button') }}
            </button>
          </div>
          <div id="pdpNotifyMsg" class="text-xs mt-2" role="status" aria-live="polite"></div>
        </form>
      @endunless

      {{-- Quote-only OR buy controls --}}
      @if($quoteOnly)
        <button type="button" class="btn btn-primary btn-lg w-full sm:w-auto js-request-quote" data-id="{{ $p->id }}" data-name="{{ e($p->name) }}">
          <x-store.icon name="mail" class="w-5 h-5" />{{ __('messages.RequestQuotation') }}
        </button>
      @elseif(! $hidePrices)
        <div class="flex items-stretch gap-3 mb-3">
          {{-- Quantity stepper --}}
          <div class="inline-flex items-center shrink-0 h-12 p-1 rounded-full border border-line-subtle bg-bg-surface">
            <button type="button" id="pdpQtyMinus" class="w-10 h-10 inline-flex items-center justify-center rounded-full text-fg-secondary hover:bg-bg-muted hover:text-fg-primary transition-colors" aria-label="-"><x-store.icon name="minus" class="w-4 h-4" /></button>
            <input id="pdpQty" type="number" min="1" value="1" aria-label="{{ __('messages.Quantity') }}"
                   class="pdp-qty w-10 h-10 p-0 text-center text-base font-bold text-fg-primary bg-transparent border-0 focus:ring-0 focus:outline-none">
            <button type="button" id="pdpQtyPlus" class="w-10 h-10 inline-flex items-center justify-center rounded-full text-fg-secondary hover:bg-bg-muted hover:text-fg-primary transition-colors" aria-label="+"><x-store.icon name="plus" class="w-4 h-4" /></button>
          </div>

          <button type="button" id="pdpAddBtn"
                  class="btn {{ $isPreorderActive ? 'btn-warning' : 'btn-primary' }} btn-lg flex-1 min-w-0"
                  @unless($isAvailable) disabled @endunless>
            <x-store.icon name="{{ $isPreorderActive ? 'clock' : 'cart' }}" class="w-5 h-5" />
            <span id="pdpAddLabel">{{ $isPreorderActive ? __('messages.PreOrderNow') : __('messages.AddToCart') }}</span>
          </button>
        </div>

        <button type="button" id="pdpBuyBtn"
                class="btn btn-secondary btn-lg btn-block mb-4"
                @unless($isAvailable) disabled @endunless>
          <x-store.icon name="lightning" class="w-5 h-5" />{{ __('messages.BuyNow') }}
        </button>
      @endif

      {{-- Compare / Wishlist (/ size guide when there are no size buttons) --}}
      <div class="flex items-center gap-1 flex-wrap mb-6 -mx-2">
        <button type="button" id="pdpCompareBtn" class="btn btn-ghost btn-sm"
                data-product-id="{{ $p->id }}">
          <x-store.icon name="refresh" class="w-4 h-4" /><span>{{ __('messages.Compare') }}</span>
        </button>
        <button type="button"
                class="js-wishlist-toggle btn btn-ghost btn-sm {{ $inWishlist ? 'is-wishlisted' : '' }}"
                data-product-id="{{ $p->id }}" aria-pressed="{{ $inWishlist ? 'true' : 'false' }}">
          <x-store.icon name="heart" class="w-4 h-4" /><span>{{ $inWishlist ? __('messages.InWishlist') : __('messages.AddToWishlist') }}</span>
        </button>
        @if($sizeGuide && ! $structuredVariants)
          <button type="button" id="pdpSizeGuideBtn" class="btn btn-ghost btn-sm">
            <x-store.icon name="ruler" class="w-4 h-4" /><span>{{ __('messages.SizeGuide') }}</span>
          </button>
        @endif
      </div>

      {{-- Delivery / returns / checkout / WhatsApp --}}
      <div class="grid sm:grid-cols-2 gap-3">
        <div class="flex items-start gap-3 rounded-2xl border border-line-subtle bg-bg-surface p-3.5 sm:p-4">
          <span class="shrink-0 w-10 h-10 rounded-full bg-accent-500/10 text-accent-fg inline-flex items-center justify-center"><x-store.icon name="truck" class="w-5 h-5" /></span>
          <div class="min-w-0">
            <div class="text-sm font-bold text-fg-primary">{{ __('messages.FastShipping') }}</div>
            <div class="text-xs text-fg-muted mt-0.5 leading-5">{{ __('messages.SameDayDispatchNote') }}</div>
          </div>
        </div>
        <div class="flex items-start gap-3 rounded-2xl border border-line-subtle bg-bg-surface p-3.5 sm:p-4">
          <span class="shrink-0 w-10 h-10 rounded-full bg-accent-500/10 text-accent-fg inline-flex items-center justify-center"><x-store.icon name="refresh" class="w-5 h-5" /></span>
          <div class="min-w-0 self-center text-sm font-bold text-fg-primary">{{ __('messages.XDaysEasyReturns', ['days' => $returnDays]) }}</div>
        </div>
        <div class="flex items-start gap-3 rounded-2xl border border-line-subtle bg-bg-surface p-3.5 sm:p-4 {{ $pdpWaUrl ? '' : 'sm:col-span-2' }}">
          <span class="shrink-0 w-10 h-10 rounded-full bg-accent-500/10 text-accent-fg inline-flex items-center justify-center"><x-store.icon name="shield-check" class="w-5 h-5" /></span>
          <div class="min-w-0 self-center text-sm font-bold text-fg-primary">{{ __('messages.GuaranteedSafeCheckout') }}</div>
        </div>
        @if($pdpWaUrl)
          <a href="{{ $pdpWaUrl }}" target="_blank" rel="noopener"
             class="group flex items-start gap-3 rounded-2xl border border-line-subtle bg-bg-surface p-3.5 sm:p-4 hover:border-success/50 hover:shadow-md transition-all">
            <span class="shrink-0 w-10 h-10 rounded-full bg-success/10 text-success inline-flex items-center justify-center"><x-store.icon name="whatsapp" class="w-5 h-5" /></span>
            <div class="min-w-0">
              <div class="text-sm font-bold text-fg-primary">{{ __('messages.WhatsAppInquiry') }}</div>
              <div class="text-xs text-success mt-0.5 font-semibold group-hover:underline underline-offset-4">{{ __('storefront.wa_button') }}</div>
            </div>
          </a>
        @endif
      </div>

      {{-- Meta: the first specs / SKU / Category / Tags --}}
      <div class="mt-6 rounded-2xl bg-bg-muted/60 p-4 sm:p-5 space-y-2.5 text-sm">
        @foreach($attributeSpecs->take(4) as $spec)
          <div class="flex gap-2"><span class="text-fg-muted shrink-0">{{ $spec['name'] }}:</span> <span class="text-fg-primary font-medium">{{ trim($spec['value'].' '.($spec['unit'] ?? '')) }}</span></div>
        @endforeach
        @if($p->code)
          <div class="flex gap-2"><span class="text-fg-muted shrink-0">{{ __('messages.SKU') }}:</span> <span class="text-fg-primary font-medium break-all" dir="ltr">{{ $p->code }}</span></div>
        @endif
        @if($p->category)
          <div class="flex gap-2 flex-wrap">
            <span class="text-fg-muted shrink-0">{{ __('messages.Category') }}:</span>
            <span>
              <a href="{{ route('store.category.show', \App\Services\StoreUrls::categoryParam($p->category)) }}" class="font-medium text-accent-fg hover:underline">{{ $p->category->name }}</a>
              @if($p->subCategory)
                , <a href="{{ route('store.shop', ['category' => $p->category_id, 'sub_category' => $p->sub_category_id]) }}" class="font-medium text-accent-fg hover:underline">{{ $p->subCategory->name }}</a>
              @endif
            </span>
          </div>
        @endif
        @if($tags->isNotEmpty())
          <div class="flex items-center gap-2 flex-wrap">
            <span class="text-fg-muted">{{ __('messages.Tags') }}:</span>
            @foreach($tags as $t)
              <a href="{{ route('store.shop', ['q' => $t]) }}" class="chip bg-bg-surface hover:border-accent-500 hover:text-accent-fg transition-colors">{{ $t }}</a>
            @endforeach
          </div>
        @endif

        {{-- Share --}}
        <div class="flex items-center gap-2 pt-1.5 flex-wrap">
          <span class="text-fg-muted me-1">{{ __('messages.Share') }}:</span>
          @php $enc = urlencode($productUrl); $encName = urlencode($p->name); @endphp
          <a target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u={{ $enc }}" aria-label="Facebook" class="w-9 h-9 rounded-full border border-line-subtle bg-bg-surface inline-flex items-center justify-center text-fg-secondary hover:text-accent-fg hover:border-accent-500 transition-colors"><x-store.icon name="facebook" class="w-4 h-4" /></a>
          <a target="_blank" rel="noopener" href="https://twitter.com/intent/tweet?url={{ $enc }}&text={{ $encName }}" aria-label="X" class="w-9 h-9 rounded-full border border-line-subtle bg-bg-surface inline-flex items-center justify-center text-fg-secondary hover:text-accent-fg hover:border-accent-500 transition-colors"><x-store.icon name="twitter-x" class="w-4 h-4" /></a>
          <a target="_blank" rel="noopener" href="https://api.whatsapp.com/send?text={{ $encName }}%20{{ $enc }}" aria-label="WhatsApp" class="w-9 h-9 rounded-full border border-line-subtle bg-bg-surface inline-flex items-center justify-center text-fg-secondary hover:text-accent-fg hover:border-accent-500 transition-colors"><x-store.icon name="whatsapp" class="w-4 h-4" /></a>
          <a target="_blank" rel="noopener" href="mailto:?subject={{ $encName }}&body={{ $enc }}" aria-label="Email" class="w-9 h-9 rounded-full border border-line-subtle bg-bg-surface inline-flex items-center justify-center text-fg-secondary hover:text-accent-fg hover:border-accent-500 transition-colors"><x-store.icon name="mail" class="w-4 h-4" /></a>
          <button type="button" id="pdpCopyLink" data-url="{{ $productUrl }}" aria-label="{{ __('messages.CopyLink') }}" class="w-9 h-9 rounded-full border border-line-subtle bg-bg-surface inline-flex items-center justify-center text-fg-secondary hover:text-accent-fg hover:border-accent-500 transition-colors"><x-store.icon name="link" class="w-4 h-4" /></button>
        </div>
      </div>
    </div>
  </div>

  {{-- ===== Tabs ===== --}}
  <div class="mt-14 lg:mt-20 scroll-mt-36" id="pdpTabs">
    <div class="pdp-tabbar flex w-fit max-w-full gap-1 p-1 rounded-full bg-bg-muted border border-line-subtle overflow-x-auto">
      <button type="button" class="pdp-tab is-active font-medium border-accent-500" data-tab="description">{{ __('messages.Description') }}</button>
      @if(count($specs))<button type="button" class="pdp-tab border-transparent text-fg-muted" data-tab="specification">{{ __('messages.ProductSpecification') }}</button>@endif
      <button type="button" class="pdp-tab border-transparent text-fg-muted" data-tab="reviews" id="pdpTabReviews">{{ __('messages.Reviews') }} (<span id="pdpTabReviewCount">{{ $reviewStats['count'] ?? 0 }}</span>)</button>
      @if(($fitmentInfo['enabled'] ?? false) && ($fitmentInfo['has_fitments'] ?? false))<button type="button" class="pdp-tab border-transparent text-fg-muted" data-tab="fitment">{{ __('messages.VehicleFitmentTitle') }}</button>@endif
      @if($p->brand)<button type="button" class="pdp-tab border-transparent text-fg-muted" data-tab="vendor">{{ __('messages.Vendor') }}</button>@endif
      @if($faqs->isNotEmpty())<button type="button" class="pdp-tab border-transparent text-fg-muted" data-tab="faqs">{{ __('messages.FAQs') }}</button>@endif
    </div>

    <div class="mt-5 rounded-3xl border border-line-subtle bg-bg-surface p-5 sm:p-8">
      {{-- Description --}}
      <div class="pdp-panel" data-panel="description">
        <div class="max-w-3xl text-[15px] text-fg-secondary leading-8">
          {!! $p->note ? nl2br(e($p->note)) : '<span class="text-fg-muted">'.e(__('messages.NoDescription')).'</span>' !!}
        </div>
      </div>

      {{-- Specification --}}
      @if(count($specs))
        <div class="pdp-panel hidden" data-panel="specification">
          <div class="max-w-3xl rounded-2xl border border-line-subtle overflow-hidden">
            <table class="w-full text-sm">
              <tbody class="divide-y divide-line-subtle">
                @foreach($specs as $row)
                  <tr class="odd:bg-bg-muted/50">
                    <th scope="row" class="py-3 px-4 text-start font-medium text-fg-muted w-1/3 align-top">{{ $row[0] }}</th>
                    <td class="py-3 px-4 text-fg-primary">{{ $row[1] }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
      @endif

      {{-- Vehicle Fitment --}}
      @if(($fitmentInfo['enabled'] ?? false) && ($fitmentInfo['has_fitments'] ?? false))
        <div class="pdp-panel hidden" data-panel="fitment">
          <div class="overflow-x-auto rounded-2xl border border-line-subtle">
            <table class="w-full text-sm">
              <thead class="bg-bg-muted/60">
                <tr>
                  <th class="py-3 px-4 text-start text-fg-muted font-semibold">{{ __('messages.Make') }}</th>
                  <th class="py-3 px-4 text-start text-fg-muted font-semibold">{{ __('messages.Model') }}</th>
                  <th class="py-3 px-4 text-start text-fg-muted font-semibold">{{ __('messages.Year') }}</th>
                  <th class="py-3 px-4 text-start text-fg-muted font-semibold">{{ __('messages.Engine') }}</th>
                  <th class="py-3 px-4 text-start text-fg-muted font-semibold">{{ __('messages.Notes') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-line-subtle">
                @foreach($fitmentInfo['rows'] as $fr)
                  <tr>
                    <td class="py-3 px-4 text-fg-primary">{{ $fr->make->name ?? '—' }}</td>
                    <td class="py-3 px-4 text-fg-secondary">{{ $fr->model->name ?? __('messages.AllModels') }}</td>
                    <td class="py-3 px-4 text-fg-secondary">
                      @if($fr->year_from || $fr->year_to){{ $fr->year_from ?: '…' }} – {{ $fr->year_to ?: '…' }}@else—@endif
                    </td>
                    <td class="py-3 px-4 text-fg-secondary">{{ $fr->engine ?: '—' }}</td>
                    <td class="py-3 px-4 text-fg-secondary">{{ $fr->notes ?: '' }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
      @endif

      {{-- Reviews --}}
      <div class="pdp-panel hidden" data-panel="reviews">
        <div id="pdpReviewsSummary" class="mb-5"></div>
        <div id="pdpReviewsList" class="grid gap-3 max-w-3xl"></div>
        <div id="pdpReviewsEmpty" class="text-fg-muted hidden">{{ __('messages.NoReviewsYet') }}</div>
        @auth('store')
          <div class="text-sm text-fg-muted mt-5">{{ __('messages.ReviewFromOrders') }}</div>
        @endauth
      </div>

      {{-- Vendor --}}
      @if($p->brand)
        <div class="pdp-panel hidden" data-panel="vendor">
          <div class="flex items-start gap-4 max-w-3xl">
            @if($p->brand->image)
              <img src="{{ asset($p->brand->image) }}" alt="{{ $p->brand->name }}" class="w-20 h-20 shrink-0 object-contain rounded-2xl border border-line-subtle bg-bg-surface p-2" onerror="this.style.display='none'">
            @endif
            <div>
              <div class="text-lg font-extrabold text-fg-primary">{{ $p->brand->name }}</div>
              @if($p->brand->description)
                <div class="text-sm text-fg-secondary mt-1.5 leading-7">{{ $p->brand->description }}</div>
              @endif
            </div>
          </div>
        </div>
      @endif

      {{-- FAQs --}}
      @if($faqs->isNotEmpty())
        <div class="pdp-panel hidden" data-panel="faqs">
          <div class="space-y-3 max-w-3xl">
            @foreach($faqs as $fi => $f)
              <details class="group rounded-2xl border border-line-subtle bg-bg-base/60 px-5 py-4" {{ $fi === 0 ? 'open' : '' }}>
                <summary class="flex items-center justify-between gap-3 font-semibold text-fg-primary cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                  <span>{{ $f['question'] }}</span>
                  <x-store.icon name="chevron-down" class="w-4 h-4 shrink-0 text-fg-muted transition-transform group-open:rotate-180" />
                </summary>
                @if($f['answer'] !== '')
                  <div class="text-sm text-fg-secondary mt-2.5 leading-7">{{ $f['answer'] }}</div>
                @endif
              </details>
            @endforeach
          </div>
        </div>
      @endif
    </div>
  </div>

  {{-- ===== Related ("You may also like") ===== --}}
  @if($related->count())
    <section class="mt-16 lg:mt-24">
      <div class="flex items-end justify-between gap-3 mb-6 lg:mb-8">
        <div>
          <span class="section-kicker">{{ __('messages.YouMayAlsoLike') }}</span>
          <h2 class="section-title mt-1">{{ __('messages.RelatedProducts') }}</h2>
        </div>
        <a class="btn btn-secondary btn-sm shrink-0"
           href="{{ $p->category ? route('store.category.show', \App\Services\StoreUrls::categoryParam($p->category)) : route('store.shop') }}">
          {{ __('messages.ViewAll') }}
          <x-store.icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" />
        </a>
      </div>
      <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-4 gap-y-8 lg:gap-x-6">
        @foreach($related as $rp)
          @include('store.partials.product-card', ['p' => $rp, 'currency' => $currency])
        @endforeach
      </div>
    </section>
  @endif
</div>

{{-- Reuse quick-view + variant-picker + cart engine for related cards --}}
@include('store.partials.shop-modals-scripts', ['currency' => $currency])

{{-- Product size guide modal --}}
@include('store.partials.size-guide-modal')

<style>
  /* W2-C: colour swatches + size buttons (direction-neutral: works RTL and LTR).
     States (.is-selected / .is-unavailable / .is-missing) are toggled by the script below. */
  .pdp-swatch, .pdp-size, .pdp-variant {
    position: relative; display: inline-flex; align-items: center; justify-content: center;
    border: 1.5px solid rgb(var(--color-border-subtle)); background: rgb(var(--color-bg-surface));
    color: rgb(var(--color-fg-primary)); cursor: pointer; line-height: 1; border-radius: 9999px;
    transition: border-color .15s, box-shadow .15s, background-color .15s, color .15s;
  }
  .pdp-swatch:hover, .pdp-size:hover, .pdp-variant:hover { border-color: rgb(var(--color-border-strong)); }
  .pdp-swatch:focus-visible, .pdp-size:focus-visible, .pdp-variant:focus-visible { outline: 2px solid rgb(var(--color-accent-fg)); outline-offset: 2px; }
  .pdp-swatch-hex, .pdp-swatch-img { width: 44px; height: 44px; padding: 4px; overflow: hidden; }
  .pdp-swatch-dot { display: block; width: 100%; height: 100%; border-radius: 9999px; box-shadow: inset 0 0 0 1px rgb(var(--color-fg-primary) / .14); }
  .pdp-swatch-thumb { width: 100%; height: 100%; border-radius: 9999px; object-fit: cover; }
  .pdp-swatch-chip { min-height: 44px; padding: 0 18px; font-size: .875rem; font-weight: 600; }
  .pdp-size, .pdp-variant { min-width: 52px; min-height: 44px; padding: 0 16px; font-size: .875rem; font-weight: 600; }
  .pdp-opt[hidden] { display: none; }
  .pdp-swatch.is-selected { border-color: rgb(var(--color-fg-primary)); box-shadow: 0 0 0 1px rgb(var(--color-fg-primary)); }
  .pdp-size.is-selected, .pdp-variant.is-selected { background: rgb(var(--color-fg-primary)); border-color: rgb(var(--color-fg-primary)); color: rgb(var(--color-bg-surface)); }
  .pdp-size.is-unavailable, .pdp-variant.is-unavailable { background: rgb(var(--color-bg-muted)); border-style: dashed; color: rgb(var(--color-fg-muted)); text-decoration: line-through; cursor: not-allowed; }
  .pdp-size.is-unavailable::after { content: ''; position: absolute; inset: 50% 6px auto 6px; height: 1.5px; background: rgb(var(--color-fg-muted) / .7); transform: rotate(-24deg); pointer-events: none; }
  .pdp-variant.is-selected.is-unavailable { border-style: solid; border-color: rgb(var(--color-fg-primary)); }
  .pdp-swatch.is-unavailable { opacity: .5; }
  .pdp-swatch.is-unavailable::after { content: ''; position: absolute; inset: 50% 3px auto 3px; height: 2px; border-radius: 2px; background: rgb(var(--color-fg-primary)); transform: rotate(-45deg); pointer-events: none; }
  .pdp-swatch-chip.is-unavailable::after { inset: 50% 8px auto 8px; transform: rotate(-12deg); }

  /* Quantity input without native spinners. */
  .pdp-qty { -moz-appearance: textfield; appearance: textfield; }
  .pdp-qty::-webkit-outer-spin-button, .pdp-qty::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }

  /* Tabs: pill segmented control (the script toggles .is-active + colour classes). */
  .pdp-tabbar { scrollbar-width: none; }
  .pdp-tabbar::-webkit-scrollbar { display: none; }
  #pdpTabs .pdp-tab { flex-shrink: 0; height: 2.5rem; padding: 0 1.25rem; border-radius: 9999px; font-size: .875rem; font-weight: 600; white-space: nowrap; transition: background-color .15s, color .15s, box-shadow .15s; }
  #pdpTabs .pdp-tab:hover { color: rgb(var(--color-fg-primary)); }
  #pdpTabs .pdp-tab.is-active { background: rgb(var(--color-bg-surface)); color: rgb(var(--color-fg-primary)); box-shadow: var(--shadow-sm), 0 0 0 1px rgb(var(--color-border-subtle)); }
</style>

<script>
(function(){
  var PID = {{ (int) $p->id }};
  var CURRENCY = @json($currency);
  var SLUG = @json((string) $p->id);
  var NAME = @json($p->name);
  var IMG = @json($imgUrl);
  var VARIANTS = @json($variantPayload);
  var BASE_PRICE = {{ number_format($minPrice, $dec, '.', '') }};
  var ADDED = @json(__('messages.Added'));
  var CHECKOUT_URL = @json(route('checkout'));
  var COMPARE_URL = @json(route('store.compare'));
  var IN_STOCK_LABEL = @json(__('messages.InStock'));
  var OUT_LABEL = @json(__('messages.OutOfStock'));
  var IS_PREORDER = {{ $isPreorderActive ? 'true' : 'false' }};
  var ALLOW_OVERSELL = {{ $allowOverselling ? 'true' : 'false' }};
  // Vehicle Fitment: null = unknown/universal/no vehicle; false = does not fit.
  var VEHICLE_FITS = @json($fitmentInfo['fits'] ?? null);
  var NO_FIT_MSG = @json(__('messages.DoesNotFitVehicle'));
  var FIRST = @json($firstVariant);
  var selected = { id: null, price: BASE_PRICE, stock: null, image: IMG, name: '', buyable: true };
  if (VARIANTS && VARIANTS.length) {
    selected = FIRST
      ? { id: FIRST.id, price: FIRST.display_price, stock: FIRST.stock, image: FIRST.image || IMG, name: FIRST.name, buyable: !!FIRST.buyable }
      : { id: null, price: BASE_PRICE, stock: 0, image: IMG, name: '', buyable: false };
  }

  function fmt(v){ try { return (typeof fmtMoney === 'function') ? fmtMoney(v) : (CURRENCY + Number(v).toFixed(2)); } catch(e){ return CURRENCY + Number(v).toFixed(2); } }

  // ---- Gallery ----
  var mainImg = document.getElementById('pdpMainImg');
  document.querySelectorAll('.pdp-thumb').forEach(function(btn){
    btn.addEventListener('click', function(){
      var full = btn.getAttribute('data-full'); if (!full || !mainImg) return;
      mainImg.removeAttribute('srcset');
      mainImg.src = full;
      document.querySelectorAll('.pdp-thumb').forEach(function(b){ b.classList.remove('border-accent-500'); b.classList.add('border-line-subtle'); });
      btn.classList.add('border-accent-500'); btn.classList.remove('border-line-subtle');
    });
  });

  // ---- Variants (W2-C: colour swatches + size buttons, sold-out sizes crossed out) ----
  var priceEl = document.getElementById('pdpPrice');
  var addBtn = document.getElementById('pdpAddBtn');
  var buyBtn = document.getElementById('pdpBuyBtn');
  var stockText = document.getElementById('pdpStockText');
  var notifyForm = document.getElementById('pdpNotify');
  var HAS_STOCKLESS_PRODUCT = {{ ($variants->isEmpty() && $productStock !== null && $productStock <= 0) ? 'true' : 'false' }};
  function showNotify(variantId){
    if (!notifyForm) return;
    notifyForm.setAttribute('data-variant-id', variantId ? String(variantId) : '');
    notifyForm.classList.remove('hidden');
  }
  function hideNotify(){ if (notifyForm) notifyForm.classList.add('hidden'); }
  function refreshAvailability(){
    var avail = ALLOW_OVERSELL || IS_PREORDER || (selected.id ? !!selected.buyable : (selected.stock === null || Number(selected.stock) > 0));
    if (VARIANTS && VARIANTS.length && !selected.id) avail = false;
    if (VEHICLE_FITS === false) avail = false;
    if (addBtn){ addBtn.disabled = !avail; }
    if (buyBtn){ buyBtn.disabled = !avail; }
    if (stockText && selected.stock !== null){
      stockText.textContent = avail ? IN_STOCK_LABEL : OUT_LABEL;
      var dot = stockText.previousElementSibling;
      if (dot && dot.classList.contains('stock-dot')) { dot.classList.toggle('stock-dot-ok', avail); dot.classList.toggle('stock-dot-out', !avail); }
    }
    if (VARIANTS && VARIANTS.length) {
      if (selected.id && !selected.buyable) showNotify(selected.id); else hideNotify();
    } else if (HAS_STOCKLESS_PRODUCT) { showNotify(null); }
  }
  function selectVariant(variant){
    if (!variant) return;
    selected = { id: variant.id, price: variant.display_price, stock: variant.stock, image: variant.image || IMG, name: variant.name, buyable: !!variant.buyable };
    if (priceEl) priceEl.textContent = variant.display_price_formatted || fmt(selected.price);
    if (mainImg) { mainImg.removeAttribute('srcset'); mainImg.src = selected.image; }
    refreshAvailability();
  }
  function setPressed(btn, on){
    btn.classList.toggle('is-selected', on);
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
  }
  var swatchBox = document.getElementById('pdpSwatches');
  if (swatchBox) {
    // One row per attribute. A value is hidden when no variant has it with the
    // values picked in the rows above, and crossed out when none of those can
    // be bought. Picking a value keeps the rows below when that still matches
    // a buyable variant, else moves them to the first buyable one.
    var SOLD_OUT = @json(__('storefront.sold_out'));
    var axisEls = swatchBox.querySelectorAll('.pdp-axis');
    var AXES = axisEls.length;
    var cur = @json(array_map(fn ($x) => $x === null ? null : (string) $x, $selOpts));
    while (cur.length < AXES) cur.push(null);
    function matches(v, upto, values){
      for (var i = 0; i < upto; i++) { if (values[i] !== null && String(v.opts[i]) !== String(values[i])) return false; }
      return true;
    }
    function candidates(axis, value){
      var probe = cur.slice(0, axis); probe[axis] = value;
      return VARIANTS.filter(function(v){ return matches(v, axis + 1, probe); });
    }
    function exact(){
      if (cur.some(function(x){ return x === null; })) return null;
      return VARIANTS.find(function(v){ return matches(v, AXES, cur); }) || null;
    }
    function settleBelow(axis){
      for (var j = axis + 1; j < AXES; j++) {
        var keep = cur[j] !== null && candidates(j, cur[j]).some(function(v){ return v.buyable; });
        if (!keep) {
          var prefix = cur.slice(0, j);
          var ok = VARIANTS.find(function(v){ return matches(v, j, prefix) && v.buyable; });
          cur[j] = ok ? String(ok.opts[j]) : null;
        }
      }
    }
    function paint(){
      axisEls.forEach(function(row, axis){
        var nameEl = row.querySelector('.pdp-axis-name');
        row.querySelectorAll('.pdp-opt').forEach(function(b){
          var value = b.getAttribute('data-value');
          var list = candidates(axis, value);
          var ok = list.some(function(v){ return v.buyable; });
          b.hidden = !list.length;
          b.classList.toggle('is-unavailable', !ok);
          b.setAttribute('aria-disabled', ok ? 'false' : 'true');
          b.setAttribute('aria-label', b.getAttribute('data-label') + (ok ? '' : ' — ' + SOLD_OUT));
          setPressed(b, cur[axis] !== null && value === String(cur[axis]));
        });
        if (nameEl) {
          var on = row.querySelector('.pdp-opt.is-selected');
          nameEl.textContent = on ? on.getAttribute('data-label') : nameEl.getAttribute('data-choose');
        }
      });
    }
    swatchBox.querySelectorAll('.pdp-opt').forEach(function(btn){
      btn.addEventListener('click', function(){
        var axis = Number(btn.getAttribute('data-axis'));
        var value = btn.getAttribute('data-value');
        var list = candidates(axis, value);
        if (!list.length) return;
        cur[axis] = value;
        settleBelow(axis);
        paint();
        var v = exact();
        if (v && v.buyable) { selectVariant(v); return; }
        // Not buyable: show it (and "notify me" for exactly this variant) when the
        // choice is complete; otherwise nothing can be added until the rest is picked.
        var target = v || (axis === AXES - 1 ? list[0] : null);
        var img = (target && target.image) || (list[0] && list[0].image) || IMG;
        selected = { id: target ? target.id : null, price: target ? target.display_price : selected.price, stock: 0, image: img, name: target ? target.name : '', buyable: false };
        if (target && priceEl) priceEl.textContent = target.display_price_formatted || fmt(selected.price);
        if (mainImg) { mainImg.removeAttribute('srcset'); mainImg.src = img; }
        refreshAvailability();
        if (!target) hideNotify();
      });
    });
    paint();
  }
  document.querySelectorAll('.pdp-variant').forEach(function(btn){
    btn.addEventListener('click', function(){
      document.querySelectorAll('.pdp-variant').forEach(function(b){ setPressed(b, b === btn); });
      selectVariant(VARIANTS[Number(btn.getAttribute('data-index'))]);
    });
  });
  if (FIRST) { selectVariant(FIRST); } else { refreshAvailability(); }

  // ---- Notify me when available (W2-C) ----
  if (notifyForm) {
    notifyForm.addEventListener('submit', function(e){
      e.preventDefault();
      var emailEl = document.getElementById('pdpNotifyEmail');
      var msgEl = document.getElementById('pdpNotifyMsg');
      var btnEl = document.getElementById('pdpNotifyBtn');
      var email = emailEl ? String(emailEl.value || '').trim() : '';
      if (!email || (emailEl && !emailEl.checkValidity())) {
        if (msgEl) { msgEl.className = 'text-xs mt-2 text-danger'; msgEl.textContent = @json(__('storefront.notify_email_invalid')); }
        return;
      }
      var vid = notifyForm.getAttribute('data-variant-id');
      if (btnEl) btnEl.disabled = true;
      fetch(@json(route('store.stock_notify')), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content') },
        body: JSON.stringify({ product_id: PID, product_variant_id: vid ? Number(vid) : null, email: email })
      }).then(function(r){ return r.json().catch(function(){ return {}; }).then(function(d){ return { ok: r.ok, d: d }; }); })
        .then(function(res){
          if (!msgEl) return;
          msgEl.className = 'text-xs mt-2 ' + (res.ok ? 'text-success' : 'text-danger');
          msgEl.textContent = (res.d && (res.d.message || (res.d.errors && Object.values(res.d.errors)[0] && Object.values(res.d.errors)[0][0]))) || @json(__('storefront.notify_failed'));
        })
        .catch(function(){ if (msgEl) { msgEl.className = 'text-xs mt-2 text-danger'; msgEl.textContent = @json(__('storefront.notify_failed')); } })
        .finally(function(){ if (btnEl) btnEl.disabled = false; });
    });
  }

  // ---- Quantity ----
  var qtyEl = document.getElementById('pdpQty');
  function getQty(){ var q = parseInt(qtyEl ? qtyEl.value : '1', 10); return (isNaN(q) || q < 1) ? 1 : q; }
  var minus = document.getElementById('pdpQtyMinus'), plus = document.getElementById('pdpQtyPlus');
  if (minus) minus.addEventListener('click', function(){ if(qtyEl){ qtyEl.value = Math.max(1, getQty() - 1); } });
  if (plus)  plus.addEventListener('click',  function(){ if(qtyEl){ qtyEl.value = getQty() + 1; } });

  // ---- Add to cart ----
  function buildItem(){
    var item = { name: NAME, price: selected.price, image: selected.image || IMG, slug: SLUG, currency: CURRENCY };
    if (selected.id){
      item.id = PID + ':' + selected.id;
      item.product_id = PID;
      item.product_variant_id = selected.id;
      item.variant_name = selected.name;
      item.name = NAME + (selected.name ? ' — ' + selected.name : '');
      if (selected.stock !== null) item.stock = selected.stock;
    } else {
      item.id = String(PID);
      @if($productStock !== null)item.stock = {{ (int) $productStock }};@endif
    }
    return item;
  }
  function addToCart(){
    if (!window.CartLS) return false;
    if (VEHICLE_FITS === false){ alert(NO_FIT_MSG); return false; }
    if (VARIANTS && VARIANTS.length && (!selected.id || (!selected.buyable && !ALLOW_OVERSELL && !IS_PREORDER))){ return false; }
    window.CartLS.add(buildItem(), getQty());
    return true;
  }
  if (addBtn){
    addBtn.addEventListener('click', function(){
      if (addToCart()){
        var lbl = document.getElementById('pdpAddLabel');
        if (lbl){ var old = lbl.textContent; lbl.textContent = ADDED; setTimeout(function(){ lbl.textContent = old; }, 1400); }
        if (window.StoreUI){ window.StoreUI.open('miniCart'); }
      }
    });
  }
  if (buyBtn){
    buyBtn.addEventListener('click', function(){
      if (!addToCart()) return;
      if (window.__LOGGED_IN__){ window.location.href = CHECKOUT_URL; }
      else if (window.StoreUI){ window.StoreUI.open('authModal'); }
    });
  }

  // ---- Tabs ----
  function activateTab(name){
    document.querySelectorAll('.pdp-tab').forEach(function(t){
      var on = t.getAttribute('data-tab') === name;
      t.classList.toggle('is-active', on);
      t.classList.toggle('border-accent-500', on);
      t.classList.toggle('border-transparent', !on);
      t.classList.toggle('text-fg-muted', !on);
      t.classList.toggle('font-medium', on);
    });
    document.querySelectorAll('.pdp-panel').forEach(function(pnl){
      pnl.classList.toggle('hidden', pnl.getAttribute('data-panel') !== name);
    });
  }
  document.querySelectorAll('.pdp-tab').forEach(function(t){
    t.addEventListener('click', function(){ activateTab(t.getAttribute('data-tab')); });
  });
  document.querySelectorAll('.js-tab-link').forEach(function(l){
    l.addEventListener('click', function(e){ e.preventDefault(); activateTab('reviews'); document.getElementById('pdpTabs').scrollIntoView({behavior:'smooth'}); });
  });

  // ---- Reviews ----
  function starStr(n){ n = Math.round(n); return '★'.repeat(n) + '☆'.repeat(5 - n); }
  function esc(s){ var d = document.createElement('div'); d.textContent = (s == null ? '' : String(s)); return d.innerHTML; }
  (function loadReviews(){
    var list = document.getElementById('pdpReviewsList');
    var summary = document.getElementById('pdpReviewsSummary');
    var empty = document.getElementById('pdpReviewsEmpty');
    fetch('/online_store/products/' + PID + '/reviews', { headers:{'Accept':'application/json'} })
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(d){
        if (!d) return;
        var cnt = document.getElementById('pdpTabReviewCount'); if (cnt) cnt.textContent = d.count;
        var meta = document.getElementById('pdpReviewMeta');
        var stars = document.getElementById('pdpStars');
        if (d.count > 0){
          if (stars) stars.textContent = starStr(d.average);
          if (meta) meta.textContent = d.average + ' · ' + d.count + ' ' + @json(__('messages.Reviews'));
          if (summary) summary.innerHTML = '<div class="flex items-center gap-4"><div class="text-5xl font-extrabold tracking-tight text-fg-primary">' + esc(d.average) + '</div><div><div class="text-warning text-lg leading-none tracking-[1px]">' + starStr(d.average) + '</div><div class="text-sm text-fg-muted mt-1.5">' + esc(d.count) + ' ' + @json(__('messages.Reviews')) + '</div></div></div>';
          if (list) list.innerHTML = d.reviews.map(function(rv){
            return '<div class="rounded-2xl border border-line-subtle bg-bg-base/60 p-4">'
              + '<div class="flex items-center gap-2 flex-wrap"><span class="text-warning tracking-[1px]">' + starStr(rv.rating) + '</span>'
              + '<span class="text-sm font-bold text-fg-primary">' + esc(rv.name) + '</span>'
              + '<span class="text-xs text-fg-muted">' + esc(rv.date || '') + '</span></div>'
              + (rv.comment ? '<div class="text-sm text-fg-secondary mt-2 leading-6">' + esc(rv.comment) + '</div>' : '')
              + '</div>';
          }).join('');
        } else if (empty){ empty.classList.remove('hidden'); }
      }).catch(function(){});
  })();

  // ---- Compare (localStorage) ----
  var CMP_KEY = 'shop.compare.v1';
  function cmpGet(){ try { return JSON.parse(localStorage.getItem(CMP_KEY) || '[]'); } catch(e){ return []; } }
  function cmpSet(a){ try { localStorage.setItem(CMP_KEY, JSON.stringify(a)); } catch(e){} }
  var cmpBtn = document.getElementById('pdpCompareBtn');
  if (cmpBtn){
    cmpBtn.addEventListener('click', function(){
      var a = cmpGet(); var id = PID;
      if (a.indexOf(id) === -1){ a.push(id); if (a.length > 4) a.shift(); }
      cmpSet(a);
      if (typeof window.showStockAlert === 'function'){ window.showStockAlert(@json(__('messages.AddedToCompare'))); }
      window.location.href = COMPARE_URL + '?ids=' + a.join(',');
    });
  }

  // ---- Copy link ----
  var copyBtn = document.getElementById('pdpCopyLink');
  if (copyBtn){
    copyBtn.addEventListener('click', function(){
      var url = copyBtn.getAttribute('data-url');
      if (navigator.clipboard){ navigator.clipboard.writeText(url); }
      if (typeof window.showStockAlert === 'function'){ window.showStockAlert(@json(__('messages.LinkCopied'))); }
    });
  }

  // ---- Image zoom ----
  if (mainImg){ mainImg.addEventListener('click', function(){ window.open(mainImg.src, '_blank'); }); }
})();
</script>
@endsection
