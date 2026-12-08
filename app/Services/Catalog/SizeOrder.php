<?php

namespace App\Services\Catalog;

/**
 * Clothing sizes in the order shoppers expect (XS, S, M, L, XL…), then
 * numeric sizes from small to large (38, 40, 42…). Anything else keeps the
 * order it came in, after those.
 */
class SizeOrder
{
    private const KNOWN = [
        'XXXS', '3XS', 'XXS', '2XS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', 'XXXL', '3XL',
        'XXXXL', '4XL', 'XXXXXL', '5XL', '6XL', '7XL', '8XL',
    ];

    /**
     * @param  array<int, string>  $sizes
     * @return array<int, string>
     */
    public static function sort(array $sizes): array
    {
        $rank = function (string $size) {
            $known = array_search(mb_strtoupper(str_replace([' ', '-'], '', $size)), self::KNOWN, true);
            if ($known !== false) {
                return [0, $known];
            }

            return is_numeric($size) ? [1, (float) $size] : [2, 0];
        };
        $indexed = array_map(null, array_values($sizes), array_keys(array_values($sizes)));
        usort($indexed, function ($a, $b) use ($rank) {
            [$ga, $va] = $rank((string) $a[0]);
            [$gb, $vb] = $rank((string) $b[0]);

            return [$ga, $va, $a[1]] <=> [$gb, $vb, $b[1]];
        });

        return array_column($indexed, 0);
    }
}
