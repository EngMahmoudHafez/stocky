<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: one-off bonus or deduction for an employee in a payroll month. */
class EmployeeAdjustment extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'employee_id' => 'integer',
        'amount' => 'float',
        'payroll_run_line_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
