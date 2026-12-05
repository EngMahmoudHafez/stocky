<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 4 – W2-B: a monthly net-sales target for a seller (employee) or a branch. */
class HrTarget extends Model
{
    protected $table = 'hr_targets';

    protected $guarded = ['id'];

    protected $casts = [
        'employee_id' => 'integer',
        'warehouse_id' => 'integer',
        'target_amount' => 'float',
        'bonus_threshold_percent' => 'float',
        'bonus_value' => 'float',
        'user_id' => 'integer',
    ];
}
