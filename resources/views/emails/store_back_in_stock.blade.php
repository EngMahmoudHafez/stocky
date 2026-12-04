@component('mail::message')
<div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" style="text-align: {{ app()->getLocale() === 'ar' ? 'right' : 'left' }};">

# {{ __('storefront.notify_mail_title') }}

{{ __('storefront.notify_mail_body', ['product' => $productName, 'store' => $storeName]) }}

</div>

@component('mail::button', ['url' => $productUrl])
{{ __('storefront.notify_mail_button') }}
@endcomponent

<div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" style="font-size: 12px; color: #888;">
{{ __('storefront.notify_mail_footer') }}
</div>

{{ $storeName }}
@endcomponent
