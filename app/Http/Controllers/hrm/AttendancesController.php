<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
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

        foreach ($attendances as $attendance) {

            $item['id'] = $attendance->id;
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
     * against the employee's shift for that weekday.
     *
     * - Shift times may be stored as "11:00" or "11:00AM"/"17:00PM" (both exist).
     * - An early clock-in is kept as entered (it is not replaced by the shift start).
     * - A shift or a clock-out past midnight is counted on the next day.
     * - A day without a shift (day off) is saved with the hours worked only.
     * - One record per employee and day.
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
        $clockIn = $this->timeOn($date, $request->clock_in);
        $clockOut = $this->timeOn($date, $request->clock_out);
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
        $day = strtolower(Carbon::parse($date)->format('l'));
        $shiftIn = $this->timeOn($date, $employee->office_shift->{$day.'_in'} ?? null);
        $shiftOut = $this->timeOn($date, $employee->office_shift->{$day.'_out'} ?? null);

        $data = [
            'employee_id' => (int) $request->employee_id,
            'company_id' => (int) $request->company_id,
            'date' => $date,
            'clock_in' => $clockIn->format('H:i'),
            'clock_out' => $clockOut->format('H:i'),
            'total_work' => $this->hhmm($clockIn->diffInMinutes($clockOut)),
            'late_time' => '00:00',
            'depart_early' => '00:00',
            'overtime' => '00:00',
            'status' => 'present',
            'clock_in_out' => 0,
        ];

        if (! $shiftIn || ! $shiftOut) {
            return $data; // day off: hours worked only
        }
        if ($shiftOut->lte($shiftIn)) {
            $shiftOut->addDay(); // overnight shift
        }

        if ($clockIn->gt($shiftIn)) {
            $data['late_time'] = $this->hhmm($shiftIn->diffInMinutes($clockIn));
        }
        if ($clockOut->lt($shiftOut)) {
            $data['depart_early'] = $this->hhmm($clockOut->diffInMinutes($shiftOut));
        } elseif ($clockOut->gt($shiftOut)) {
            $data['overtime'] = $this->hhmm($shiftOut->diffInMinutes($clockOut));
        }

        return $data;
    }

    /** "11:00", "11:00:00", "05:00 PM", "17:00PM" on the given date; null when empty or unreadable. */
    private function timeOn(string $date, $value): ?Carbon
    {
        $value = strtoupper(trim((string) $value));
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?$/', $value, $m)) {
            return null;
        }
        [$hour, $minute, $suffix] = [(int) $m[1], (int) $m[2], $m[3] ?? ''];
        if ($suffix === 'PM' && $hour < 12) {
            $hour += 12; // "05:00PM" (12-hour); "17:00PM" (24-hour + suffix) is already right
        } elseif ($suffix === 'AM' && $hour === 12) {
            $hour = 0;
        }
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return Carbon::parse($date)->setTime($hour, $minute);
    }

    private function hhmm(float $minutes): string
    {
        $minutes = (int) round(abs($minutes));

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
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
