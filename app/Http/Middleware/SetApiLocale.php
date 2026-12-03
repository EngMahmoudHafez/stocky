<?php

namespace App\Http\Middleware;

use App\Models\Language;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * API requests used to run in config('app.locale') = 'en' (SetLocale only
 * runs on the web group), so every server message — stock errors, validation,
 * "open the shift first" — reached Arabic users in English. The SPA now sends
 * its current language in X-Locale; Accept-Language and the locale cookie are
 * fallbacks.
 */
class SetApiLocale
{
    public function handle(Request $request, Closure $next)
    {
        $candidates = [
            $request->header('X-Locale'),
            substr((string) $request->header('Accept-Language'), 0, 2),
            $request->cookie('locale'),
        ];

        foreach ($candidates as $locale) {
            $locale = strtolower(trim((string) $locale));
            if ($locale !== '' && in_array($locale, Language::SUPPORTED_LOCALES, true)) {
                App::setLocale($locale);
                break;
            }
        }

        return $next($request);
    }
}
