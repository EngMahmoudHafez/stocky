@component('mail::message')
<div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" style="text-align: {{ app()->getLocale() === 'ar' ? 'right' : 'left' }};">

# {{ __('storefront.shipped_mail_title') }}

{{ __('storefront.shipped_mail_body', ['ref' => $order->ref, 'store' => $storeName]) }}

@if($order->carrier_name)
**{{ __('storefront.carrier') }}:** {{ $order->carrier_name }}
@endif

@if($order->tracking_number)
**{{ __('storefront.tracking_number') }}:** {{ $order->tracking_number }}
@endif

</div>

@if($order->tracking_url)
@component('mail::button', ['url' => $order->tracking_url])
{{ __('storefront.track_shipment') }}
@endcomponent
@elseif($lookupUrl)
@component('mail::button', ['url' => $lookupUrl])
{{ __('storefront.lookup_title') }}
@endcomponent
@endif

{{ $storeName }}
@endcomponent
