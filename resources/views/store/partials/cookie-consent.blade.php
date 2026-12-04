{{-- Cookie consent popup with granular preferences. Persists choice in the
     `cookie_consent` cookie (1 year) and exposes window.cookieConsent for other
     scripts to gate analytics/marketing before they load. --}}
<div id="cookie-consent" role="dialog" aria-modal="false" aria-label="{{ __('messages.CookieConsentTitle') }}"
     class="cc-root hidden fixed z-[10050] inset-x-3 sm:inset-x-auto sm:start-6 sm:w-[24rem] bottom-[calc(env(safe-area-inset-bottom,0px)+5rem)] lg:bottom-6">
  <div class="cc-card rounded-3xl border border-line-subtle bg-bg-elevated shadow-lg p-5">
    <div class="cc-main">
      <div class="flex items-start gap-3">
        <span class="shrink-0 w-10 h-10 rounded-2xl bg-accent-500/10 text-accent-500 dark:bg-accent-500/40 dark:text-fg-primary inline-flex items-center justify-center" aria-hidden="true">
          <x-store.icon name="shield-check" class="w-5 h-5" />
        </span>
        <div class="min-w-0">
          <h4 class="cc-title text-sm font-extrabold text-fg-primary m-0">{{ __('messages.CookieConsentTitle') }}</h4>
          <p class="cc-text text-xs leading-5 text-fg-secondary mt-1 m-0">{{ __('messages.CookieConsentText') }}</p>
        </div>
      </div>

      {{-- Preferences (hidden until "Customize") --}}
      <div id="cc-prefs" class="cc-prefs hidden mt-4 space-y-2 max-h-[40vh] overflow-y-auto">
        <label class="cc-pref flex items-center justify-between gap-3 rounded-2xl border border-line-subtle bg-bg-base px-3.5 py-2.5 cursor-not-allowed">
          <span class="flex flex-col min-w-0">
            <strong class="text-sm font-semibold text-fg-primary">{{ __('messages.CookieNecessary') }}</strong>
            <small class="text-[11px] leading-4 text-fg-muted">{{ __('messages.CookieNecessaryHelp') }}</small>
          </span>
          <input type="checkbox" class="checkbox w-[18px] h-[18px] shrink-0" checked disabled>
        </label>
        <label class="cc-pref flex items-center justify-between gap-3 rounded-2xl border border-line-subtle bg-bg-base px-3.5 py-2.5 cursor-pointer">
          <span class="flex flex-col min-w-0">
            <strong class="text-sm font-semibold text-fg-primary">{{ __('messages.CookieAnalytics') }}</strong>
            <small class="text-[11px] leading-4 text-fg-muted">{{ __('messages.CookieAnalyticsHelp') }}</small>
          </span>
          <input type="checkbox" id="cc-analytics" class="checkbox w-[18px] h-[18px] shrink-0">
        </label>
        <label class="cc-pref flex items-center justify-between gap-3 rounded-2xl border border-line-subtle bg-bg-base px-3.5 py-2.5 cursor-pointer">
          <span class="flex flex-col min-w-0">
            <strong class="text-sm font-semibold text-fg-primary">{{ __('messages.CookieMarketing') }}</strong>
            <small class="text-[11px] leading-4 text-fg-muted">{{ __('messages.CookieMarketingHelp') }}</small>
          </span>
          <input type="checkbox" id="cc-marketing" class="checkbox w-[18px] h-[18px] shrink-0">
        </label>
      </div>
    </div>

    <div class="cc-actions mt-4 grid grid-cols-2 gap-2">
      <button type="button" class="btn btn-secondary btn-sm" id="cc-reject">{{ __('messages.CookieRejectAll') }}</button>
      <button type="button" class="btn btn-secondary btn-sm" id="cc-customize">{{ __('messages.CookieCustomize') }}</button>
      <button type="button" class="btn btn-secondary btn-sm hidden col-span-2" id="cc-save">{{ __('messages.CookieSave') }}</button>
      <button type="button" class="btn btn-primary btn-sm col-span-2" id="cc-accept">{{ __('messages.CookieAcceptAll') }}</button>
    </div>
  </div>
</div>

{{-- Banner behaviour + window.openCookieSettings live in the cached storefront bundle
     (resources/src/storefront/overlays.js). window.cookieConsent stays here so scripts that
     run at parse time (e.g. the store's custom JS below) can gate on it before the bundle runs. --}}
<script>window.cookieConsent=(function(){try{var m=document.cookie.match(/(?:^|; )cookie_consent=([^;]*)/);return m?JSON.parse(decodeURIComponent(m[1])):null}catch(e){return null}})();</script>
