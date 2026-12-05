<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashRegisterMovement extends Model
{
    public const KIND_MANUAL = 'manual';

    public const KIND_OPENING_COUNT = 'opening_count';

    protected $fillable = ['request_uuid', 'cash_register_id', 'user_id', 'type', 'kind', 'amount', 'reason', 'note', 'account_id'];

    protected $casts = ['cash_register_id' => 'integer', 'user_id' => 'integer', 'account_id' => 'integer', 'amount' => 'double'];

    public function register()
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
