<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A POS exchange: the sale return and the new sale created together (see SaleExchangeService). */
class SaleExchange extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'original_sale_id' => 'integer',
        'sale_return_id' => 'integer',
        'new_sale_id' => 'integer',
        'warehouse_id' => 'integer',
        'client_id' => 'integer',
        'user_id' => 'integer',
        'approved_by' => 'integer',
        'return_total' => 'float',
        'sale_total' => 'float',
        'offset_amount' => 'float',
        'difference' => 'float',
        'paid_now' => 'float',
        'refunded_now' => 'float',
    ];

    public function originalSale()
    {
        return $this->belongsTo(Sale::class, 'original_sale_id');
    }

    public function newSale()
    {
        return $this->belongsTo(Sale::class, 'new_sale_id');
    }

    public function saleReturn()
    {
        return $this->belongsTo(SaleReturn::class, 'sale_return_id');
    }

    /**
     * The new sale and the return of an exchange are settled against each
     * other (paid_amount without payment rows): editing or deleting one of
     * them alone would leave the other claiming money that never moved.
     */
    public static function assertSaleMutable(int $saleId): void
    {
        if (self::where('new_sale_id', $saleId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['sale' => __('sales_features.exchange_locked')]);
        }
    }

    public static function assertReturnMutable(int $returnId): void
    {
        if (self::where('sale_return_id', $returnId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['sale_return' => __('sales_features.exchange_locked')]);
        }
    }
}
