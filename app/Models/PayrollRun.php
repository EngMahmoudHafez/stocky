<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: a month's computed payroll (draft → approved → paid). */
class PayrollRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'warehouse_id' => 'integer',
        'account_id' => 'integer',
        'payment_method_id' => 'integer',
        'user_id' => 'integer',
        'approved_by' => 'integer',
        'paid_by' => 'integer',
    ];

    public function lines()
    {
        return $this->hasMany(PayrollRunLine::class);
    }
}
