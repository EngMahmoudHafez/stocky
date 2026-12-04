<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Employee;
use App\Services\Hr\AttendanceClockService;
use App\Services\Hr\HrAccess;
use App\Services\Hr\HrSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    private function month(Request $request): Carbon
    {
        $value = (string) $request->query('month', '');

        return preg_match('/^\d{4}-\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfDay() : Carbon::today()->startOfMonth();
    }
}
