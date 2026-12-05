{{-- Admin-managed marketing popups (announcement / subscription / sale).
     Renders every running popup as JSON; a small controller shows the first
     one the visitor hasn't dismissed (per its frequency) using its trigger. --}}
@php $storePopups = \App\Models\StorePopup::running()->get(); @endphp

@if($storePopups->isNotEmpty())
@php
  $popupData = $storePopups->map(fn ($p) => [
    'id' => $p->id,
    'title' => $p->title,
    'message' => $p->message,
    'type' => $p->type,
    'image_url' => $p->image ? asset($p->image) : null,
    'cta_label' => $p->cta_label,
    'cta_url' => $p->cta_url,
    'trigger' => $p->trigger,
    'delay_seconds' => (int) $p->delay_seconds,
    'frequency' => $p->frequency,
  ])->values();
@endphp

<div id="store-popup" class="sp-root hidden" role="dialog" aria-modal="true" aria-label="{{ __('messages.Message') }}">
  <div class="sp-overlay" data-sp-close></div>
  <div class="sp-card">
    <button type="button" class="sp-close" data-sp-close aria-label="{{ __('messages.Close') }}"><x-store.icon name="x" class="w-5 h-5" /></button>
    <img id="sp-image" class="sp-image hidden" src="" alt="">
    <div class="sp-body">
      <h3 id="sp-title" class="sp-title"></h3>
      <p id="sp-message" class="sp-message"></p>

      {{-- Subscription form (subscription type) --}}
      <form id="sp-sub-form" class="sp-sub hidden">
        <input type="email" id="sp-sub-email" class="input rounded-full text-center" placeholder="{{ __('messages.EmailPlaceholder') }}" required>
        <button type="submit" class="btn btn-primary btn-lg">{{ __('messages.Subscribe') }}</button>
        <div id="sp-sub-msg" class="text-xs mt-1"></div>
      </form>

      {{-- CTA button (announcement / sale) --}}
      <a id="sp-cta" class="btn btn-primary btn-lg btn-block hidden" href="#"></a>
    </div>
  </div>
</div>

{{-- Styles (.sp-*) are in resources/css/storefront.css; behaviour in the cached storefront
     bundle (resources/src/storefront/overlays.js). This is its per-request data. --}}
@php
  $storePopupsCfg = [
    'popups' => $popupData,
    'subscribeUrl' => route('newsletter.subscribe'),
    't' => ['subscribed' => __('messages.SubscribedThankYou'), 'networkError' => __('messages.NetworkError')],
  ];
@endphp
<script>window.__STORE_POPUPS__ = {!! json_encode($storePopupsCfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!};</script>
@endif
