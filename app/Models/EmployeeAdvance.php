<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: money paid to an employee in advance, recovered by payroll installments. */
class EmployeeAdvance extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'employee_id' => 'integer',
        'amount' => 'float',
        'installments' => 'integer',
        'installment_amount' => 'float',
        'recovered_amount' => 'float',
        'account_id' => 'integer',
        'payment_method_id' => 'integer',
        'approved_by' => 'integer',
        'user_id' => 'integer',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function recoveries()
    {
        return $this->hasMany(EmployeeAdvanceRecovery::class);
    }

    public function remaining(): float
    {
        return round(max(0.0, $this->amount - $this->recovered_amount), 2);
    }
}
