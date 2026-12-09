<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One barcode = one thing on the shelf. A product code and every variant
 * (color / size) code is scanned at the till, so a code may belong to only
 * ONE live product or variant across both tables. Soft-deleted rows do not
 * block a code (same as before).
 *
 * Equality is the database's (codes columns are case-insensitive and ignore
 * trailing spaces), so "abc" and "ABC " are the same code here too.
 *
 * Pack barcodes (box, carton…) are scanned too, so they share the rule: a
 * pack barcode may not be any live product / variant code or another pack's
 * barcode, and a product / variant code may not be another product's pack
 * barcode.
 *
 * Used by ProductsController store/update validation; the unique indexes on
 * products.active_code / product_variants.active_code / product_packs.
 * active_barcode back it up at DB level (migrations 2026_12_07_200002 and
 * 2026_12_12_100005).
 */
final class ProductCodes
{
    /**
     * Errors for the product's own code.
     *
     * @return string[]
     */
    public static function productCodeErrors(string $code, ?int $productId): array
    {
        $errors = [];
        if (self::liveProducts([$code], $productId)) {
            $errors[] = self::msg("الكود {$code} مستخدم لصنف تاني.", "Code {$code} is already used by another product.");
        }
        if (self::liveVariants([$code], $productId)) {
            $errors[] = self::msg("الكود {$code} مستخدم باركود لمتغير في صنف تاني.", "Code {$code} is already used by a variant of another product.");
        }
        if (self::livePacks([$code], $productId)) {
            $errors[] = self::msg("الكود {$code} مستخدم باركود لعبوة في صنف تاني.", "Code {$code} is already used by a pack of another product.");
        }

        return $errors;
    }

    /**
     * Errors for the variant codes of a variant product (store: $productId null).
     *
     * @param  array<int, array>  $variants  request variants (code, optional id)
     * @return string[]
     */
    public static function variantCodeErrors(array $variants, string $productCode, ?int $productId): array
    {
        $codes = array_values(array_filter(array_map(fn ($v) => trim((string) ($v['code'] ?? '')), $variants), 'strlen'));
        if (! $codes) {
            return [];
        }
        $errors = [];

        $seen = [];
        $repeated = [];
        foreach ($codes as $code) {
            $key = self::key($code);
            isset($seen[$key]) ? $repeated[$key] = $code : $seen[$key] = true;
        }
        if ($repeated) {
            $errors[] = self::msg('فيه كود متكرر في الألوان/المقاسات: '.implode('، ', $repeated).'.', 'Duplicate codes in the variants: '.implode(', ', $repeated).'.');
        }

        $productKey = self::key($productCode);
        foreach ($variants as $variant) {
            $code = trim((string) ($variant['code'] ?? ''));
            if ($code !== '' && self::key($code) === $productKey && ! self::legacySameCode($productId, $productCode, $variant)) {
                $errors[] = self::msg("كود اللون/المقاس {$code} هو نفس كود الصنف. خلّي لكل واحد كود مختلف.", "Variant code {$code} is the same as the product code.");
            }
        }

        $taken = array_unique(array_merge(self::liveVariants($codes, $productId), self::liveProducts($codes, $productId), self::livePacks($codes, $productId)));
        if ($taken) {
            $errors[] = self::msg('الكود '.implode('، ', $taken).' مستخدم قبل كده في صنف تاني.', 'Code '.implode(', ', $taken).' is already used by another product.');
        }

        if ($productId) {
            $errors = array_merge($errors, self::swapErrors($variants, $productId));
        }

        return $errors;
    }

    /**
     * Errors for the pack barcodes of one product (store: $productId null).
     * The default pack has no barcode of its own and is skipped.
     *
     * @param  mixed  $packs  the request's "packs" (JSON string or array)
     * @param  string[]  $ownCodes  the product code and its variant codes in this request
     * @return string[]
     */
    public static function packBarcodeErrors(mixed $packs, array $ownCodes, ?int $productId): array
    {
        $packs = is_array($packs) ? $packs : json_decode((string) $packs, true);
        if (! is_array($packs)) {
            return [];
        }
        $barcodes = [];
        foreach ($packs as $pack) {
            $barcode = is_array($pack) && empty($pack['is_default']) ? trim((string) ($pack['barcode'] ?? '')) : '';
            if ($barcode !== '') {
                $barcodes[] = $barcode;
            }
        }
        if (! $barcodes) {
            return [];
        }
        $errors = [];

        $seen = [];
        $repeated = [];
        foreach ($barcodes as $barcode) {
            if (mb_strlen($barcode) > 191) {
                $errors[] = self::msg("باركود العبوة {$barcode} طويل قوي.", "Pack barcode {$barcode} is too long.");
            }
            $key = self::key($barcode);
            isset($seen[$key]) ? $repeated[$key] = $barcode : $seen[$key] = true;
        }
        if ($repeated) {
            $errors[] = self::msg('فيه باركود متكرر في العبوات: '.implode('، ', $repeated).'.', 'Duplicate pack barcodes: '.implode(', ', $repeated).'.');
        }

        $own = array_map(fn ($c) => self::key((string) $c), array_filter($ownCodes, fn ($c) => trim((string) $c) !== ''));
        $same = array_values(array_filter($barcodes, fn ($b) => in_array(self::key($b), $own, true)));
        if ($same) {
            $errors[] = self::msg('باركود العبوة '.implode('، ', array_unique($same)).' هو نفس كود الصنف أو كود متغير فيه. العبوة محتاجة باركود خاص بيها.',
                'Pack barcode '.implode(', ', array_unique($same)).' is the same as the product or variant code.');
        }

        $taken = array_unique(array_merge(self::liveProducts($barcodes, $productId), self::liveVariants($barcodes, $productId), self::livePacks($barcodes, $productId)));
        if ($taken) {
            $errors[] = self::msg('الباركود '.implode('، ', $taken).' مستخدم قبل كده في صنف تاني.', 'Barcode '.implode(', ', $taken).' is already used by another product.');
        }

        return $errors;
    }

