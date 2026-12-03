<?php

declare(strict_types=1);

namespace App\Services;

use App\Traits\CalculatesCogsAndAverageCost;
use Illuminate\Support\Facades\DB;

/**
 * The one profit definition used by the Profit & Loss report, the profit-by-
 * dimension report and the topbar Today's summary.
 *
 *   net sales      = Σ (GrandTotal − TaxNet − shipping) of completed sales
 *   returns (net)  = Σ (GrandTotal − TaxNet − shipping) of received sale returns
 *   net revenue    = net sales − returns (net) + service revenue
 *   net COGS       = cost of sold qty (FIFO / average) − cost of returned qty
 *   gross profit   = net revenue − net COGS − service parts cost
 *   net profit     = gross profit − expenses
 *
 * VAT is owed to the tax authority and shipping is passed through, so neither
 * is revenue. Revenue and COGS use the same sale scope (completed, not deleted,
 * by sale date, warehouse, optional seller).
 */
class ProfitService
{
    use CalculatesCogsAndAverageCost;

    /**
     * @param  int|null  $warehouseId  one warehouse, or null for all of $warehouseIds
     * @param  int[]  $warehouseIds  warehouses the caller may see
     * @param  int|null  $userId  only this seller's documents (null = everyone)
     */
    public function summary(string $from, string $to, ?int $warehouseId, array $warehouseIds, ?int $userId = null): array
    {
        $sales = $this->completedSalesScope(DB::table('sales as s'), 's', $warehouseId, $warehouseIds, $userId)
            ->whereBetween('s.date', [$from, $to])
            ->selectRaw('COUNT(*) AS c, COALESCE(SUM(s.GrandTotal),0) AS gross, COALESCE(SUM(s.TaxNet),0) AS tax,
                COALESCE(SUM(s.shipping),0) AS shipping, COALESCE(SUM(s.discount),0) AS discount')
            ->first();

        $returns = DB::table('sale_returns as r')
            ->where('r.statut', 'received')
            ->whereNull('r.deleted_at')
            ->whereBetween('r.date', [$from, $to])
            ->when($warehouseId, fn ($q) => $q->where('r.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('r.warehouse_id', $warehouseIds))
            ->when($userId, fn ($q) => $q->where('r.user_id', $userId))
            ->selectRaw('COUNT(*) AS c, COALESCE(SUM(r.GrandTotal),0) AS gross,
                COALESCE(SUM(r.GrandTotal - COALESCE(r.TaxNet,0) - COALESCE(r.shipping,0)),0) AS net')
            ->first();

        $expenses = (float) DB::table('expenses')
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->sum('amount');

        $cogs = $this->cogsForPeriod($from, $to, $warehouseId, $warehouseIds, $userId);
        $returnedCost = $this->returnedCostForPeriod($from, $to, $warehouseId, $warehouseIds, $userId);
        $service = $userId ? ['revenue' => 0.0, 'parts_cost' => 0.0, 'profit' => 0.0, 'count' => 0]
            : $this->serviceJobTotals($from, $to, $warehouseId, $warehouseIds);

        $salesNet = (float) $sales->gross - (float) $sales->tax - (float) $sales->shipping;
        $returnsNet = (float) $returns->net;
        $netRevenue = $salesNet - $returnsNet + $service['revenue'];
        $cogsFifo = $cogs['fifo'] - $returnedCost;
        $cogsAvg = $cogs['avg'] - $returnedCost;
        $grossFifo = $netRevenue - $cogsFifo - $service['parts_cost'];
        $grossAvg = $netRevenue - $cogsAvg - $service['parts_cost'];

        return array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, [
            'sales_count' => (int) $sales->c,
            'sales_gross' => (float) $sales->gross,
            'sales_tax' => (float) $sales->tax,
            'sales_shipping' => (float) $sales->shipping,
            'sales_discount' => (float) $sales->discount,
            'sales_net' => $salesNet,
            'returns_count' => (int) $returns->c,
            'returns_gross' => (float) $returns->gross,
            'returns_net' => $returnsNet,
            'service_revenue' => (float) $service['revenue'],
            'service_parts_cost' => (float) $service['parts_cost'],
            'service_count' => (int) $service['count'],
            'net_revenue' => $netRevenue,
            'cogs_sold_fifo' => (float) $cogs['fifo'],
            'cogs_sold_avg' => (float) $cogs['avg'],
            'cogs_returned' => $returnedCost,
            'cogs_fifo' => $cogsFifo,
            'cogs_avg' => $cogsAvg,
            'gross_profit_fifo' => $grossFifo,
            'gross_profit_avg' => $grossAvg,
            'expenses' => $expenses,
            'net_profit_fifo' => $grossFifo - $expenses,
            'net_profit_avg' => $grossAvg - $expenses,
        ]);
    }

    /** Warehouses a user may report on: all live ones, or their assignments. */
    public static function warehouseIdsFor($user): array
    {
        if ($user->is_all_warehouses) {
            return DB::table('warehouses')->whereNull('deleted_at')->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return DB::table('user_warehouse')->where('user_id', $user->id)->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all();
    }
}
