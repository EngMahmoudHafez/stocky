<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

/**
 * Moving-average cost per BASE unit, kept on product_variants.cost (colour/
 * size items) or products.cost (single items), so profit reports stop using
 * a cost typed in by hand once and never updated.
 *
 * A received purchase line costs its line total (as entered: after line
 * discount, including line tax) plus its share of the order shipping minus
 * the order discount, split by line total. Order-level tax (TaxNet) is left
 * out, as recoverable VAT.
 *
 *   new cost = (on hand x old cost + received x line cost) / (on hand + received)
 *
 * "On hand" is the stock of the item in all warehouses BEFORE the receipt
 * (never below 0), so call apply() before the stock moves. Removing a
 * receipt (purchase edited or deleted) takes it back out the same way; if
 * nothing would be left on hand the cost stays as it is. Use one instance
 * per document operation: it keeps the running on-hand between calls.
 */
final class PurchaseCost
{
    /** @var array<string, float> */
    private array $onHand = [];

    /**
     * @param  iterable  $lines  PurchaseDetail rows / arrays with product_id, product_variant_id, quantity, purchase_unit_id, total
     * @param  int  $sign  +1 receive, -1 take the receipt back out
     */
    public function apply(float $orderDiscount, float $orderShipping, iterable $lines, int $sign): void
    {
        $lines = collect($lines)->values();
        $sum = (float) $lines->sum(fn ($line) => (float) $line['total']);
        $factor = $sum > 0 ? max(0.0, ($sum - $orderDiscount + $orderShipping) / $sum) : 0.0;

        foreach ($lines as $line) {
            $productId = (int) $line['product_id'];
            $variantId = ($line['product_variant_id'] ?? null) ? (int) $line['product_variant_id'] : null;
            $type = DB::table('products')->where('id', $productId)->value('type');
            if (in_array($type, ['is_service', 'is_combo'], true) || ($type === 'is_variant' && ! $variantId)) {
                continue;
            }

            $qty = StockBatch::purchaseBaseQuantity((float) $line['quantity'], $line['purchase_unit_id'] ?? null, $productId);
            if ($qty <= 0) {
                continue;
            }
            $lineCost = (float) $line['total'] * $factor / $qty;

            $key = $productId.'|'.($variantId ?? 0);
            $this->onHand[$key] ??= max(0.0, (float) DB::table('product_warehouse')->whereNull('deleted_at')
                ->where('product_id', $productId)
                ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
                ->sum('qte'));
            $onHand = $this->onHand[$key];

            [$table, $id] = $variantId ? ['product_variants', $variantId] : ['products', $productId];
            $old = (float) DB::table($table)->where('id', $id)->lockForUpdate()->value('cost');

            if ($sign > 0) {
                $new = ($onHand * $old + $qty * $lineCost) / ($onHand + $qty);
                $this->onHand[$key] = $onHand + $qty;
            } else {
                $rest = $onHand - $qty;
                $new = $rest > 1e-9 ? ($onHand * $old - $qty * $lineCost) / $rest : $old;
                if ($new < 0) {
                    $new = $old;
                }
                $this->onHand[$key] = max(0.0, $rest);
            }

            DB::table($table)->where('id', $id)->update(['cost' => round($new, 4)]);
        }
    }
}
