<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: one installment of an advance recovered by a payroll run line. */
class EmployeeAdvanceRecovery extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'employee_advance_id' => 'integer',
        'employee_id' => 'integer',
        'payroll_run_line_id' => 'integer',
        'amount' => 'float',
    ];
}
