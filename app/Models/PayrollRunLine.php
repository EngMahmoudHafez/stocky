<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: one employee's computed salary in a payroll run (also the payslip). */
class PayrollRunLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'payroll_run_id' => 'integer',
        'employee_id' => 'integer',
        'base_salary' => 'float',
        'working_days' => 'integer',
        'present_days' => 'integer',
        'leave_days' => 'integer',
        'holiday_days' => 'integer',
        'absent_days' => 'integer',
        'not_employed_days' => 'integer',
        'day_rate' => 'float',
        'absence_deduction' => 'float',
        'not_employed_deduction' => 'float',
        'late_minutes' => 'integer',
        'late_deduction' => 'float',
        'bonuses' => 'float',
        'deductions' => 'float',
        'target_bonus' => 'float',
        'manual_adjustment' => 'float',
        'advance_due' => 'float',
        'advance_override' => 'float',
        'advance_deduction' => 'float',
        'net_pay' => 'float',
        'payroll_id' => 'integer',
        'details' => 'array',
    ];

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    /** Salary earned this month = cash paid + advance recovered (the expense amount). */
    public function earned(): float
    {
        return round($this->net_pay + $this->advance_deduction, 2);
    }
}
