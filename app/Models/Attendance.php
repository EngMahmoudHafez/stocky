<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    use HasFactory;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'user_id', 'employee_id', 'company_id', 'date', 'clock_in',
        'clock_in_ip', 'clock_out_ip',
        'clock_in_out', 'depart_early', 'late_time', 'clock_out',
        'overtime', 'total_work', 'total_rest', 'status',
        // Phase 4 – W2-B: GPS attendance
        'warehouse_id', 'clock_in_lat', 'clock_in_lng', 'clock_in_accuracy', 'clock_in_distance',
        'clock_out_lat', 'clock_out_lng', 'clock_out_accuracy', 'clock_out_distance',

    ];

    protected $casts = [
        'user_id' => 'integer',
        'employee_id' => 'integer',
        'company_id' => 'integer',
        'clock_in_out' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo('App\Models\User');
    }

    public function employee()
    {
        return $this->hasOne('App\Models\Employee', 'id', 'employee_id');
    }

    public function company()
    {
        return $this->hasOne('App\Models\Company', 'id', 'company_id');
    }
}
