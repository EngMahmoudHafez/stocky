<?php

namespace App\Http\Middleware;

use App\Models\Language;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Phase 4 – W2-C (storefront): per-URL language. ?lang=ar|en serves the
 * page in that language (so search engines can index each language at its
 * own URL, see hreflang in the store layout) and remembers the choice for
 * the visitor, which makes it the language switcher too.
 *
 * Attached last in the online-store route group, after SetLocale and
 * EnsureStoreEnabled have picked the session / store default.
 */
class StoreLocaleFromQuery
{
    public function handle(Request $request, Closure $next)
    {
        $lang = $request->query('lang');
        if (is_string($lang) && in_array($lang, Language::SUPPORTED_LOCALES, true)) {
            app()->setLocale($lang);
            if ($request->hasSession()) {
                $request->session()->put('locale', $lang);
            }
            Cookie::queue('locale', $lang, 60 * 24 * 365, '/');
        }

        return $next($request);
    }
}
