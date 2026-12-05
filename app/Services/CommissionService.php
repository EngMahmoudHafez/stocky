<?php

namespace App\Services;

use App\Models\CommissionProgram;
use App\Models\CommissionReceipt;
use App\Models\CommissionRule;
use App\Models\Sale;
use App\Models\SaleCommission;
use App\Models\SalesAgent;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CommissionService
{
    /**
     * Calculate commission records for a sale. Kept for existing callers (sale
     * create/update, payment, manual "calculate"): it now recalculates, so a
     * later payment or edit is reflected instead of being skipped.
     *
     * @return SaleCommission[] rows created or changed
     */
    public function calculateForSale(Sale $sale): array
    {
        return $this->recalculate($sale);
    }

    /**
     * Bring the sale's commissions in line with the sale as it is now.
     *
     * - Pending rows are rewritten in place.
     * - Approved/paid rows are never touched; a difference becomes a new pending
     *   row (negative = clawback), so payouts already made stay auditable.
     * - A deleted or no-longer-completed sale targets zero for every rule.
     *
     * Call after a sale is created/edited, a payment is added/removed, a return
     * is created/edited/deleted for it.
     *
     * @return SaleCommission[] rows created or changed
     */
    public function recalculate(Sale $sale): array
    {
        return DB::transaction(function () use ($sale) {
            $sale = Sale::withoutGlobalScopes()->lockForUpdate()->find($sale->id) ?? $sale;
            $active = $sale->deleted_at === null && $sale->statut === 'completed';

            return $this->apply($sale, $active ? $this->targets($sale) : []);
        });
    }

    /**
     * Controllers call this AFTER their transaction commits, for every sale a
     * request touched (POS sale, edit, delete, return, payment). A deleted or
     * non-completed sale targets zero, so this also reverses. Never fails
     * the request: a commission error is logged, not shown to the cashier.
     */
    public function recalculateQuietly(int ...$saleIds): void
    {
        foreach (array_unique(array_filter($saleIds)) as $saleId) {
            try {
                $sale = Sale::withoutGlobalScopes()->find($saleId);
                if ($sale) {
                    $this->recalculate($sale);
                }
            } catch (\Throwable $e) {
                \Log::warning('Commission recalculation failed (non-blocking): '.$e->getMessage(), ['sale_id' => $saleId]);
            }
        }
    }

    /** Sale deleted / cancelled: pending commission disappears, paid commission is clawed back. */
    public function reverseForSale(Sale $sale): array
    {
        return DB::transaction(function () use ($sale) {
            return $this->apply($sale, []);
        });
    }

    /**
     * Desired commission per "ruleId:agentId" for the sale as it stands.
     *
     * @return array<string, array{rule: CommissionRule, agent_id: int, program_id: int, base: float, amount: float}>
     */
    protected function targets(Sale $sale): array
    {
        $targets = [];
        $agent = $this->resolveAgentForSale($sale);

        // Rules that already produced a row keep being evaluated with their own rule
        // and agent, even if either was deactivated since: deactivating an agent
        // must not claw back what they earned; only a sale change (return, edit,
        // delete, another agent on the sale) does.
        $ownerId = $this->saleAgentId($sale);
        $existing = SaleCommission::where('sale_id', $sale->id)->get(['commission_rule_id', 'sales_agent_id'])->toBase()->unique(fn ($r) => $r->commission_rule_id.':'.$r->sales_agent_id);
        foreach ($existing as $row) {
            $rule = CommissionRule::withTrashed()->find($row->commission_rule_id);
            if ($rule && $ownerId !== null && (int) $row->sales_agent_id === $ownerId) {
                $targets[$rule->id.':'.$ownerId] = $this->target($sale, $rule, $ownerId);
            }
        }

        if ($agent) {
            $date = $sale->date ? Carbon::parse($sale->date) : now();
            $programs = CommissionProgram::active()->validAt($date)
                ->with(['commissionRules' => fn ($q) => $q->active()->forAgent($agent->id)->orderBy('priority', 'desc')])
                ->get();
            foreach ($programs as $program) {
                foreach ($program->commissionRules as $rule) {
                    $targets[$rule->id.':'.$agent->id] = $this->target($sale, $rule, (int) $agent->id);
                }
            }
        }

        return $targets;
    }

    protected function target(Sale $sale, CommissionRule $rule, int $agentId): array
    {
        $base = $this->getBaseAmount($sale, $rule->source);
        $amount = 0.0;
        if ($base > 0 && ($rule->min_threshold === null || (float) $rule->min_threshold <= $base)) {
            $amount = $this->computeCommission($base, $rule);
        }

        return ['rule' => $rule, 'agent_id' => $agentId, 'program_id' => (int) $rule->commission_program_id,
            'base' => round($base, 4), 'amount' => round($amount, 4)];
    }

    /** Write the difference between $targets and the sale's current rows. */
    protected function apply(Sale $sale, array $targets): array
    {
        $rows = SaleCommission::where('sale_id', $sale->id)->lockForUpdate()->get();
        $keys = $rows->toBase()->map(fn ($r) => $r->commission_rule_id.':'.$r->sales_agent_id)->merge(array_keys($targets))->unique();
        $changed = [];

        foreach ($keys as $key) {
            $mine = $rows->filter(fn ($r) => $r->commission_rule_id.':'.$r->sales_agent_id === $key);
            $locked = (float) $mine->whereIn('status', ['approved', 'paid'])->sum('commission_amount');
            $pending = $mine->where('status', 'pending')->values();
            $target = $targets[$key] ?? null;
            if ($target !== null && $mine->where('status', 'cancelled')->isNotEmpty()) {
                continue; // a manager cancelled this commission: do not bring it back
            }
            $delta = round(($target['amount'] ?? 0.0) - $locked, 4);

            foreach ($pending->slice(abs($delta) > 0.0001 ? 1 : 0) as $extra) {
                $extra->delete();
            }
            if (abs($delta) <= 0.0001) {
                continue;
            }

            $first = $mine->first();
            $values = [
                'base_amount' => $target['base'] ?? 0,
                'commission_amount' => $delta,
                'calculated_at' => now(),
                'notes' => $locked != 0.0 ? 'Adjustment after sale change' : null,
            ];
            if ($pending->isNotEmpty()) {
                $pending->first()->update($values);
                $changed[] = $pending->first();
            } else {
                [$ruleId, $agentId] = array_map('intval', explode(':', $key));
                $changed[] = SaleCommission::create($values + [
                    'sale_id' => $sale->id,
                    'sales_agent_id' => $agentId,
                    'commission_program_id' => $target['program_id'] ?? (int) $first->commission_program_id,
                    'commission_rule_id' => $ruleId,
                    'status' => 'pending',
                ]);
            }
        }

        return $changed;
    }

    /** The sale's agent id, active or not (who owns its existing commission rows). */
    protected function saleAgentId(Sale $sale): ?int
    {
        if ($sale->sales_agent_id) {
            return (int) $sale->sales_agent_id;
        }
        $id = $sale->user_id ? SalesAgent::where('user_id', $sale->user_id)->value('id') : null;

        return $id ? (int) $id : null;
    }

    protected function resolveAgentForSale(Sale $sale): ?SalesAgent
    {
        if ($sale->sales_agent_id) {
            return SalesAgent::where('id', $sale->sales_agent_id)->where('is_active', true)->first();
        }
        if ($sale->user_id) {
            return SalesAgent::where('user_id', $sale->user_id)->where('is_active', true)->first();
        }
        return null;
    }

    /**
     * Commission base, net of VAT and shipping (they are not the agent's sale)
     * and of received returns against this sale.
     *  - sale_total:  net sale − net returns
     *  - paid_amount: the paid share of the net sale − net returns
     */
    protected function getBaseAmount(Sale $sale, string $source): float
    {
        $grand = (float) $sale->GrandTotal;
        $net = max(0.0, $grand - (float) $sale->TaxNet - (float) $sale->shipping);
        $returned = (float) DB::table('sale_returns')
            ->where('sale_id', $sale->id)->where('statut', 'received')->whereNull('deleted_at')
            ->sum(DB::raw('GrandTotal - COALESCE(TaxNet,0) - COALESCE(shipping,0)'));

        switch ($source) {
            case 'paid_amount':
                $paidShare = $grand > 0 ? min(1.0, max(0.0, (float) $sale->paid_amount / $grand)) : 0.0;
                $base = $net * $paidShare - $returned;
                break;
            case 'sale_total':
            default:
                $base = $net - $returned;
        }

        return max(0.0, $base);
    }

    protected function computeCommission(float $baseAmount, CommissionRule $rule): float
    {
        $value = (float) $rule->value;
        if ($rule->type === 'percentage') {
            $amount = round($baseAmount * ($value / 100), 4);
        } else {
            $amount = $value;
        }
        if ($rule->max_cap !== null && $amount > (float) $rule->max_cap) {
            $amount = (float) $rule->max_cap;
        }
        return max(0, $amount);
    }

    /**
     * Generate next Ref for commission receipt.
     */
    public function generateReceiptRef(): string
    {
        $prefix = 'CR-';
        $last = CommissionReceipt::withTrashed()->orderBy('id', 'desc')->first();
        $num = $last ? ((int) preg_replace('/^' . preg_quote($prefix, '/') . '/', '', $last->Ref) + 1) : 1;
        return $prefix . str_pad((string) $num, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Create a commission receipt and mark selected commissions as paid.
     */
    public function createReceiptAndMarkPaid(
        int $salesAgentId,
        array $commissionIds,
        string $ref,
        float $amount,
        $paidAt,
        ?int $paymentMethodId = null,
        ?string $notes = null
    ): CommissionReceipt {
        return DB::transaction(function () use ($salesAgentId, $commissionIds, $ref, $amount, $paidAt, $paymentMethodId, $notes) {
            $receipt = CommissionReceipt::create([
                'sales_agent_id' => $salesAgentId,
                'Ref' => $ref,
                'amount' => $amount,
                'paid_at' => $paidAt,
                'payment_method_id' => $paymentMethodId,
                'notes' => $notes,
            ]);
            SaleCommission::whereIn('id', $commissionIds)
                ->where('sales_agent_id', $salesAgentId)
                ->where('status', 'approved')
                ->update(['status' => 'paid', 'commission_receipt_id' => $receipt->id]);

            // A commission payout is a cost: mirror it as a "عمولات" expense so it
            // reaches the P&L, booked to the branch of the paid sales when they
            // all share one, otherwise to the default warehouse.
            if ($amount > 0) {
                $warehouses = Sale::whereIn('id', SaleCommission::where('commission_receipt_id', $receipt->id)->pluck('sale_id'))
                    ->distinct()->pluck('warehouse_id');
                app(PayoutExpenseService::class)->sync('commission_receipt', (int) $receipt->id, PayoutExpenseService::COMMISSIONS, [
                    'date' => Carbon::parse($paidAt)->toDateString(),
                    'amount' => $amount,
                    'payment_method_id' => $paymentMethodId,
                    'warehouse_id' => $warehouses->count() === 1 ? (int) $warehouses->first() : null,
                    'details' => 'Commission '.$ref.' — '.(SalesAgent::whereKey($salesAgentId)->value('name') ?? ''),
                ]);
            }

            return $receipt->fresh();
        });
    }
}
