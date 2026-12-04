<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: customer price tiers (شرائح الأسعار).
 *
 *   tier price = base × (1 − discount_pct / 100), never below the minimum price
 *   base       = retail price, or the wholesale price for a wholesale tier
 *                (retail when the item has no wholesale price)
 *
 * Only customers with an active tier get a tier price; everyone else keeps
 * today's prices. Used by the POS / sale form (SaleGuard) and the online
 * store (CheckoutService::unitPrice).
 */
final class CustomerTierPricing
{
    private static ?bool $ready = null;

    /** @var array<int, ?object> */
    private array $tiers = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('customer_tiers') && Schema::hasColumn('clients', 'customer_tier_id');
    }

    public static function reset(): void
    {
        self::$ready = null;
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
    }
}
