<?php

namespace App\Traits;

use App\Models\AdjustmentDetail;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseDetail;
use App\Models\SaleDetail;
use App\Models\ServiceJob;
use App\Models\ServiceJobItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

/**
 * Shared FIFO / Average-cost helpers for profit & COGS calculations.
 *
 * Used by both legacy reports and dashboard.
 */
trait CalculatesCogsAndAverageCost
{
    /**
     * Fast COGS using:
     *  - FIFO: purchases grouped once + pointer burn-up to start date
     *  - AVG: set-based average cost per product/variant at end date
     *
     * Legacy entry point: applies the signed-in user's record_view rule.
     * Profit reports call cogsForPeriod() directly so revenue and COGS share
     * one explicit scope.
     */
    protected function calcCogsAndAvgCostFast(string $start, string $end, ?int $warehouseId, array $warehouseIds): array
    {
        $user = Auth::user();
        $userId = ($user && ! $user->hasRecordView()) ? (int) $user->id : null;

        return $this->cogsForPeriod($start, $end, $warehouseId, $warehouseIds, $userId);
    }

    /**
     * Completed, non-deleted sales in scope: the one sale scope shared by
     * revenue and COGS.
     */
    protected function completedSalesScope($query, string $alias, ?int $warehouseId, array $warehouseIds, ?int $userId)
    {
        return $query->where("$alias.statut", 'completed')
            ->whereNull("$alias.deleted_at")
            ->when($warehouseId, fn ($q) => $q->where("$alias.warehouse_id", $warehouseId),
                fn ($q) => $q->whereIn("$alias.warehouse_id", $warehouseIds))
            ->when($userId, fn ($q) => $q->where("$alias.user_id", $userId));
    }

    /**
     * COGS of quantities sold in [start, end] by sale date: ['fifo' => float, 'avg' => float].
     * $userId limits to one seller's sales (null = everyone in scope).
     */
    protected function cogsForPeriod(string $start, string $end, ?int $warehouseId, array $warehouseIds, ?int $userId = null): array
    {
        $scoped = fn () => $this->completedSalesScope(
            SaleDetail::join('sales as s', 's.id', '=', 'sale_details.sale_id'), 's', $warehouseId, $warehouseIds, $userId
        );

        // Keys (products actually sold in period)
        $soldKeys = $scoped()
            ->whereBetween('s.date', [$start, $end])
            ->select('sale_details.product_id', 'sale_details.product_variant_id')
            ->distinct()->get();

        if ($soldKeys->isEmpty()) {
            return ['fifo' => 0.0, 'avg' => 0.0];
        }

        $key = fn ($pid, $vid) => $pid.':'.($vid ?? 'null');

        $productIds = $soldKeys->pluck('product_id')->unique()->values();
        $variantIds = $soldKeys->pluck('product_variant_id')->unique()->filter()->values();

        // Preload product.cost once for safe fallbacks when there are no purchases/adjustments
        $productCosts = Product::whereIn('id', $productIds)
            ->pluck('cost', 'id');

        // Variant products store their cost on the variant (products.cost is 0 for them)
        $variantCosts = $variantIds->isEmpty()
            ? collect()
            : ProductVariant::whereIn('id', $variantIds)->pluck('cost', 'id');

        // Sales qty in period per key
        $salesQty = $scoped()
            ->whereBetween('s.date', [$start, $end])
            ->select('sale_details.product_id', 'sale_details.product_variant_id', DB::raw('SUM(sale_details.quantity) as qty'))
            ->groupBy('sale_details.product_id', 'sale_details.product_variant_id')
            ->get()
            ->keyBy(fn ($r) => $key($r->product_id, $r->product_variant_id));

        // Sales qty before start (to burn FIFO layers)
        $salesBefore = $scoped()
            ->where('s.date', '<', $start)
            ->select('sale_details.product_id', 'sale_details.product_variant_id', DB::raw('SUM(sale_details.quantity) as qty'))
            ->groupBy('sale_details.product_id', 'sale_details.product_variant_id')
            ->get()
            ->keyBy(fn ($r) => $key($r->product_id, $r->product_variant_id));

        // Purchases (all time up to end) grouped and ordered (for FIFO)
        $purchases = PurchaseDetail::join('purchases as p', 'p.id', '=', 'purchase_details.purchase_id')
            ->where('p.statut', 'received')
            ->whereNull('p.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('p.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('p.warehouse_id', $warehouseIds))
            ->whereIn('purchase_details.product_id', $productIds)
            ->select([
                'purchase_details.product_id',
                'purchase_details.product_variant_id',
                'purchase_details.quantity',
                'purchase_details.cost',
                'p.date',
            ])
            ->orderBy('p.date', 'asc')
            ->get()
            ->groupBy(fn ($r) => $key($r->product_id, $r->product_variant_id));

        // Average cost per key at end date (set-based)
        $avgCost = $this->averageCostBulk($productIds->all(), $variantIds->all(), $end, $warehouseId, $warehouseIds);

        // FIFO: iterate keys once with preloaded rows
        $totalFifo = 0.0;
        $totalAvg = 0.0;

        foreach ($soldKeys as $k) {
            $kstr = $key($k->product_id, $k->product_variant_id);
            $qtySold = (float) ($salesQty[$kstr]->qty ?? 0);
            if ($qtySold <= 0) {
                continue;
            }

            // ---- AVG ----
            $avg = (float) ($avgCost[$kstr] ?? 0);

            // If there is no cost from purchases/adjustments, safely fall back to
            // the variant cost (variant products keep cost on the variant), then product.cost
            if ($avg <= 0) {
                $fallbackCost = 0.0;
                if ($k->product_variant_id && isset($variantCosts[$k->product_variant_id])) {
                    $fallbackCost = (float) $variantCosts[$k->product_variant_id];
                }
                if ($fallbackCost <= 0 && isset($productCosts[$k->product_id])) {
                    $fallbackCost = (float) $productCosts[$k->product_id];
                }
                if ($fallbackCost > 0) {
                    $avg = $fallbackCost;
                }
            }

            $totalAvg += $avg * $qtySold;

            // ---- FIFO ----
            $layers = ($purchases[$kstr] ?? collect())->values(); // list of {quantity, cost}
            if ($layers->isEmpty()) {
                // no purchases -> fallback to average (which may already include product.cost fallback)
                $totalFifo += $avg * $qtySold;

                continue;
            }

            // burn layers for sales before start
            $burn = (float) ($salesBefore[$kstr]->qty ?? 0);
            $i = 0;
            while ($burn > 0 && $i < $layers->count()) {
                $q = (float) $layers[$i]->quantity;
                if ($q <= 0) {
                    $i++;

                    continue;
                }
                $consume = min($q, $burn);
                $layers[$i]->quantity = $q - $consume;
                $burn -= $consume;
                if ($layers[$i]->quantity <= 0) {
                    $i++;
                }
            }

            // now cost the period sales
            $remain = $qtySold;
            while ($remain > 0) {
                if ($i >= $layers->count()) {
                    // ran out of layers -> fallback to avg (which may already include product.cost fallback) for the rest
                    $totalFifo += $avg * $remain;
                    $remain = 0;
                    break;
                }
                $q = max(0.0, (float) $layers[$i]->quantity);
                $c = (float) $layers[$i]->cost;
                if ($q <= 0) {
                    $i++;

                    continue;
                }

                $take = min($q, $remain);
                $totalFifo += $take * $c;
                $layers[$i]->quantity = $q - $take;
                $remain -= $take;
                if ($layers[$i]->quantity <= 0) {
                    $i++;
                }
            }
        }

        return ['fifo' => $totalFifo, 'avg' => $totalAvg];
    }

