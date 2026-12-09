<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: customer price tiers (شرائح الأسعار), i.e. price levels.
 *
 *   tier price = the item's own price for the level (product_tier_prices), or
 *                base × (1 − discount_pct / 100); never below the minimum price
 *   base       = retail price, or the wholesale price for a wholesale tier
 *                (retail when the item has no wholesale price)
 *
 * A customer's own active level wins; otherwise the branch's level applies
 * at that branch (warehouses.customer_tier_id). Everyone else keeps today's
 * prices. Used by the POS / sale form (SaleGuard), the price check and the
 * online store (CheckoutService::unitPrice, customer levels only).
 */
final class CustomerTierPricing
{
    private static ?bool $ready = null;

    private static ?bool $itemPricesReady = null;

    private static ?bool $branchReady = null;

    /** @var array<int, ?object> */
    private array $tiers = [];

    /** @var array<int, ?object> */
    private array $branchTiers = [];

    /** @var array<string, array<int, float>> "product:variant" => [tierId => price] */
    private array $itemPrices = [];

    /** @var array<int, true> products whose item prices are all loaded */
    private array $preloaded = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('customer_tiers') && Schema::hasColumn('clients', 'customer_tier_id');
    }

    /** Per-item level prices exist (migration 2026_12_12_100006). */
    public static function itemPricesReady(): bool
    {
        return self::$itemPricesReady ??= self::ready() && Schema::hasTable('product_tier_prices');
    }

    public static function branchReady(): bool
    {
        return self::$branchReady ??= self::ready() && Schema::hasColumn('warehouses', 'customer_tier_id');
    }

    public static function reset(): void
    {
        self::$ready = null;
        self::$itemPricesReady = null;
        self::$branchReady = null;
    }

    /** The customer's own active level, else the branch's (null: today's prices). */
    public function effectiveTier(?int $clientId, ?int $warehouseId): ?object
    {
        return $this->tierForClient($clientId) ?? $this->tierForWarehouse($warehouseId);
    }

    /** The branch's active level, or null. */
    public function tierForWarehouse(?int $warehouseId): ?object
    {
        if (! $warehouseId || ! self::branchReady()) {
            return null;
        }
        if (! array_key_exists($warehouseId, $this->branchTiers)) {
            $this->branchTiers[$warehouseId] = DB::table('warehouses as w')
                ->join('customer_tiers as t', 't.id', '=', 'w.customer_tier_id')
                ->where('w.id', $warehouseId)->whereNull('t.deleted_at')->where('t.is_active', 1)
                ->first(['t.id', 't.name', 't.price_type', 't.discount_pct']);
        }

        return $this->branchTiers[$warehouseId];
    }

    /**
     * The item's own level prices [tierId => price] (base unit, like
     * products.price). A variant uses its own rows only.
     *
     * @return array<int, float>
     */
    public function itemPrices(int $productId, ?int $variantId): array
    {
        if (! self::itemPricesReady()) {
            return [];
        }
        $key = $productId.':'.(int) $variantId;
        if (isset($this->preloaded[$productId])) {
            return $this->itemPrices[$key] ?? [];
        }
        if (! array_key_exists($key, $this->itemPrices)) {
            $this->itemPrices[$key] = DB::table('product_tier_prices')
                ->where('product_id', $productId)->where('product_variant_id', (int) $variantId)
                ->pluck('price', 'customer_tier_id')->map(fn ($p) => (float) $p)->all();
        }

        return $this->itemPrices[$key];
    }

    /**
     * Preload the level prices of many items (one query), e.g. a POS list.
     *
     * @param  int[]  $productIds
     */
    public function preloadItemPrices(array $productIds): void
    {
        if (! self::itemPricesReady() || ! $productIds) {
            return;
        }
        foreach (DB::table('product_tier_prices')->whereIn('product_id', array_unique($productIds))->get() as $row) {
            $this->itemPrices[$row->product_id.':'.(int) $row->product_variant_id][(int) $row->customer_tier_id] = (float) $row->price;
        }
        foreach ($productIds as $id) {
            $this->preloaded[(int) $id] = true;
        }
    }

    /**
     * The item's own level prices per sale unit, for line payloads (POS
     * tiles, product detail, sale form picker): [tierId => price]. The
     * browser uses them before the formula, like priceFor().
     *
     * @return array<int, float>
     */
    public function saleUnitPrices(int $productId, ?int $variantId, ?object $unitSale): array
    {
        $own = $this->itemPrices($productId, $variantId);
        if (! $own) {
            return [];
        }
        $value = (float) ($unitSale->operator_value ?? 1) ?: 1.0;
        $factor = $unitSale ? (($unitSale->operator ?? '*') === '/' ? 1 / $value : $value) : 1.0;

        return array_map(fn (float $price) => round($price * $factor, 2), $own);
    }

    /**
     * The level price of one item for $factor base units (the sale unit):
     * its own price for the level when set, else the formula. Never below
     * the minimum price.
     */
    public function priceFor(object $tier, int $productId, ?int $variantId, float $retail, float $wholesale, float $min = 0.0, float $factor = 1.0): float
    {
        $own = $this->itemPrices($productId, $variantId)[(int) $tier->id] ?? null;
        if ($own === null) {
            return $this->price($tier, $retail * $factor, $wholesale * $factor, $min * $factor);
        }
        $price = round($own * $factor, 2);

        return $min > 0 ? max($price, round($min * $factor, 2)) : $price;
    }

    /** The client's active tier (id, name, price_type, discount_pct), or null. */
    public function tierForClient(?int $clientId): ?object
    {
        if (! $clientId || ! self::ready()) {
            return null;
        }
        if (! array_key_exists($clientId, $this->tiers)) {
            $this->tiers[$clientId] = DB::table('clients as c')
                ->join('customer_tiers as t', 't.id', '=', 'c.customer_tier_id')
                ->where('c.id', $clientId)->whereNull('t.deleted_at')->where('t.is_active', 1)
                ->first(['t.id', 't.name', 't.price_type', 't.discount_pct']);
        }

        return $this->tiers[$clientId];
    }

    public function price(object $tier, float $retail, float $wholesale, float $min = 0.0): float
    {
        $base = $tier->price_type === 'wholesale' && $wholesale > 0 ? $wholesale : $retail;
        $price = round($base * (1 - max(0.0, min(100.0, (float) $tier->discount_pct)) / 100), 2);

        return $min > 0 ? max($price, round($min, 2)) : $price;
    }

    /** Forget cached client tiers (after a tier or client change in the same request). */
    public function flush(): void
    {
        $this->tiers = [];
        $this->branchTiers = [];
        $this->itemPrices = [];
        $this->preloaded = [];
    }
}
