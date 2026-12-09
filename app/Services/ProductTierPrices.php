<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The product form's price levels: an explicit price per level (customer
 * tier) for a product or each of its variants, in product_tier_prices.
 *
 * The form sends `tier_prices` as a list of
 *   {tier_id, price, product_variant_id?, variant_name?}
 * (variant rows of a new product only know the variant's name). An empty
 * price means "no price of its own": the level keeps its formula. Prices are
 * on the same basis as products.price / product_variants.price and may not
 * be below the item's minimum price (refused, not raised silently).
 */
class ProductTierPrices
{
    /**
     * @return array<int, array{tier_id: int, product_variant_id: ?int, variant_name: ?string, price: float}>
     */
    public static function rows(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : json_decode((string) $raw, true);
        $rows = [];
        foreach (is_array($list) ? $list : [] as $r) {
            if (! is_array($r) || ! isset($r['price']) || $r['price'] === '' || $r['price'] === null) {
                continue;
            }
            $rows[] = [
                'tier_id' => (int) ($r['tier_id'] ?? 0),
                'product_variant_id' => ! empty($r['product_variant_id']) ? (int) $r['product_variant_id'] : null,
                'variant_name' => isset($r['variant_name']) && $r['variant_name'] !== '' ? (string) $r['variant_name'] : null,
                'price' => is_numeric($r['price']) ? (float) $r['price'] : -1,
            ];
        }

        return $rows;
    }

    /**
     * Validation errors (Arabic / English) for the submitted rows, checked
     * against the request's own prices and minimums.
     *
     * @return string[]
     */
    public static function errors(Request $request): array
    {
        $rows = self::rows($request->input('tier_prices'));
        if (! $rows) {
            return [];
        }
        $tiers = DB::table('customer_tiers')->whereNull('deleted_at')->get(['id', 'name', 'is_active'])->keyBy('id');
        $isVariant = $request->type === 'is_variant';
        $variants = $isVariant ? $request->input('variants') : [];
        $variants = is_array($variants) ? $variants : json_decode((string) $variants, true);
        $byId = [];
        $byName = [];
        foreach (is_array($variants) ? $variants : [] as $v) {
            $min = (float) ($v['min_price'] ?? 0) ?: (float) $request->input('min_price', 0);
            if (! empty($v['id'])) {
                $byId[(int) $v['id']] = $min;
            }
            $byName[(string) ($v['text'] ?? $v['name'] ?? '')] = $min;
        }

        $errors = [];
        $seen = [];
        foreach ($rows as $r) {
            $tier = $tiers[$r['tier_id']] ?? null;
            if ($tier === null) {
                $errors[] = self::msg('شريحة أسعار مش موجودة.', 'Unknown price level.');

                continue;
            }
            if (! $tier->is_active) {
                continue; // the form hides stopped levels: their saved prices are kept as they are
            }
            $tierName = $tier->name;
            if ($r['price'] < 0) {
                $errors[] = self::msg("سعر «{$tierName}» لازم يكون رقم صفر أو أكتر.", "The «{$tierName}» price must be zero or more.");

                continue;
            }
            if ($isVariant) {
                $min = $r['product_variant_id'] !== null && isset($byId[$r['product_variant_id']])
                    ? $byId[$r['product_variant_id']]
                    : ($r['variant_name'] !== null ? ($byName[$r['variant_name']] ?? null) : null);
                $label = $r['variant_name'] ?? '';
            } else {
                $min = (float) $request->input('min_price', 0);
                $label = '';
            }
            if ($min === null) {
                continue; // a variant that is not saved: the row is dropped on save
            }
            $key = $r['tier_id'].':'.($r['product_variant_id'] ?? $r['variant_name'] ?? '');
            if (isset($seen[$key])) {
                $errors[] = self::msg("سعر «{$tierName}» متكرر.", "The «{$tierName}» price is repeated.");

                continue;
            }
            $seen[$key] = true;
            if ($min > 0 && $r['price'] < $min - 0.0001) {
                $where = $label !== '' ? " ({$label})" : '';
                $errors[] = self::msg(
                    "سعر «{$tierName}»{$where} ({$r['price']}) أقل من أقل سعر بيع ({$min}).",
                    "The «{$tierName}»{$where} price ({$r['price']}) is below the minimum price ({$min})."
                );
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Replace the product's level prices with the submitted ones (only when
     * the form sent them), and drop rows of variants that no longer exist.
     */
    public static function sync(Request $request, Product $product): void
    {
        if (! CustomerTierPricing::itemPricesReady()) {
            return;
        }
        $liveVariants = $product->type === 'is_variant'
            ? DB::table('product_variants')->where('product_id', $product->id)->whereNull('deleted_at')->pluck('id', 'name')
            : collect();

        if ($request->has('tier_prices')) {
            $tierIds = DB::table('customer_tiers')->whereNull('deleted_at')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $liveIds = $liveVariants->values()->map(fn ($id) => (int) $id)->all();
            $insert = [];
            foreach (self::rows($request->input('tier_prices')) as $r) {
                if (! in_array($r['tier_id'], $tierIds, true) || $r['price'] < 0) {
                    continue;
                }
                $variantId = 0;
                if ($product->type === 'is_variant') {
                    $variantId = $r['product_variant_id'] !== null && in_array($r['product_variant_id'], $liveIds, true)
                        ? $r['product_variant_id']
                        : (int) ($r['variant_name'] !== null ? ($liveVariants[$r['variant_name']] ?? 0) : 0);
                    if ($variantId === 0) {
                        continue;
                    }
                }
                $insert[$r['tier_id'].':'.$variantId] = [
                    'customer_tier_id' => $r['tier_id'], 'product_id' => $product->id, 'product_variant_id' => $variantId,
                    'price' => round($r['price'], 4), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $before = self::snapshot($product->id);
            DB::table('product_tier_prices')->where('product_id', $product->id)->delete();
            if ($insert) {
                DB::table('product_tier_prices')->insert(array_values($insert));
            }
            $after = self::snapshot($product->id);
            if ($before !== $after) {
                AuditLog::record('product.tier_prices', ['product', $product->id], ['before' => $before, 'after' => $after]);
            }
        }

        // Variants removed by this save (or a single product): no orphans.
        $query = DB::table('product_tier_prices')->where('product_id', $product->id);
        $product->type === 'is_variant'
            ? $query->whereNotIn('product_variant_id', $liveVariants->values()->all() ?: [-1])->delete()
            : $query->where('product_variant_id', '<>', 0)->delete();
    }

    /** The edit form's rows. */
    public static function forEdit(int $productId): array
    {
        if (! CustomerTierPricing::itemPricesReady()) {
            return [];
        }
        $names = DB::table('product_variants')->where('product_id', $productId)->whereNull('deleted_at')->pluck('name', 'id');

        return DB::table('product_tier_prices')->where('product_id', $productId)->orderBy('id')->get()
            ->map(fn ($r) => [
                'tier_id' => (int) $r->customer_tier_id,
                'product_variant_id' => $r->product_variant_id ? (int) $r->product_variant_id : null,
                'variant_name' => $r->product_variant_id ? ($names[$r->product_variant_id] ?? null) : null,
                'price' => (float) $r->price,
            ])->values()->all();
    }

    /** Duplicate: the copy gets the same level prices. */
    public static function copy(int $fromProductId, int $toProductId, array $variantIdMap): void
    {
        if (! CustomerTierPricing::itemPricesReady()) {
            return;
        }
        $rows = [];
        foreach (DB::table('product_tier_prices')->where('product_id', $fromProductId)->get() as $r) {
            $variantId = (int) $r->product_variant_id;
            if ($variantId !== 0) {
                $variantId = (int) ($variantIdMap[$variantId] ?? 0);
                if ($variantId === 0) {
                    continue;
                }
            }
            $rows[] = [
                'customer_tier_id' => $r->customer_tier_id, 'product_id' => $toProductId, 'product_variant_id' => $variantId,
                'price' => $r->price, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        if ($rows) {
            DB::table('product_tier_prices')->insert($rows);
        }
    }

    /** Deleting a product removes its level prices. */
    public static function forget(array $productIds): void
    {
        if (CustomerTierPricing::itemPricesReady() && $productIds) {
            DB::table('product_tier_prices')->whereIn('product_id', $productIds)->delete();
        }
    }

    private static function snapshot(int $productId): array
    {
        return DB::table('product_tier_prices')->where('product_id', $productId)
            ->orderBy('customer_tier_id')->orderBy('product_variant_id')
            ->get(['customer_tier_id', 'product_variant_id', 'price'])
            ->map(fn ($r) => $r->customer_tier_id.':'.$r->product_variant_id.'='.(float) $r->price)->all();
    }

    private static function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
