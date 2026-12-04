<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One employee's salary for one month.
 *
 *   working days    = days of the month that are working weekdays of the
 *                     employee's shift (no shift times at all = every day)
 *   day rate        = basic salary / working days
 *   not employed    = working days before joining_date / after leaving_date (always unpaid)
 *   absent          = past working days with no attendance, no approved leave,
 *                     no company holiday; deducted only when the
 *                     "absence_deduction" setting is on (future days never count)
 *   late            = late minutes beyond the daily grace × (day rate / shift
 *                     minutes of that day); only when "late_deduction" is on
 *   gross           = base − not employed − absence − late + bonuses − deductions
 *                     + target bonus + manual adjustment
 *   advance         = installments due (or the reviewer's override), at most the gross
 *   net pay         = max(0, gross − advance)
 *
 * "Today" and the month follow config('app.timezone') through Carbon.
 */
class PayrollCalculator
{
    public function __construct(private HrSettings $settings, private AdvanceService $advances) {}

    /**
     * @param  array{manual_adjustment?: float, advance_override?: float|null}  $edits  reviewer edits kept across recalculations
     */
    public function calculate(Employee $employee, Carbon $month, array $edits = []): array
    {
        $employee->loadMissing('office_shift');
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth()->startOfDay();
        $today = Carbon::today();
        $joined = $employee->joining_date ? Carbon::parse($employee->joining_date)->startOfDay() : null;
        $left = $employee->leaving_date ? Carbon::parse($employee->leaving_date)->startOfDay() : null;

        $workDays = AttendanceCalculator::workDays($employee);
        $attendance = Attendance::whereNull('deleted_at')->where('employee_id', $employee->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get(['date', 'late_time'])->keyBy(fn ($a) => Carbon::parse($a->date)->toDateString());
        $leaves = DB::table('leaves')->whereNull('deleted_at')->where('employee_id', $employee->id)->where('status', 'approved')
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())
            ->get(['start_date', 'end_date']);
        $holidays = DB::table('holidays')->whereNull('deleted_at')->where('company_id', $employee->company_id)
            ->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())
            ->get(['start_date', 'end_date']);
        $covered = fn ($ranges, string $d) => $ranges->contains(fn ($r) => $d >= substr((string) $r->start_date, 0, 10) && $d <= substr((string) $r->end_date, 0, 10));

        $counts = ['working' => 0, 'present' => 0, 'leave' => 0, 'holiday' => 0, 'absent' => 0, 'not_employed' => 0];
        $absentDates = [];
        foreach (CarbonPeriod::create($start, $end) as $date) {
            if (! in_array(strtolower($date->format('l')), $workDays, true)) {
                continue;
            }
            $d = $date->toDateString();
            $counts['working']++;
            if (($joined && $date->lt($joined)) || ($left && $date->gt($left))) {
                $counts['not_employed']++;
            } elseif ($attendance->has($d)) {
                $counts['present']++;
            } elseif ($covered($holidays, $d)) {
                $counts['holiday']++;
            } elseif ($covered($leaves, $d)) {
                $counts['leave']++;
            } elseif ($date->lte($today)) {
                $counts['absent']++;
                $absentDates[] = $d;
            }
        }

        $base = round((float) $employee->basic_salary, 2);
        $dayRate = $counts['working'] > 0 ? $base / $counts['working'] : 0.0;
        $notEmployed = round($counts['not_employed'] * $dayRate, 2);
        $absence = $this->settings->get('absence_deduction') === 1 ? round($counts['absent'] * $dayRate, 2) : 0.0;

        [$lateMinutes, $late] = $this->late($employee, $attendance, $dayRate);

        $adjustments = EmployeeAdjustment::whereNull('deleted_at')->where('employee_id', $employee->id)
            ->whereDate('month', $start->toDateString())->get(['id', 'type', 'amount']);
        $bonuses = round((float) $adjustments->where('type', 'bonus')->sum('amount'), 2);
        $deductions = round((float) $adjustments->where('type', 'deduction')->sum('amount'), 2);

        $target = Schema::hasTable('hr_targets') && class_exists(TargetService::class)
            ? app(TargetService::class)->bonusFor($employee, $start)
            : ['amount' => 0.0, 'items' => []];

        $manual = round((float) ($edits['manual_adjustment'] ?? 0), 2);
        $gross = round($base - $notEmployed - $absence - $late + $bonuses - $deductions + $target['amount'] + $manual, 2);

        $advanceDue = round(array_sum($this->advances->dueFor($employee->id, $start)), 2);
        $override = $edits['advance_override'] ?? null;
        $wanted = $override !== null ? min((float) $override, $this->advances->outstanding($employee->id)) : $advanceDue;
        $advance = round(max(0.0, min($wanted, max(0.0, $gross))), 2);

        return [
            'base_salary' => $base,
            'working_days' => $counts['working'],
            'present_days' => $counts['present'],
            'leave_days' => $counts['leave'],
            'holiday_days' => $counts['holiday'],
            'absent_days' => $counts['absent'],
            'not_employed_days' => $counts['not_employed'],
            'day_rate' => round($dayRate, 4),
            'absence_deduction' => $absence,
            'not_employed_deduction' => $notEmployed,
            'late_minutes' => $lateMinutes,
            'late_deduction' => $late,
            'bonuses' => $bonuses,
            'deductions' => $deductions,
            'target_bonus' => round((float) $target['amount'], 2),
            'manual_adjustment' => $manual,
            'advance_due' => $advanceDue,
            'advance_override' => $override !== null ? round((float) $override, 2) : null,
            'advance_deduction' => $advance,
            'net_pay' => round(max(0.0, $gross - $advance), 2),
            'details' => [
                'adjustment_ids' => $adjustments->pluck('id')->all(),
                'absent_dates' => $absentDates,
                'targets' => $target['items'],
                'absence_deduction_on' => $this->settings->get('absence_deduction') === 1,
                'late_deduction_on' => $this->settings->get('late_deduction') === 1,
            ],
        ];
    }

    /** [late minutes counted, deduction]; zero unless the setting is on. */
    private function late(Employee $employee, $attendance, float $dayRate): array
    {
        if ($this->settings->get('late_deduction') !== 1 || $dayRate <= 0) {
            return [0, 0.0];
        }
        $grace = $this->settings->get('late_grace_minutes');
        $minutes = 0;
        $amount = 0.0;
        foreach ($attendance as $date => $row) {
            $late = max(0, AttendanceCalculator::minutes($row->late_time) - $grace);
            if ($late === 0) {
                continue;
            }
            $shift = AttendanceCalculator::shiftOn($employee, $date);
            $shiftMinutes = $shift ? max(1, $shift[0]->diffInMinutes($shift[1])) : 480;
            $minutes += $late;
            $amount += $late * ($dayRate / $shiftMinutes);
        }

        return [$minutes, round($amount, 2)];
    }
}
