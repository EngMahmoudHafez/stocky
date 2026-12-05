<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\HrTarget;
use App\Services\Hr\HrAccess;
use App\Services\Hr\TargetService;
use App\Services\ProfitService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 – W2-B. Monthly sales targets (التارجت) per seller or branch, with
 * achievement on net sales and an optional bonus that feeds the payroll run.
 * Users see targets of the branches they may report on.
 */
class TargetsController extends Controller
{
    public function __construct(private HrAccess $access, private TargetService $targets) {}

    /** GET hr/targets?month=YYYY-MM → targets with achievement (the dashboard). */
    public function index(Request $request)
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_targets');
        $month = $this->month($request->month ?: now()->format('Y-m'));
        $visible = ProfitService::warehouseIdsFor($user);

        $rows = HrTarget::whereNull('hr_targets.deleted_at')
            ->whereDate('hr_targets.month', $month->toDateString())
            ->leftJoin('employees', 'employees.id', '=', 'hr_targets.employee_id')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'hr_targets.warehouse_id')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('hr_targets.scope', 'warehouse')->whereIn('hr_targets.warehouse_id', $visible))
                ->orWhere(fn ($e) => $e->where('hr_targets.scope', 'employee')->where(fn ($b) => $b
                    ->whereIn('employees.warehouse_id', $visible)
                    // Employees without a branch are visible to all-warehouse users only.
                    ->when($user->is_all_warehouses, fn ($n) => $n->orWhereNull('employees.warehouse_id')))))
            ->orderBy('hr_targets.scope')->orderBy('hr_targets.id')
            ->get(['hr_targets.*', 'employees.username as employee_name', 'warehouses.name as warehouse_name'])
            ->map(fn (HrTarget $t) => $t->toArray() + $this->targets->evaluate($t));

        return response()->json([
            'month' => $month->format('Y-m'),
            'targets' => $rows->values(),
            'employees' => DB::table('employees')->whereNull('deleted_at')->whereNull('leaving_date')
                ->orderBy('username')->get(['id', 'username', 'user_id', 'warehouse_id']),
            'warehouses' => DB::table('warehouses')->whereNull('deleted_at')->whereIn('id', $visible)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_targets');
        $data = $this->validated($request);
        $this->assertFree($data);

        try {
            $target = HrTarget::create($data + ['user_id' => $user->id]);
        } catch (QueryException $e) {
            // Two saves at once: the unique index refuses the second.
            throw ValidationException::withMessages(['month' => __('hr.target_exists')]);
        }

        return response()->json(['success' => true, 'id' => $target->id]);
    }

    public function update(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_targets');
        $target = HrTarget::whereNull('deleted_at')->findOrFail($id);
        $data = $this->validated($request);
        $this->assertFree($data, $target->id);

        $target->update($data);

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_targets');
        $target = HrTarget::whereNull('deleted_at')->findOrFail($id);
        // Free the month/seller slot for a new target (see the migration).
        $target->update(['deleted_at' => now(), 'scope_key' => $target->scope_key.'#'.$target->id]);

        return response()->json(['success' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-\d{2}(-\d{2})?$/'],
            'scope' => ['required', Rule::in(['employee', 'warehouse'])],
            'employee_id' => 'nullable|required_if:scope,employee|integer|exists:employees,id',
            'warehouse_id' => 'nullable|required_if:scope,warehouse|integer|exists:warehouses,id',
            'target_amount' => 'required|numeric|gt:0|max:9999999999',
            'bonus_threshold_percent' => 'nullable|numeric|gt:0|max:1000',
            'bonus_type' => ['nullable', Rule::in(['fixed', 'percent'])],
            'bonus_value' => 'nullable|numeric|min:0|max:99999999',
            'notes' => 'nullable|string|max:500',
        ]);

        $scopeId = $data['scope'] === 'employee' ? ($data['employee_id'] ?? null) : ($data['warehouse_id'] ?? null);
        if (! $scopeId) {
            throw ValidationException::withMessages(['scope' => __('hr.target_scope_invalid')]);
        }
        if ($data['scope'] === 'warehouse' && ($data['bonus_type'] ?? null) === 'percent') {
            throw ValidationException::withMessages(['bonus_type' => __('hr.target_percent_branch')]);
        }
        $hasRule = ! empty($data['bonus_type']) && ! empty($data['bonus_threshold_percent']) && (float) ($data['bonus_value'] ?? 0) > 0;

        return [
            'month' => $this->month($data['month'])->toDateString(),
            'scope' => $data['scope'],
            'employee_id' => $data['scope'] === 'employee' ? (int) $scopeId : null,
            'warehouse_id' => $data['scope'] === 'warehouse' ? (int) $scopeId : null,
            'scope_key' => ($data['scope'] === 'employee' ? 'e:' : 'w:').$scopeId,
            'target_amount' => round((float) $data['target_amount'], 2),
            'bonus_threshold_percent' => $hasRule ? round((float) $data['bonus_threshold_percent'], 2) : null,
            'bonus_type' => $hasRule ? $data['bonus_type'] : null,
            'bonus_value' => $hasRule ? round((float) $data['bonus_value'], 2) : 0,
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function assertFree(array $data, ?int $exceptId = null): void
    {
        $taken = HrTarget::whereNull('deleted_at')->whereDate('month', $data['month'])
            ->where('scope_key', $data['scope_key'])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['month' => __('hr.target_exists')]);
        }
    }

    private function month(string $value): Carbon
    {
        return Carbon::parse(strlen($value) === 7 ? $value.'-01' : $value)->startOfMonth();
    }
}
