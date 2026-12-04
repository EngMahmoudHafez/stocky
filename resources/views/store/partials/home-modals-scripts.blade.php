@php
  $currency = $currency ?? (isset($s) ? ($s->currency_code ?? '$') : '$');
  $nlBtn    = $nlBtn ?? __('messages.Subscribe');
@endphp

{{-- Quick View dialog --}}
<div id="quickViewModal" x-data="dialog()" @keydown.window="onEsc">
  <div x-show="isOpen" x-cloak class="fixed inset-0 z-[70] flex items-center justify-center p-4">
    <div x-show="isOpen" x-transition.opacity class="dialog-backdrop" @click="close"></div>
    <div x-show="isOpen"
         x-transition:enter="transition ease-smooth duration-base"
         x-transition:enter-start="opacity-0 translate-y-4 scale-95"
         x-transition:enter-end="opacity-100 translate-y-0 scale-100"
         class="dialog-panel dialog-lg rounded-3xl shadow-lg" role="dialog" aria-modal="true">
      <div class="grid grid-cols-1 lg:grid-cols-2 max-h-[calc(100vh-2rem)] overflow-y-auto">
        <div class="bg-bg-muted">
          <div class="relative min-h-[300px] lg:h-[min(560px,calc(100vh-2rem))] lg:sticky lg:top-0 flex items-center justify-center overflow-hidden">
            <img id="qvImg" src="" alt="" class="max-w-full max-h-[70vh] object-contain transition-transform duration-fast" style="cursor: zoom-in;">
            <div id="qvGalleryThumbs" class="hidden absolute bottom-3 inset-x-3 flex-wrap gap-1.5 justify-center p-1.5 rounded-2xl bg-bg-surface/85 backdrop-blur border border-line-subtle z-[2]"></div>
          </div>
        </div>
        <div class="p-5 sm:p-7 flex flex-col">
          <div class="flex items-start justify-between gap-3 mb-3">
            <h3 id="qvTitle" class="text-xl sm:text-2xl font-extrabold tracking-tight leading-tight text-fg-primary">—</h3>
            <button type="button" class="btn btn-secondary btn-icon shrink-0 -mt-1 -me-1" @click="close" aria-label="{{ __('messages.Close') }}">
              <x-store.icon name="x" class="w-5 h-5" />
            </button>
          </div>
          <div id="qvPrice" class="price text-2xl font-extrabold tracking-tight mb-3">—</div>
          <div id="qvDelivery" class="hidden items-center gap-1 mb-3 text-sm text-fg-muted"></div>
          <div id="qvRating" class="hidden items-center gap-2 mb-3 text-sm"></div>
          <div id="qvDesc" class="text-sm leading-7 text-fg-secondary mb-5 max-h-60 overflow-auto">—</div>
          <div id="qvReviews" class="hidden mb-5 max-h-52 overflow-auto border-t border-line-subtle pt-4"></div>
          <div id="qvVariantWrap" class="hidden mb-5">
            <div class="text-sm font-semibold text-fg-primary mb-2.5">{{ __('messages.ChooseVariant') }}</div>
            <ul id="qvVariantList" class="divide-y divide-line-subtle border border-line-subtle rounded-2xl overflow-hidden overflow-y-auto max-h-72 mb-2"></ul>
            <div id="qvSelectedInfo" class="text-xs text-fg-muted">—</div>
          </div>
          <button type="button" id="qvAddBtn" class="btn btn-primary btn-lg btn-block">
            <x-store.icon name="cart" class="w-4 h-4" />{{ __('messages.AddToCart') }}
          </button>
          <button type="button" id="qvWishlistBtn" class="js-wishlist-toggle btn btn-secondary btn-block mt-2.5" data-product-id="" aria-pressed="false">
            <x-store.icon name="heart" class="w-4 h-4" /><span>{{ __('messages.AddToWishlist') }}</span>
          </button>
          <button type="button" id="qvQuoteBtn" class="btn btn-primary btn-lg btn-block js-request-quote hidden">
            <x-store.icon name="mail" class="w-4 h-4" />{{ __('messages.RequestQuotation') }}
          </button>
          <div id="qvStatus" class="text-xs text-fg-muted mt-3 min-h-[1rem]"></div>
        </div>
      </div>
    </div>
  </div>
</div>

{{-- Variant Picker dialog --}}
<div id="variantPickerModal" x-data="dialog()" @keydown.window="onEsc">
  <div x-show="isOpen" x-cloak class="fixed inset-0 z-[70] flex items-center justify-center p-4">
    <div x-show="isOpen" x-transition.opacity class="dialog-backdrop" @click="close"></div>
    <div x-show="isOpen"
         x-transition:enter="transition ease-smooth duration-base"
         x-transition:enter-start="opacity-0 translate-y-4 scale-95"
         x-transition:enter-end="opacity-100 translate-y-0 scale-100"
         class="dialog-panel dialog-md rounded-3xl shadow-lg" role="dialog" aria-modal="true">
      <div class="flex items-center justify-between gap-3 px-5 sm:px-6 pt-5 pb-4 border-b border-line-subtle">
        <div class="min-w-0">
          <h5 class="text-xs font-semibold text-fg-muted">{{ __('messages.ChooseVariant') }}</h5>
          <div id="vpProductTitle" class="text-lg font-extrabold tracking-tight text-fg-primary truncate">—</div>
        </div>
        <button type="button" class="btn btn-secondary btn-icon shrink-0" @click="close" aria-label="{{ __('messages.Close') }}">
          <x-store.icon name="x" class="w-5 h-5" />
        </button>
      </div>
      <div class="p-5 sm:p-6">
        <ul id="vpVariantList" class="divide-y divide-line-subtle border border-line-subtle rounded-2xl overflow-hidden mb-5 max-h-[50vh] overflow-y-auto"></ul>
        <div class="flex items-center justify-between gap-3 flex-wrap">
          <div id="vpSelectedInfo" class="text-xs text-fg-muted">—</div>
          <button type="button" id="vpConfirmBtn" class="btn btn-primary" disabled>
            <x-store.icon name="cart" class="w-4 h-4" />{{ __('messages.AddToCart') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

{{-- Behaviour (quick view, variant picker, wishlist, newsletter) lives in the cached
     storefront bundle (resources/src/storefront/catalog.js); this is its per-request data. --}}
@php
  $storeCatalogCfg = [
    'noImage' => asset('images/products/no-image.png'),
    'currency' => $currency,
    'newsletterUrl' => route('newsletter.subscribe'),
    't' => [
      'outOfStock' => __('messages.OutOfStock'),
      'preorderNow' => __('messages.PreOrderNow'),
      'addToCart' => __('messages.AddToCart'),
      'selectVariant' => __('messages.SelectVariant'),
      'reviews' => __('messages.Reviews'),
      'estimatedDelivery' => __('messages.EstimatedDelivery'),
      'inWishlist' => __('messages.InWishlist'),
      'addToWishlist' => __('messages.AddToWishlist'),
      'newsletterThanks' => __('messages.NewsletterThanks'),
      'newsletterFailed' => __('messages.NewsletterFailed'),
      'networkErrorTryAgain' => __('messages.NetworkErrorTryAgain'),
    ],
  ];
@endphp
<script>window.__STORE_CATALOG__ = {!! json_encode($storeCatalogCfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};</script>
