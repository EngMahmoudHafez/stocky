<?php

namespace App\Services;

use App\Models\StoreSetting;

/**
 * Public storefront URLs (W2-C). Absolute links for emails, sitemap and
 * WhatsApp go through StoreSetting::storeUrl() so they use the custom store
 * domain when one is set (and APP_URL from the scheduler).
 */
class StoreUrls
{
    /** Path of a product page, relative to the site root. */
    public static function productPath(object $product): string
    {
        return 'online_store/product/'.(int) $product->id;
    }

    /** Absolute (canonical-base) URL of a product page. */
    public static function productUrl(object $product, ?StoreSetting $s = null): string
    {
        $s ??= StoreSetting::first() ?: new StoreSetting;

        return $s->storeUrl(self::productPath($product));
    }
}
