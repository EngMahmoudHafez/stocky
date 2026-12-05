{{-- "Request a Quotation" modal for service / classified-ad products.
     Opened via window.openQuoteRequest({id, name}) from product cards / quick-view. --}}
<div id="quote-request" class="qr-root hidden" role="dialog" aria-modal="true" aria-label="{{ __('messages.RequestQuotation') }}">
  <div class="qr-overlay" data-qr-close></div>
  <div class="qr-card">
    <button type="button" class="qr-close" data-qr-close aria-label="{{ __('messages.Close') }}"><x-store.icon name="x" class="w-5 h-5" /></button>
    <div class="qr-body">
      <span class="qr-icon" aria-hidden="true"><x-store.icon name="mail" class="w-5 h-5" /></span>
      <h3 class="qr-title">{{ __('messages.RequestQuotation') }}</h3>
      <div id="qr-product" class="text-sm text-fg-muted mb-5"></div>

      <form id="qr-form" class="space-y-4">
        <input type="hidden" id="qr-product-id">
        <div>
          <label class="form-label">{{ __('messages.FullName') }} *</label>
          <input type="text" id="qr-name" class="input" required
                 value="{{ optional(auth('store')->user()?->client)->name }}">
        </div>
        <div class="grid md:grid-cols-2 gap-3">
          <div>
            <label class="form-label">{{ __('messages.Email') }} *</label>
            <input type="email" id="qr-email" class="input" required
                   value="{{ optional(auth('store')->user())->email }}">
          </div>
          <div>
            <label class="form-label">{{ __('messages.Phone') }}</label>
            <input type="tel" id="qr-phone" class="input"
                   value="{{ optional(auth('store')->user()?->client)->phone }}">
          </div>
        </div>
        <div>
          <label class="form-label">{{ __('messages.Quantity') }}</label>
          <input type="number" id="qr-qty" class="input" min="0" step="any">
        </div>
        <div>
          <label class="form-label">{{ __('messages.Message') }}</label>
          <textarea id="qr-message" class="textarea" rows="3" placeholder="{{ __('messages.QuoteMessagePlaceholder') }}"></textarea>
        </div>
        <button type="submit" class="btn btn-primary btn-lg btn-block">{{ __('messages.SendRequest') }}</button>
        <div id="qr-msg" class="text-xs text-center"></div>
      </form>
    </div>
  </div>
</div>

{{-- Styles (.qr-*) are in resources/css/storefront.css; behaviour in the cached storefront
     bundle (resources/src/storefront/overlays.js). This is its per-request data. --}}
@php
  $storeQuoteCfg = [
    'url' => route('store.quote.request'),
    't' => ['product' => __('messages.Product'), 'networkError' => __('messages.NetworkError')],
  ];
@endphp
<script>window.__STORE_QUOTE__ = {!! json_encode($storeQuoteCfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};</script>
