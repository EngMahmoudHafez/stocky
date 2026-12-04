<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Services\Hr\HrAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 – W2-B. One-off bonuses and deductions per employee per month
 * (مكافآت وخصومات). They feed that month's payroll run; once the run is
 * approved they are locked (payroll_run_line_id set).
 */
class AdjustmentsController extends Controller
{
    public function __construct(private HrAccess $access) {}

    public function index(Request $request)
    {
        $this->access->authorize($request->user('api'), 'hr_adjustments');

        $limit = (int) ($request->limit ?: 10);
        $query = EmployeeAdjustment::query()->whereNull('employee_adjustments.deleted_at')
            ->leftJoin('employees', 'employees.id', '=', 'employee_adjustments.employee_id')
            ->when($request->filled('month'), fn ($q) => $q->whereDate('employee_adjustments.month', $this->month($request->month)->toDateString()))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_adjustments.employee_id', (int) $request->employee_id))
            ->when($request->filled('type'), fn ($q) => $q->where('employee_adjustments.type', $request->type))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w
                ->where('employees.username', 'LIKE', "%{$request->search}%")
                ->orWhere('employee_adjustments.reason', 'LIKE', "%{$request->search}%")));
        $total = (clone $query)->count();
        $sort = in_array($request->SortField, ['month', 'amount', 'id'], true) ? $request->SortField : 'id';
        $rows = $query->orderBy('employee_adjustments.'.$sort, $request->SortType === 'asc' ? 'asc' : 'desc')
            ->when($limit > 0, fn ($q) => $q->offset(max(0, ((int) $request->page ?: 1) - 1) * $limit)->limit($limit))
            ->get(['employee_adjustments.*', 'employees.username as employee_name'])
            ->map(fn ($a) => $a->toArray() + ['locked' => $a->payroll_run_line_id !== null]);

        return response()->json([
            'adjustments' => $rows,
            'totalRows' => $total,
            'employees' => Employee::whereNull('deleted_at')->whereNull('leaving_date')->orderBy('username')->get(['id', 'username']),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_adjustments');
        $data = $this->validated($request);

        $row = EmployeeAdjustment::create($data + ['user_id' => $user->id]);

        return response()->json(['success' => true, 'id' => $row->id]);
    }

    public function update(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_adjustments');
        $row = EmployeeAdjustment::whereNull('deleted_at')->findOrFail($id);
        $this->assertOpen($row);

        $row->update($this->validated($request));

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_adjustments');
        $row = EmployeeAdjustment::whereNull('deleted_at')->findOrFail($id);
        $this->assertOpen($row);

        $row->update(['deleted_at' => now()]);

        return response()->json(['success' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'month' => ['required', 'regex:/^\d{4}-\d{2}(-\d{2})?$/'],
            'type' => ['required', Rule::in(['bonus', 'deduction'])],
            'amount' => 'required|numeric|gt:0|max:99999999',
            'reason' => 'required|string|max:191',
        ]);
        $data['month'] = $this->month($data['month'])->toDateString();

        // A month whose payroll run is already approved or paid is closed.
        $closed = \Illuminate\Support\Facades\Schema::hasTable('payroll_run_lines') && \DB::table('payroll_run_lines')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
            ->whereNull('payroll_runs.deleted_at')
            ->where('payroll_run_lines.employee_id', (int) $data['employee_id'])
            ->whereDate('payroll_runs.month', $data['month'])
            ->whereIn('payroll_runs.status', ['approved', 'paid'])
            ->exists();
        if ($closed) {
            throw ValidationException::withMessages(['month' => __('hr.adjustment_locked')]);
        }

        return $data;
    }

    private function assertOpen(EmployeeAdjustment $row): void
    {
        if ($row->payroll_run_line_id !== null) {
            throw ValidationException::withMessages(['adjustment' => __('hr.adjustment_locked')]);
        }
    }

    private function month(string $value): Carbon
    {
        return Carbon::parse(strlen($value) === 7 ? $value.'-01' : $value)->startOfMonth();
    }
}
