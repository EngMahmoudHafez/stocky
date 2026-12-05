<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\Unit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Stock held by pending online orders.
 *
 * A pending order reserves its (base-unit) quantities at checkout, inside
 * the order transaction and with the stock rows locked, so another online
 * order cannot take the same last piece. Store availability everywhere
 * (listing, product page, checkout, confirm dialog) is
 *     SUM(product_warehouse.qte) − SUM(active reservations)
 * over the store's warehouses. Reservations are deleted when the order is
 * confirmed (the stock is really deducted then), cancelled, or expires.
 *
 * Expiry: orders sent to a redirect gateway (PayPal, Paystack, …) hold
 * stock for UNPAID_GATEWAY_HOLD_MINUTES; once paid the hold has no expiry.
 * COD / wallet / card orders hold until confirmed or cancelled.
 *
 * Branch sales / POS (StockService 'respect_reservations') may not sell
 * reserved stock either, and the POS shows qte − reservations. Every change
 * to the reservations touches the stock rows' updated_at (after commit) so
 * the POS incremental refresh (pos/get_products_pos_changes) sees it.
 */
class StockReservationService
{
    public const UNPAID_GATEWAY_HOLD_MINUTES = 120;

    /**
     * Reserve the order's lines. Must run inside the checkout transaction.
     * Locks the stock rows (stable order), re-reads active reservations with
     * a locking read, and returns the shortages (nothing is written then).
     *
     * @param  array  $items  checkout line items (product_id, product_variant_id, qty, is_preorder, product_name)
     * @param  int[]  $storeWarehouseIds
     */
    public function reserve(OnlineOrder $order, array $items, array $storeWarehouseIds, int $bookedWarehouseId, ?CarbonInterface $expiresAt, bool $allowOverselling = false): array
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('StockReservationService::reserve() must run inside a DB transaction.');
        }

        $needs = $this->needsFromItems($items);
        $shortages = [];

        foreach ($needs as $need) {
            $onHand = (float) $this->stockRows($storeWarehouseIds, $need['product_id'], $need['product_variant_id'])
                ->lockForUpdate()->get(['id', 'qte'])->sum('qte');
            $reserved = (float) $this->activeFor($storeWarehouseIds, $need['product_id'], $need['product_variant_id'])
                ->where('online_order_id', '!=', $order->id)
                ->lockForUpdate()->get(['qty'])->sum('qty');
            $available = $onHand - $reserved;

            if (! $allowOverselling && $available + 1e-9 < $need['qty']) {
                $shortages[] = [
                    'product_id' => $need['product_id'],
                    'product_variant_id' => $need['product_variant_id'],
                    'name' => $need['name'],
                    'required' => $need['qty'],
                    'requested' => $need['qty'],
                    'available' => max(0, $available),
                ];
            }
        }

        if ($shortages) {
            return $shortages;
        }

        $now = now();
        $rows = array_map(fn ($n) => [
            'online_order_id' => $order->id,
            'warehouse_id' => $bookedWarehouseId,
            'product_id' => $n['product_id'],
            'product_variant_id' => $n['product_variant_id'],
            'qty' => $n['qty'],
            'expires_at' => $expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values($needs));
        if ($rows) {
            DB::table('stock_reservations')->insert($rows);
            $this->touchStock($rows);
        }

        return [];
    }

    /** Drop every reservation of an order (cancel / confirm). */
    public function release(int $orderId): int
    {
        $this->touchStock(DB::table('stock_reservations')->where('online_order_id', $orderId)
            ->get(['warehouse_id', 'product_id', 'product_variant_id']));

        return DB::table('stock_reservations')->where('online_order_id', $orderId)->delete();
    }

    /** The order is paid: its hold no longer expires. */
    public function keep(int $orderId): void
    {
        DB::table('stock_reservations')->where('online_order_id', $orderId)->update(['expires_at' => null, 'updated_at' => now()]);
    }

    /**
     * Delete expired holds of unpaid orders; holds of orders that got paid
     * in the meantime (gateway webhook) are kept without expiry.
     */
    public function releaseExpired(): int
    {
        $expired = DB::table('stock_reservations')->whereNotNull('expires_at')->where('expires_at', '<=', now());

        $paidOrderIds = DB::table('online_orders')
            ->whereIn('id', (clone $expired)->select('online_order_id'))
            ->where('payment_status', 'paid')
            ->where('status', 'pending')
            ->pluck('id');
        if ($paidOrderIds->isNotEmpty()) {
            DB::table('stock_reservations')->whereIn('online_order_id', $paidOrderIds)->update(['expires_at' => null, 'updated_at' => now()]);
        }

        $this->touchStock((clone $expired)->get(['warehouse_id', 'product_id', 'product_variant_id']));

        return (clone $expired)->delete();
    }

    /**
     * Bump updated_at of the stock rows behind these reservations (POS
     * incremental refresh) AFTER the caller's transaction commits, in its own
     * short statements: callers such as OnlineOrderService::holdForPayment()
     * lock reservation rows before releasing them, and touching the stock rows
     * inside that transaction would take locks in the opposite order to a POS
     * sale (stock row, then reservations).
     */
    private function touchStock(iterable $reservations): void
    {
        $keys = [];
        foreach ($reservations as $r) {
            $r = (array) $r;
            $vid = $r['product_variant_id'] ?? null;
            $keys[sprintf('%010d:%010d:%010d', $r['warehouse_id'], $r['product_id'], $vid ?? 0)] = [(int) $r['warehouse_id'], (int) $r['product_id'], $vid ? (int) $vid : null];
        }
        if (! $keys) {
            return;
        }
        ksort($keys);
        DB::afterCommit(function () use ($keys) {
            foreach ($keys as [$warehouseId, $productId, $variantId]) {
                $this->stockRows([$warehouseId], $productId, $variantId)->update(['updated_at' => now()]);
            }
        });
    }

    /**
     * Active reserved quantity keyed "productId:variantId" (or "productId:p").
     *
     * @param  int[]  $warehouseIds
     * @param  int[]  $productIds
     */
    public function reservedMap(array $warehouseIds, array $productIds, ?int $exceptOrderId = null): array
    {
        if (! $warehouseIds || ! $productIds) {
            return [];
        }

        $map = [];
        $this->active()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_id', $productIds)
            ->when($exceptOrderId, fn ($q) => $q->where('online_order_id', '!=', $exceptOrderId))
            ->selectRaw('product_id, product_variant_id, SUM(qty) AS qty')
            ->groupBy('product_id', 'product_variant_id')
            ->get()
            ->each(function ($r) use (&$map) {
                $map[$r->product_id.':'.($r->product_variant_id ?? 'p')] = (float) $r->qty;
            });

        return $map;
    }

    /**
     * Active reservations of OTHER orders in one warehouse for a variant,
     * read with a lock (confirm: may not draw stock another order holds).
     */
    public function reservedByOthersIn(int $warehouseId, int $productId, ?int $variantId, int $orderId): float
    {
        return (float) $this->activeFor([$warehouseId], $productId, $variantId)
            ->where('online_order_id', '!=', $orderId)
            ->lockForUpdate()->get(['qty'])->sum('qty');
    }

    /** The order's own active hold in one warehouse for a variant (locking read). */
    public function reservedByOrderIn(int $warehouseId, int $productId, ?int $variantId, int $orderId): float
    {
        return (float) $this->activeFor([$warehouseId], $productId, $variantId)
            ->where('online_order_id', $orderId)
            ->lockForUpdate()->get(['qty'])->sum('qty');
    }

    /**
     * Base-unit quantity per product/variant, pre-order lines excluded,
     * duplicate lines summed, in a stable order (so concurrent checkouts
     * lock rows in the same sequence).
     */
    public function needsFromItems(array $items): array
    {
        $productIds = collect($items)->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->all();
        $units = DB::table('products')->whereIn('id', $productIds)->pluck('unit_sale_id', 'id');
        $unitRows = Unit::whereIn('id', $units->filter()->unique()->all())->get()->keyBy('id');
        $stock = app(StockService::class);

        $needs = [];
        foreach ($items as $i) {
            if (! empty($i['is_preorder'])) {
                continue;
            }
            $pid = (int) $i['product_id'];
            $vid = ! empty($i['product_variant_id']) ? (int) $i['product_variant_id'] : null;
            $key = $pid.':'.($vid ?? 'p');
            $qty = $stock->toBaseUnits((float) $i['qty'], $unitRows->get($units[$pid] ?? 0));
            $needs[$key] ??= ['product_id' => $pid, 'product_variant_id' => $vid, 'qty' => 0.0, 'name' => $i['product_name'] ?? null];
            $needs[$key]['qty'] += $qty;
        }
        uasort($needs, fn ($a, $b) => [$a['product_id'], $a['product_variant_id'] ?? 0] <=> [$b['product_id'], $b['product_variant_id'] ?? 0]);

        return $needs;
    }

    private function active()
    {
        return DB::table('stock_reservations')->where(function ($q) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }

    private function activeFor(array $warehouseIds, int $productId, ?int $variantId)
    {
        return $this->active()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
            ->orderBy('id');
    }

    private function stockRows(array $warehouseIds, int $productId, ?int $variantId)
    {
        return DB::table('product_warehouse')
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
            ->whereNull('deleted_at')
            ->orderBy('id');
    }
}
