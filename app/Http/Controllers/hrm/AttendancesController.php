<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Services\Hr\AttendanceCalculator;
use App\Services\Hr\HrAccess;
use Carbon\Carbon;
use DateTime;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AttendancesController extends Controller
{
    // ----------- GET ALL  Attendance --------------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Attendance::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];
        $attendances = Attendance::with('employee', 'company')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
         // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('date', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('employee', function ($q) use ($request) {
                                $q->where('username', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('company', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });
        $totalRows = $attendances->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $attendances = $attendances->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        // GPS coordinates are personal data: only for roles with attendance_location.
        $showLocation = app(HrAccess::class)->can($user, 'attendance_location');
        $warehouseNames = \DB::table('warehouses')->pluck('name', 'id');

        foreach ($attendances as $attendance) {
            $item = [];
            $item['id'] = $attendance->id;
            $item['open'] = (int) $attendance->clock_in_out === 1;
            $item['late_time'] = $attendance->late_time;
            $item['warehouse_name'] = $attendance->warehouse_id ? ($warehouseNames[$attendance->warehouse_id] ?? null) : null;
            if ($showLocation) {
                foreach (['clock_in', 'clock_out'] as $side) {
                    $item[$side.'_lat'] = $attendance->{$side.'_lat'};
                    $item[$side.'_lng'] = $attendance->{$side.'_lng'};
                    $item[$side.'_accuracy'] = $attendance->{$side.'_accuracy'};
                    $item[$side.'_distance'] = $attendance->{$side.'_distance'};
                }
            }
            $item['date'] = $attendance->date;
            $item['clock_in'] = $attendance->clock_in;
            $item['clock_out'] = $attendance->clock_out;
            $item['total_work'] = $attendance->total_work;
            $item['company_id'] = $attendance['company']->id;
            $item['employee_id'] = $attendance['employee']->id;
            $item['company_name'] = $attendance['company']->name;
            $item['employee_username'] = $attendance['employee']->username;

            $data[] = $item;
        }

        return response()->json([
            'attendances' => $data,
            'totalRows' => $totalRows,
            'show_location' => $showLocation,
        ]);
    }

    public function create(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Attendance::class);

        $companies = Company::where('deleted_at', '=', null)->get(['id', 'name']);

        return response()->json([
            'companies' => $companies,
        ]);

    }

    // ----------- Store new Attendance --------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Attendance::class);

        $data = $this->attendanceData($request);
        $data['user_id'] = auth()->user()->id;
        $data['clock_in_ip'] = (string) $request->ip();
        $data['clock_out_ip'] = (string) $request->ip();

        Attendance::create($data);

        return response()->json(['success' => true]);
    }

    /**
     * Validate a manual attendance entry and compute late / early / overtime
     * against the employee's shift for that weekday (AttendanceCalculator).
     * One record per employee and day. Manual entries are never GPS-checked.
     */
    private function attendanceData(Request $request, ?int $ignoreId = null): array
    {
        $this->validate($request, [
            'company_id' => 'required|integer|exists:companies,id',
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date',
            'clock_in' => 'required|string',
            'clock_out' => 'required|string',
        ]);

        $date = Carbon::parse($request->date)->toDateString();
        $clockIn = AttendanceCalculator::timeOn($date, $request->clock_in);
        $clockOut = AttendanceCalculator::timeOn($date, $request->clock_out);
        if (! $clockIn || ! $clockOut) {
            throw ValidationException::withMessages([
                ($clockIn ? 'clock_out' : 'clock_in') => __('Enter the time as HH:MM.'),
            ]);
        }
        if ($clockOut->lte($clockIn)) {
            $clockOut->addDay(); // worked past midnight
        }

        $duplicate = Attendance::whereNull('deleted_at')
            ->where('employee_id', $request->employee_id)
            ->whereDate('date', $date)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['date' => __('This employee already has attendance on this day.')]);
        }

        $employee = Employee::with('office_shift')->findOrFail($request->employee_id);

        return [
            'employee_id' => (int) $request->employee_id,
            'company_id' => (int) $request->company_id,
            'warehouse_id' => $employee->warehouse_id,
            'date' => $date,
            'status' => 'present',
            'clock_in_out' => 0,
        ] + AttendanceCalculator::figures($employee, $date, $clockIn, $clockOut);
    }

    // ------------ function show -----------\\

    public function show($id)
    {
        //

    }

    // ------------ function edit -----------\\

    public function edit(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Attendance::class);

        $companies = Company::where('deleted_at', '=', null)->get(['id', 'name']);

        return response()->json([
            'companies' => $companies,
        ]);

    }

    // -----------Update Attendance --------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Attendance::class);

        $attendance = Attendance::whereNull('deleted_at')->findOrFail($id);
        $attendance->update($this->attendanceData($request, (int) $attendance->id));

        return response()->json(['success' => true]);
    }

    // ----------- Delete  Attendance --------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Attendance::class);

        Attendance::whereId($id)->update([
            'deleted_at' => Carbon::now(),
        ]);

        return response()->json(['success' => true]);
    }

    // -------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Attendance::class);

        $selectedIds = $request->selectedIds;
        foreach ($selectedIds as $attendance_id) {
            Attendance::whereId($attendance_id)->update([
                'deleted_at' => Carbon::now(),
            ]);
        }

        return response()->json(['success' => true]);
    }
}
