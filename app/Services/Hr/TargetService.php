<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\HrTarget;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-B. Monthly sales targets.
 *
 * Achieved = net sales of the month as ProfitService defines them:
 *   Σ (GrandTotal − TaxNet − shipping) of completed, non-deleted sales
 *   − Σ (GrandTotal − TaxNet − shipping) of received, non-deleted returns.
 *
 * Seller target: sales credited to the employee's login the same way
 * commissions credit a seller (CommissionService::saleAgentId): the sale's
 * sales agent belongs to that login, or the sale has no agent and that login
 * made it. A return counts against the seller of the sale it returns (or the
 * login that recorded it when it has no sale).
 * Branch target: sales and returns of that warehouse.
 *
 * Bonus rule (optional): reach bonus_threshold_percent of the target →
 *   fixed: bonus_value; percent: bonus_value % of the achieved net sales.
 * A branch bonus is fixed and paid to every employee of the branch.
 * The bonus goes into the payroll run as "target bonus". Sales commissions
 * (CommissionService) are separate and unchanged — see the HR doc.
 */
class TargetService
{
    /** Net sales credited to a seller login, or of a branch, in [from, to]. */
    public function netSales(string $from, string $to, ?int $userId, ?int $warehouseId): float
    {
        if ($userId === null && $warehouseId === null) {
            return 0.0;
        }
        $agentIds = $userId !== null
            ? DB::table('sales_agents')->where('user_id', $userId)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
        $credited = function ($q, string $alias) use ($userId, $agentIds) {
            $q->where(function ($w) use ($alias, $userId, $agentIds) {
                if ($agentIds) {
                    $w->whereIn("$alias.sales_agent_id", $agentIds);
                }
                $w->orWhere(fn ($o) => $o->whereNull("$alias.sales_agent_id")->where("$alias.user_id", $userId));
            });
        };

        $sales = DB::table('sales as s')
            ->where('s.statut', 'completed')->whereNull('s.deleted_at')
            ->whereBetween('s.date', [$from, $to])
            ->when($warehouseId !== null, fn ($q) => $q->where('s.warehouse_id', $warehouseId))
            ->when($userId !== null, fn ($q) => $credited($q, 's'))
            ->selectRaw('COALESCE(SUM(s.GrandTotal - COALESCE(s.TaxNet,0) - COALESCE(s.shipping,0)),0) AS net')
            ->value('net');

        $returns = DB::table('sale_returns as r')
            ->leftJoin('sales as rs', 'rs.id', '=', 'r.sale_id')
            ->where('r.statut', 'received')->whereNull('r.deleted_at')
            ->whereBetween('r.date', [$from, $to])
            ->when($warehouseId !== null, fn ($q) => $q->where('r.warehouse_id', $warehouseId))
            ->when($userId !== null, fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($withSale) => $credited($withSale->whereNotNull('r.sale_id'), 'rs'))
                ->orWhere(fn ($noSale) => $noSale->whereNull('r.sale_id')->where('r.user_id', $userId))))
            ->selectRaw('COALESCE(SUM(r.GrandTotal - COALESCE(r.TaxNet,0) - COALESCE(r.shipping,0)),0) AS net')
            ->value('net');

        return round((float) $sales - (float) $returns, 2);
    }

    /** Target vs achieved and the bonus it earns. */
    public function evaluate(HrTarget $target): array
    {
        $start = Carbon::parse((string) $target->month)->startOfMonth();
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();

        $userId = null;
        $linked = true;
        if ($target->scope === 'employee') {
            $userId = DB::table('employees')->where('id', $target->employee_id)->value('user_id');
            $linked = $userId !== null;
        }
        $achieved = $linked ? $this->netSales($from, $to, $userId !== null ? (int) $userId : null,
            $target->scope === 'warehouse' ? (int) $target->warehouse_id : null) : 0.0;
        // Rounded down so a screen never shows 100% for a target that was missed.
        $percent = $target->target_amount > 0 ? floor(round($achieved / $target->target_amount * 1000, 6)) / 10 : 0.0;

        // Compare amounts, not the rounded percent (99.96% must not count as 100%).
        $reached = $target->bonus_type && $target->bonus_threshold_percent !== null && $target->target_amount > 0
            && round($achieved, 2) >= round($target->target_amount * (float) $target->bonus_threshold_percent / 100, 2);
        $bonus = 0.0;
        if ($reached) {
            $bonus = $target->bonus_type === 'percent'
                ? max(0.0, round($achieved * (float) $target->bonus_value / 100, 2))
                : round((float) $target->bonus_value, 2);
        }

        return [
            'achieved' => $achieved,
            'percent' => $percent,
            'remaining' => round(max(0.0, $target->target_amount - $achieved), 2),
            'reached' => (bool) $reached,
            'bonus' => $bonus,
            'linked' => $linked,
        ];
    }

    /**
     * Target bonus for the payroll run: the employee's own seller target plus
     * their branch's target.
     *
     * @return array{amount: float, items: array}
     */
    public function bonusFor(Employee $employee, Carbon $month): array
    {
        $targets = HrTarget::whereNull('deleted_at')
            ->whereDate('month', $month->copy()->startOfMonth()->toDateString())
            ->where(function ($q) use ($employee) {
                $q->where(fn ($e) => $e->where('scope', 'employee')->where('employee_id', $employee->id));
                if ($employee->warehouse_id) {
                    $q->orWhere(fn ($w) => $w->where('scope', 'warehouse')->where('warehouse_id', $employee->warehouse_id));
                }
            })
            ->orderBy('scope')->get();

        $items = [];
        $amount = 0.0;
        foreach ($targets as $target) {
            $result = $this->evaluate($target);
            $amount += $result['bonus'];
            $items[] = [
                'target_id' => $target->id,
                'scope' => $target->scope,
                'target' => (float) $target->target_amount,
                'achieved' => $result['achieved'],
                'percent' => $result['percent'],
                'bonus' => $result['bonus'],
            ];
        }

        return ['amount' => round($amount, 2), 'items' => $items];
    }
}
