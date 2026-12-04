{{-- Phase 4 – W2-C: carrier + tracking number (+ link when the carrier has a template). Expects $order. --}}
@if($order->tracking_number || $order->carrier_name)
  <div class="rounded-lg border border-line-subtle p-3 text-sm space-y-1" id="order-tracking">
    <div class="font-semibold">{{ __('storefront.shipment_title') }}</div>
    @if($order->carrier_name)
      <div class="flex justify-between gap-3"><span class="text-fg-muted">{{ __('storefront.carrier') }}</span><span>{{ $order->carrier_name }}</span></div>
    @endif
    @if($order->tracking_number)
      <div class="flex justify-between gap-3"><span class="text-fg-muted">{{ __('storefront.tracking_number') }}</span><span dir="ltr">{{ $order->tracking_number }}</span></div>
    @endif
    @if($order->tracking_url)
      <a class="btn btn-outline btn-sm mt-2" href="{{ $order->tracking_url }}" target="_blank" rel="noopener nofollow">{{ __('storefront.track_shipment') }}</a>
    @endif
  </div>
@endif
