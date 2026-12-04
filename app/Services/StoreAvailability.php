<?php

namespace App\Services;

use App\Models\StoreSetting;
use Illuminate\Support\Facades\DB;

/**
 * What the online store can sell right now (W2-C), outside a page render:
 * the same number the storefront shows on the product page —
 *     SUM(product_warehouse.qte over the store's warehouses) − active reservations
 * with the storefront's fallback for a variant that has no stock row of its
 * own (the product-level row, as StoreFrontController::attachStockToProducts).
 */
class StoreAvailability
{
    public function __construct(private StockReservationService $reservations)
    {
    }

    /**
     * Available quantity per requested product/variant.
     *
     * @param  array<int, array{0:int, 1:?int}>  $pairs  [productId, variantId|null]
     * @return array<string, float> keyed "productId:variantId" or "productId:p"
     */
    public function forPairs(array $pairs, ?array $warehouseIds = null): array
    {
        $warehouseIds ??= StoreSetting::storeWarehouseIds();
        $productIds = array_values(array_unique(array_map(fn ($p) => (int) $p[0], $pairs)));
        if (! $productIds) {
            return [];
        }

        $stock = [];
        if ($warehouseIds) {
            DB::table('product_warehouse')
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('product_id', $productIds)
                ->whereNull('deleted_at')
                ->select('product_id', 'product_variant_id', DB::raw('SUM(qte) AS qty'))
                ->groupBy('product_id', 'product_variant_id')
                ->get()
                ->each(function ($r) use (&$stock) {
                    $stock[$r->product_id.':'.($r->product_variant_id ?? 'p')] = (float) $r->qty;
                });
        }
        $held = $this->reservations->reservedMap($warehouseIds, $productIds);

        $out = [];
        foreach ($pairs as [$pid, $vid]) {
            $key = (int) $pid.':'.($vid ? (int) $vid : 'p');
            $onHand = $stock[$key] ?? ($vid ? ($stock[(int) $pid.':p'] ?? 0.0) : 0.0);
            $out[$key] = max(0.0, $onHand - ($held[$key] ?? 0.0));
        }

        return $out;
    }
}
