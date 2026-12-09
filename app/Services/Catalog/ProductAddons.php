<?php

namespace App\Services\Catalog;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * Business-type add-ons («نوع النشاط»): which groups of specialist product
 * fields the shop sees. Visibility only: switching one off hides the fields
 * in the product form and the online store but never changes saved data.
 *
 * Clothing and electronics live in settings.product_addons, where a missing
 * key means on, so a shop that never chose keeps every field. Pharmacy is
 * the existing pharmacy_mode switch and auto parts the vehicle fitment one.
 */
class ProductAddons
{
    /** Keys stored in settings.product_addons. */
    public const KEYS = ['clothing', 'electronics'];

    /** @return array{clothing: bool, electronics: bool, pharmacy: bool, auto_parts: bool} */
    public static function all(?Setting $setting = null): array
    {
        $setting ??= Setting::query()->first();
        $stored = Schema::hasColumn('settings', 'product_addons') ? (array) ($setting?->product_addons ?? []) : [];

        $addons = [];
        foreach (self::KEYS as $key) {
            $addons[$key] = ($stored[$key] ?? true) !== false;
        }
        $addons['pharmacy'] = (bool) ($setting?->pharmacy_mode ?? false);
        $addons['auto_parts'] = (bool) ($setting?->vehicle_fitment_enabled ?? false);

        return $addons;
    }

    public static function on(string $key): bool
    {
        return self::all()[$key] ?? true;
    }

    /** Keeps the known keys as booleans; anything else is dropped. */
    public static function clean(mixed $input): ?array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input)) {
            return null;
        }
        $clean = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $clean;
    }
}
