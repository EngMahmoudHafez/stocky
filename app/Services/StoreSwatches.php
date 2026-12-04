<?php

namespace App\Services;

/**
 * Colour swatches on the product page (W2-C). Variants only carry a colour
 * NAME, so the hex comes from the store settings map (store_settings
 * .color_swatches, {"كحلي": "#1f2a44", ...}) and then from a built-in list
 * of common Arabic / English colour names. Unknown names get no hex and the
 * page falls back to the variant image, then to a labelled chip.
 */
class StoreSwatches
{
    private const BUILT_IN = [
        'اسود' => '#111111', 'black' => '#111111',
        'ابيض' => '#ffffff', 'white' => '#ffffff', 'اوف وايت' => '#f5f1e6', 'off white' => '#f5f1e6',
        'احمر' => '#c62828', 'red' => '#c62828',
        'ازرق' => '#1e5bc6', 'blue' => '#1e5bc6',
        'كحلي' => '#1f2a44', 'navy' => '#1f2a44',
        'لبني' => '#8fc1e8', 'سماوي' => '#5bb8e8', 'light blue' => '#8fc1e8', 'sky blue' => '#5bb8e8',
        'رمادي' => '#8a8d91', 'رصاصي' => '#8a8d91', 'gray' => '#8a8d91', 'grey' => '#8a8d91',
        'فحمي' => '#36393d', 'charcoal' => '#36393d',
        'بيج' => '#d9c7a7', 'beige' => '#d9c7a7',
        'بني' => '#6b4423', 'brown' => '#6b4423',
        'جملي' => '#c19a6b', 'كاميل' => '#c19a6b', 'camel' => '#c19a6b',
        'كافيه' => '#8b6b4f', 'cafe' => '#8b6b4f',
        'اخضر' => '#2e7d32', 'green' => '#2e7d32',
        'زيتي' => '#5b6b2f', 'olive' => '#5b6b2f',
        'منت' => '#a8e6cf', 'mint' => '#a8e6cf',
        'اصفر' => '#f2c94c', 'yellow' => '#f2c94c',
        'مستردي' => '#d4a017', 'mustard' => '#d4a017',
        'برتقالي' => '#ef7d22', 'orange' => '#ef7d22',
        'وردي' => '#f4a6c1', 'بمبي' => '#f4a6c1', 'pink' => '#f4a6c1',
        'فوشيا' => '#d6247a', 'fuchsia' => '#d6247a',
        'بنفسجي' => '#6a3d9a', 'موف' => '#9b7bb8', 'purple' => '#6a3d9a', 'mauve' => '#9b7bb8',
        'نبيتي' => '#6d1a2a', 'burgundy' => '#6d1a2a', 'maroon' => '#6d1a2a',
        'فضي' => '#c0c0c0', 'silver' => '#c0c0c0',
        'ذهبي' => '#d4af37', 'gold' => '#d4af37',
        'تركواز' => '#30b5b0', 'turquoise' => '#30b5b0',
    ];

    /** Lower-cased, Arabic letters unified, leading "ال" dropped. */
    public static function key(string $name): string
    {
        $k = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
        $k = strtr($k, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ـ' => '']);
        if (mb_substr($k, 0, 2) === 'ال' && mb_strlen($k) > 4) {
            $k = mb_substr($k, 2);
        }

        return $k;
    }

    public static function validHex($hex): ?string
    {
        $hex = strtolower(trim((string) $hex));
        if (preg_match('/^#[0-9a-f]{3}$/', $hex)) {
            $hex = '#'.$hex[1].$hex[1].$hex[2].$hex[2].$hex[3].$hex[3];
        }

        return preg_match('/^#[0-9a-f]{6}$/', $hex) ? $hex : null;
    }

    /**
     * Clean an admin-supplied map: keys trimmed (max 100), values valid hex.
     *
     * @return array<string,string>
     */
    public static function sanitize($map): array
    {
        if (is_string($map)) {
            $map = json_decode($map, true);
        }
        $out = [];
        foreach ((array) $map as $name => $hex) {
            // Also accept [{name, hex}] rows from the settings editor.
            if (is_array($hex)) {
                [$name, $hex] = [$hex['name'] ?? '', $hex['hex'] ?? ''];
            }
            $name = trim((string) $name);
            $hex = self::validHex($hex);
            if ($name !== '' && mb_strlen($name) <= 100 && $hex) {
                $out[$name] = $hex;
            }
        }

        return array_slice($out, 0, 300, true);
    }

    /** Hex for a colour name: store map first, then the built-in list. */
    public static function hexFor(?string $name, $storeMap = null): ?string
    {
        $key = self::key((string) $name);
        if ($key === '') {
            return null;
        }
        foreach (self::sanitize($storeMap) as $n => $hex) {
            if (self::key($n) === $key) {
                return $hex;
            }
        }

        return self::BUILT_IN[$key] ?? null;
    }
}