    /**
     * Existing variants are saved one by one: giving variant A the code that
     * variant B (kept) still holds would collide with B before B is renamed.
     */
    private static function swapErrors(array $variants, int $productId): array
    {
        $keptIds = array_values(array_filter(array_map(fn ($v) => (int) ($v['id'] ?? 0), $variants)));
        if (! $keptIds) {
            return [];
        }
        $requested = [];
        foreach ($variants as $v) {
            if (! empty($v['id'])) {
                $requested[(int) $v['id']] = self::key((string) ($v['code'] ?? ''));
            }
        }
        $errors = [];
        foreach ($variants as $variant) {
            $code = trim((string) ($variant['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $holders = DB::table('product_variants')->where('product_id', $productId)->whereNull('deleted_at')
                ->whereIn('id', $keptIds)->where('code', $code)->where('id', '!=', (int) ($variant['id'] ?? 0))->pluck('id');
            foreach ($holders as $holderId) {
                if (($requested[(int) $holderId] ?? null) !== self::key($code)) {
                    $errors[] = self::msg("الكود {$code} لسه متسجل على متغير تاني في نفس الصنف. غيّر الأكواد على خطوتين: الأول لكود مؤقت وبعدين للكود الجديد.",
                        "Code {$code} still belongs to another variant of this product. Change the codes in two saves (first to a temporary code).");
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * A product saved before this rule may already share its code with one of
     * its own variants: editing it without touching either code stays allowed.
     */
    private static function legacySameCode(?int $productId, string $productCode, array $variant): bool
    {
        if (! $productId || empty($variant['id'])) {
            return false;
        }
        $storedProductCode = DB::table('products')->where('id', $productId)->value('code');
        $storedVariantCode = DB::table('product_variants')->where('id', (int) $variant['id'])->where('product_id', $productId)->whereNull('deleted_at')->value('code');

        return $storedProductCode !== null && $storedVariantCode !== null
            && self::key($storedProductCode) === self::key($productCode)
            && self::key($storedVariantCode) === self::key((string) $variant['code']);
    }

    /** Live product codes among $codes, other than $exceptProductId. */
    private static function liveProducts(array $codes, ?int $exceptProductId): array
    {
        return DB::table('products')->whereNull('deleted_at')->whereIn('code', $codes)
            ->when($exceptProductId, fn ($q) => $q->where('id', '!=', $exceptProductId))
            ->pluck('code')->unique()->values()->all();
    }

    /** Live variant codes among $codes that belong to products other than $exceptProductId. */
    private static function liveVariants(array $codes, ?int $exceptProductId): array
    {
        return DB::table('product_variants')->whereNull('deleted_at')->whereIn('code', $codes)
            ->when($exceptProductId, fn ($q) => $q->where('product_id', '!=', $exceptProductId))
            ->pluck('code')->unique()->values()->all();
    }

    /** Live pack barcodes among $codes that belong to products other than $exceptProductId. */
    private static function livePacks(array $codes, ?int $exceptProductId): array
    {
        if (! self::packsHaveBarcodes()) {
            return [];
        }

        return DB::table('product_packs as pk')->join('products as p', 'p.id', '=', 'pk.product_id')
            ->whereNull('pk.deleted_at')->whereNull('p.deleted_at')->whereIn('pk.barcode', $codes)
            ->when($exceptProductId, fn ($q) => $q->where('pk.product_id', '!=', $exceptProductId))
            ->pluck('pk.barcode')->unique()->values()->all();
    }

    private static function packsHaveBarcodes(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasColumn('product_packs', 'barcode');
    }

    /** Comparison key matching the column collation (case-insensitive, trailing spaces ignored). */
    private static function key(string $code): string
    {
        return mb_strtolower(rtrim($code));
    }

    private static function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
