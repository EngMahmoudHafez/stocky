<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\Leave;
use App\Models\PayrollRunLine;
use App\Services\Hr\AdvanceService;
use App\Services\Hr\AttendanceCalculator;
use App\Services\Hr\AttendanceClockService;
use App\Services\Hr\HrAccess;
use App\Services\Hr\HrSettings;
use App\Services\Hr\Payslip;
use App\Services\Hr\TargetService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 – W2-B. «حسابي»: the signed-in user's own employee record.
 *
 * Every endpoint resolves the employee from the login (employees.user_id);
 * no employee id is ever taken from the request, so one employee can never
 * read or change another's data.
 */
class SelfServiceController extends Controller
{
    public function __construct(private HrAccess $access) {}

    private function me(Request $request): Employee
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_self_service');
        $employee = $this->access->employeeOf($user);
        abort_unless($employee !== null, 404, __('hr.not_linked'));

        return $employee;
    }

    /** Profile, today's attendance and the clock button state. */
    public function profile(Request $request)
    {
        $employee = $this->me($request)->load('office_shift', 'company:id,name', 'department:id,department', 'designation:id,designation');
        $open = app(AttendanceClockService::class)->openRow($employee);
        $today = Attendance::whereNull('deleted_at')->where('employee_id', $employee->id)
            ->whereDate('date', Carbon::today()->toDateString())->first();
        $branch = $employee->warehouse_id
            ? DB::table('warehouses')->where('id', $employee->warehouse_id)->first(['id', 'name', 'latitude', 'longitude', 'geofence_radius'])
            : null;

        return response()->json([
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->username,
                'company' => $employee->company->name ?? null,
                'department' => $employee->department->department ?? null,
                'designation' => $employee->designation->designation ?? null,
                'shift' => $employee->office_shift->name ?? null,
                'remaining_leave' => (int) $employee->remaining_leave,
                'total_leave' => (int) $employee->total_leave,
                'branch' => $branch ? ['id' => $branch->id, 'name' => $branch->name, 'has_location' => $branch->latitude !== null] : null,
            ],
            'clock' => [
                'state' => $open ? 'in' : ($today ? 'done' : 'out'),
                'open' => $open ? ['date' => $open->date, 'clock_in' => $open->clock_in] : null,
                'today' => $today ? ['clock_in' => $today->clock_in, 'clock_out' => $today->clock_out, 'late_time' => $today->late_time, 'total_work' => $today->total_work] : null,
                'gps_enforced' => app(HrSettings::class)->get('gps_enforced') === 1,
            ],
            // This month's own and branch targets with progress so far. Branch
            // sales figures are not the employee's own data: percent and own bonus only.
            'targets' => Schema::hasTable('hr_targets')
                ? array_map(fn ($item) => $item['scope'] === 'employee' ? $item
                    : array_diff_key($item, ['achieved' => 1, 'target' => 1]),
                    app(TargetService::class)->bonusFor($employee, Carbon::today()->startOfMonth())['items'])
                : [],
        ]);
    }

    /** Clock in, or clock out when a row is open. */
    public function clock(Request $request)
    {
        $employee = $this->me($request);
        $data = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
        ]);

        $result = app(AttendanceClockService::class)->clock($employee, $request->user('api'), $data, (string) $request->ip());
        $row = $result['attendance'];

        return response()->json([
            'success' => true,
            'action' => $result['action'],
            'distance' => $result['distance'] !== null ? (int) round($result['distance']) : null,
            'attendance' => ['date' => $row->date, 'clock_in' => $row->clock_in, 'clock_out' => $row->clock_out,
                'late_time' => $row->late_time, 'total_work' => $row->total_work],
        ]);
    }

    /** Own attendance for a month (YYYY-MM, default current). */
    public function attendance(Request $request)
    {
        $employee = $this->me($request);
        $month = $this->month($request);

        $rows = Attendance::whereNull('deleted_at')->where('employee_id', $employee->id)
            ->whereBetween('date', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->orderBy('date')->get(['id', 'date', 'clock_in', 'clock_out', 'late_time', 'depart_early', 'overtime', 'total_work', 'clock_in_out']);

        return response()->json(['month' => $month->format('Y-m'), 'attendances' => $rows]);
    }

    /** Own leave requests, leave types and balance. */
    public function leaves(Request $request)
    {
        $employee = $this->me($request);
        $rows = Leave::whereNull('leaves.deleted_at')->where('leaves.employee_id', $employee->id)
            ->leftJoin('leave_types', 'leave_types.id', '=', 'leaves.leave_type_id')
            ->orderByDesc('leaves.start_date')->orderByDesc('leaves.id')->limit(100)
            ->get(['leaves.id', 'leaves.start_date', 'leaves.end_date', 'leaves.days', 'leaves.reason', 'leaves.status', 'leave_types.title as leave_type']);

        return response()->json([
            'leaves' => $rows,
            'leave_types' => DB::table('leave_types')->whereNull('deleted_at')->orderBy('title')->get(['id', 'title']),
            'remaining_leave' => (int) $employee->remaining_leave,
            'pending_days' => $this->pendingDays($employee->id),
        ]);
    }

    /**
     * Request a leave. Always pending (HR approves, which is when the balance
     * moves); refused when it plus other pending requests exceed the balance.
     */
    public function storeLeave(Request $request)
    {
        $employee = $this->me($request)->load('office_shift');
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->whereNull('deleted_at')],
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'reason' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($employee, $data) {
            // Serialise this employee's requests so two at once can't both pass the balance check.
            $locked = Employee::whereKey($employee->id)->lockForUpdate()->first();
            $workDays = AttendanceCalculator::workDays($employee);
            $days = 0;
            foreach (CarbonPeriod::create($data['start_date'], $data['end_date']) as $date) {
                if (in_array(strtolower($date->format('l')), $workDays, true)) {
                    $days++;
                }
            }
            if ($days === 0) {
                throw ValidationException::withMessages(['start_date' => __('hr.leave_no_working_days')]);
            }
            $available = (int) $locked->remaining_leave - $this->pendingDays($employee->id);
            if ($days > $available) {
                throw ValidationException::withMessages(['start_date' => __('hr.leave_insufficient', ['remaining' => max(0, $available)])]);
            }

            $leave = Leave::create([
                'employee_id' => $employee->id,
                'company_id' => $employee->company_id,
                'department_id' => $employee->department_id,
                'leave_type_id' => (int) $data['leave_type_id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'days' => (string) $days,
                'reason' => $data['reason'] ?? null,
                'status' => 'pending',
            ]);

            return response()->json(['success' => true, 'id' => $leave->id, 'days' => $days]);
        });
    }

    /** Cancel an own pending request. Someone else's is "not found". */
    public function cancelLeave(Request $request, $id)
    {
        $employee = $this->me($request);
        $leave = Leave::whereNull('deleted_at')->where('employee_id', $employee->id)->findOrFail($id);
        if ($leave->status !== 'pending') {
            throw ValidationException::withMessages(['leave' => __('hr.leave_not_pending')]);
        }
        Leave::whereKey($leave->id)->update(['deleted_at' => now()]); // deleted_at is not fillable on Leave

        return response()->json(['success' => true]);
    }

    /** Own payslips: lines of approved or paid runs. */
    public function payslips(Request $request)
    {
        $employee = $this->me($request);
        $rows = $this->ownLines($employee->id)
            ->orderByDesc('payroll_runs.month')->limit(36)
            ->get(['payroll_run_lines.id', 'payroll_runs.month', 'payroll_runs.Ref', 'payroll_runs.status', 'payroll_run_lines.net_pay'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'month' => substr((string) $r->month, 0, 7), 'Ref' => $r->Ref,
                'status' => $r->status, 'net_pay' => round((float) $r->net_pay, 2)]);

        return response()->json(['payslips' => $rows]);
    }

    /** One own payslip; another employee's, or a draft's, is "not found". */
    public function payslip(Request $request, $id)
    {
        $employee = $this->me($request);
        $lineId = $this->ownLines($employee->id)->where('payroll_run_lines.id', (int) $id)->value('payroll_run_lines.id');
        abort_unless($lineId !== null, 404);

        return response()->json(Payslip::present(PayrollRunLine::findOrFail($lineId)));
    }

    /** Own advances with what is left to recover. */
    public function advances(Request $request)
    {
        $employee = $this->me($request);
        $rows = EmployeeAdvance::where('employee_id', $employee->id)->where('status', '!=', 'cancelled')
            ->orderByDesc('date')->orderByDesc('id')
            ->get(['id', 'Ref', 'date', 'amount', 'installments', 'installment_amount', 'start_month', 'recovered_amount', 'status', 'reason'])
            ->map(fn (EmployeeAdvance $a) => $a->toArray() + ['remaining' => $a->remaining()]);

        return response()->json([
            'advances' => $rows,
            'outstanding' => app(AdvanceService::class)->outstanding($employee->id),
        ]);
    }

    private function pendingDays(int $employeeId): int
    {
        return (int) Leave::whereNull('deleted_at')->where('employee_id', $employeeId)->where('status', 'pending')
            ->get(['days'])->sum(fn ($l) => (int) $l->days);
    }

    private function ownLines(int $employeeId)
    {
        return DB::table('payroll_run_lines')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
            ->whereNull('payroll_runs.deleted_at')
            ->whereIn('payroll_runs.status', ['approved', 'paid'])
            ->where('payroll_run_lines.employee_id', $employeeId);
    }

    private function month(Request $request): Carbon
    {
        $value = (string) $request->query('month', '');

        return preg_match('/^\d{4}-\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfDay() : Carbon::today()->startOfMonth();
    }
}
