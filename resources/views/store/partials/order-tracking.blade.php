{{-- Phase 4 – W2-C: carrier + tracking number (+ link when the carrier has a template). Expects $order. --}}
@if($order->tracking_number || $order->carrier_name)
  <div class="rounded-2xl border border-line-subtle bg-bg-muted/50 p-4 sm:p-5 text-sm" id="order-tracking">
    <div class="flex items-center gap-2 font-bold text-fg-primary mb-3">
      <span class="w-8 h-8 rounded-xl bg-accent-500/10 text-accent-500 inline-flex items-center justify-center shrink-0"><x-store.icon name="truck" class="w-4 h-4" /></span>
      {{ __('storefront.shipment_title') }}
    </div>
    <dl class="space-y-2">
      @if($order->carrier_name)
        <div class="flex justify-between gap-3"><dt class="text-fg-muted">{{ __('storefront.carrier') }}</dt><dd class="font-semibold text-fg-primary">{{ $order->carrier_name }}</dd></div>
      @endif
      @if($order->tracking_number)
        <div class="flex justify-between gap-3"><dt class="text-fg-muted">{{ __('storefront.tracking_number') }}</dt><dd class="font-semibold text-fg-primary tabular-nums" dir="ltr">{{ $order->tracking_number }}</dd></div>
      @endif
    </dl>
    @if($order->tracking_url)
      <a class="btn btn-secondary btn-sm mt-4" href="{{ $order->tracking_url }}" target="_blank" rel="noopener nofollow">
        {{ __('storefront.track_shipment') }}<x-store.icon name="external" class="w-4 h-4" />
      </a>
    @endif
  </div>
@endif