    /**
     * Cost of quantities customers returned in [start, end] (received, non-deleted
     * returns in scope), valued at the average cost at end date with the same
     * variant/product cost fallback as COGS. Subtracted from COGS so a returned
     * item stops counting as sold.
     */
    protected function returnedCostForPeriod(string $start, string $end, ?int $warehouseId, array $warehouseIds, ?int $userId = null): float
    {
        $rows = DB::table('sale_return_details as d')
            ->join('sale_returns as r', 'r.id', '=', 'd.sale_return_id')
            ->leftJoin('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'd.product_variant_id')
            ->where('r.statut', 'received')
            ->whereNull('r.deleted_at')
            ->whereBetween('r.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('r.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('r.warehouse_id', $warehouseIds))
            ->when($userId, fn ($q) => $q->where('r.user_id', $userId))
            ->groupBy('d.product_id', 'd.product_variant_id', 'v.cost', 'p.cost')
            ->select('d.product_id', 'd.product_variant_id', DB::raw('SUM(d.quantity) as qty'),
                DB::raw('COALESCE(NULLIF(v.cost, 0), p.cost, 0) as fallback_cost'))
            ->get();
        if ($rows->isEmpty()) {
            return 0.0;
        }

        $avg = $this->averageCostBulk(
            $rows->pluck('product_id')->unique()->values()->all(),
            $rows->pluck('product_variant_id')->filter()->unique()->values()->all(),
            $end, $warehouseId, $warehouseIds
        );
        $total = 0.0;
        foreach ($rows as $r) {
            $cost = (float) ($avg[$r->product_id.':'.($r->product_variant_id ?? 'null')] ?? 0);
            $total += (float) $r->qty * ($cost > 0 ? $cost : (float) $r->fallback_cost);
        }

        return $total;
    }

    /**
     * Revenue and parts cost from service / repair jobs delivered in the period.
     *
     * Delivery is the point of realisation for a repair job: it is where the parts
     * leave stock and where their cost is snapshotted onto the line, mirroring the way
     * a sale is realised when it is marked completed.
     *
     * @return array{revenue: float, parts_cost: float, profit: float, count: int}
     */
    protected function serviceJobTotals(string $start, string $end, ?int $warehouseId, array $warehouseIds): array
    {
        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->endOfDay();

        // Jobs with no warehouse (labour-only, or created before warehouses were tracked
        // on the job) belong to no single warehouse, so they only surface unfiltered.
        $scopeWarehouse = function ($q, string $column) use ($warehouseId, $warehouseIds) {
            return $warehouseId
                ? $q->where($column, $warehouseId)
                : $q->where(fn ($w) => $w->whereIn($column, $warehouseIds)->orWhereNull($column));
        };

        $jobs = ServiceJob::whereNull('deleted_at')
            ->where('status', 'delivered')
            ->whereBetween('delivered_at', [$from, $to]);
        $scopeWarehouse($jobs, 'warehouse_id');

        $revenue = (float) (clone $jobs)->sum('total_amount');
        $count = (int) (clone $jobs)->count();

        $parts = ServiceJobItem::join('service_jobs as sj', 'sj.id', '=', 'service_job_items.service_job_id')
            ->whereNull('service_job_items.deleted_at')
            ->whereNull('sj.deleted_at')
            ->where('sj.status', 'delivered')
            ->where('service_job_items.type', 'part')
            ->whereBetween('sj.delivered_at', [$from, $to]);
        $scopeWarehouse($parts, 'sj.warehouse_id');

        $partsCost = (float) $parts->sum(
            DB::raw('service_job_items.cost * service_job_items.quantity')
        );

        return [
            'revenue' => $revenue,
            'parts_cost' => $partsCost,
            'profit' => $revenue - $partsCost,
            'count' => $count,
        ];
    }

    /**
     * Set-based average cost by (product,variant) at end date.
     * AVG = (Σ purchases qty*cost + Σ adjustments(±qty)*product.cost) / (Σ purchases qty + Σ adjustments qty)
     */
    protected function averageCostBulk(array $productIds, array $variantIds, string $end, ?int $warehouseId, array $warehouseIds): array
    {
        $key = fn ($pid, $vid) => $pid.':'.($vid ?? 'null');

        // Purchases up to end
        $pIn = PurchaseDetail::join('purchases as p', 'p.id', '=', 'purchase_details.purchase_id')
            ->where('p.statut', 'received')
            ->whereNull('p.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('p.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('p.warehouse_id', $warehouseIds))
            ->whereIn('purchase_details.product_id', $productIds)
            ->where('p.date', '<=', $end)
            ->select(
                'purchase_details.product_id',
                'purchase_details.product_variant_id',
                DB::raw('SUM(purchase_details.quantity) as qty'),
                DB::raw('SUM(purchase_details.quantity * purchase_details.cost) as cost')
            )
            ->groupBy('purchase_details.product_id', 'purchase_details.product_variant_id')
            ->get()
            ->keyBy(fn ($r) => $key($r->product_id, $r->product_variant_id));

        // Adjustments up to end (valued at product.cost)
        $adj = AdjustmentDetail::join('adjustments as a', 'a.id', '=', 'adjustment_details.adjustment_id')
            ->whereNull('a.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('a.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('a.warehouse_id', $warehouseIds))
            ->whereIn('adjustment_details.product_id', $productIds)
            ->where('a.date', '<=', $end)
            ->leftJoin('products as pr', 'pr.id', '=', 'adjustment_details.product_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'adjustment_details.product_variant_id')
            ->select(
                'adjustment_details.product_id',
                'adjustment_details.product_variant_id',
                DB::raw("SUM(CASE WHEN adjustment_details.type='add' THEN adjustment_details.quantity ELSE -adjustment_details.quantity END) as qty"),
                DB::raw("SUM(CASE WHEN adjustment_details.type='add' THEN adjustment_details.quantity ELSE -adjustment_details.quantity END) * COALESCE(NULLIF(pv.cost,0), pr.cost, 0) as cost")
            )
            ->groupBy('adjustment_details.product_id', 'adjustment_details.product_variant_id')
            ->get()
            ->keyBy(fn ($r) => $key($r->product_id, $r->product_variant_id));

        // Build map avg cost per key
        $avg = [];
        // unify keys from purchases/adjustments
        $keys = collect(array_unique(array_merge($pIn->keys()->all(), $adj->keys()->all())));
        foreach ($keys as $kstr) {
            $pq = (float) ($pIn[$kstr]->qty ?? 0);
            $pc = (float) ($pIn[$kstr]->cost ?? 0);
            $aq = (float) ($adj[$kstr]->qty ?? 0);
            $ac = (float) ($adj[$kstr]->cost ?? 0);

            $qty = $pq + $aq;
            $cost = $pc + $ac;
            $avg[$kstr] = $qty > 0 ? ($cost / $qty) : 0.0;
        }

        return $avg;
    }
}











