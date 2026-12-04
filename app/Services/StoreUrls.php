<?php

namespace App\Services;

use App\Models\Language;
use App\Models\StoreSetting;

/**
 * Public storefront URLs (W2-C). Absolute links for emails, sitemap and
 * WhatsApp go through StoreSetting::storeUrl() so they use the custom store
 * domain when one is set (and APP_URL from the scheduler).
 *
 * Readable URLs: /online_store/product/{id}-{slug} and
 * /online_store/category/{id}-{slug}. The slug keeps Arabic letters
 * (Google indexes them; browsers show them decoded). The id is what is
 * looked up, so a renamed product still resolves and 301s to its new slug.
 *
 * One URL per language: the store's default language is the plain URL,
 * the other one carries ?lang=xx (hreflang alternates + canonical).
 */
class StoreUrls
{
    /** Unicode-preserving slug: letters/digits joined by "-", Arabic diacritics and tatweel dropped. */
    public static function slug(?string $text): string
    {
        $t = preg_replace('/[\p{Mn}\x{0640}]+/u', '', (string) $text) ?? '';
        $t = mb_strtolower($t, 'UTF-8');
        $t = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $t) ?? '', '-');
        if (mb_strlen($t) > 70) {
            $t = rtrim(mb_substr($t, 0, 70), '-');
        }

        return $t;
    }

    /** "{id}-{slug}" (or just the id when the name has no letters/digits). Decoded form, for route(). */
    public static function idSlug(object $model, ?string $name = null): string
    {
        $slug = self::slug($name ?? ($model->name ?? ''));

        return $slug === '' ? (string) (int) $model->id : (int) $model->id.'-'.$slug;
    }

    /** Route parameter for store.product.show. */
    public static function productParam(object $product): string
    {
        return self::idSlug($product);
    }

    /** Route parameter for store.category.show. */
    public static function categoryParam(object $category): string
    {
        return self::idSlug($category);
    }

    /** Path of a product page, relative to the site root (percent-encoded). */
    public static function productPath(object $product): string
    {
        return 'online_store/product/'.rawurlencode(self::productParam($product));
    }

    /** Path of a category page, relative to the site root (percent-encoded). */
    public static function categoryPath(object $category): string
    {
        return 'online_store/category/'.rawurlencode(self::categoryParam($category));
    }

    /** Absolute (canonical-base) URL of a product page. */
    public static function productUrl(object $product, ?StoreSetting $s = null): string
    {
        $s ??= StoreSetting::first() ?: new StoreSetting;

        return $s->storeUrl(self::productPath($product));
    }

    /** Absolute (canonical-base) URL of a category page. */
    public static function categoryUrl(object $category, ?StoreSetting $s = null): string
    {
        $s ??= StoreSetting::first() ?: new StoreSetting;

        return $s->storeUrl(self::categoryPath($category));
    }

    /** The language served on plain (no ?lang=) store URLs. */
    public static function defaultLocale(?StoreSetting $s = null): string
    {
        $s ??= StoreSetting::first();
        if ($s && in_array($s->language, Language::SUPPORTED_LOCALES, true)) {
            return $s->language;
        }
        $cfg = config('app.locale');

        return in_array($cfg, Language::SUPPORTED_LOCALES, true) ? $cfg : 'en';
    }

    /**
     * hreflang alternates for a canonical URL: every supported locale plus
     * x-default. The default locale (and x-default) is the plain URL, the
     * others add ?lang=xx.
     *
     * @return array<string, string>
     */
    public static function languageAlternates(string $url, ?StoreSetting $s = null): array
    {
        $base = self::withoutQueryParam($url, 'lang');
        $default = self::defaultLocale($s);
        $out = [];
        foreach (Language::SUPPORTED_LOCALES as $locale) {
            $out[$locale] = $locale === $default ? $base : self::withQueryParam($base, 'lang', $locale);
        }
        $out['x-default'] = $base;

        return $out;
    }

    /** Link for the language switcher: the current page in another language. */
    public static function switchLanguageUrl(string $locale): string
    {
        $req = request();
        if (! $req->isMethod('GET')) {
            return self::withQueryParam($req->url(), 'lang', $locale);
        }
        // A category page carries its id in the path; the internal ?category= is not part of its URL.
        $query = \Illuminate\Support\Arr::except($req->query(), $req->routeIs('store.category.show') ? ['category', 'lang'] : ['lang']);
        $query['lang'] = $locale;

        return $req->url().'?'.http_build_query($query);
    }

    public static function withQueryParam(string $url, string $key, string $value): string
    {
        $url = self::withoutQueryParam($url, $key);

        return $url.(str_contains($url, '?') ? '&' : '?').rawurlencode($key).'='.rawurlencode($value);
    }

    public static function withoutQueryParam(string $url, string $key): string
    {
        $parts = explode('?', $url, 2);
        if (count($parts) < 2) {
            return $url;
        }
        [$path, $query] = $parts;
        $fragment = '';
        if (($hash = strpos($query, '#')) !== false) {
            $fragment = substr($query, $hash);
            $query = substr($query, 0, $hash);
        }
        $kept = array_filter(explode('&', $query), function ($pair) use ($key) {
            return $pair !== '' && rawurldecode(explode('=', $pair, 2)[0]) !== $key;
        });

        return $path.($kept ? '?'.implode('&', $kept) : '').$fragment;
    }
}
