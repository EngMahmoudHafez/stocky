<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ledger row written by App\Services\StockService for every stock change. */
class StockMovement extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'quantity' => 'float',
        'quantity_after' => 'float',
        'created_at' => 'datetime',
    ];
}
