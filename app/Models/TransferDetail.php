<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransferDetail extends Model
{
    protected $table = 'transfer_details';

    protected $fillable = [
        'id', 'transfer_id', 'quantity', 'purchase_unit_id', 'product_id', 'total', 'product_variant_id',
        'cost', 'TaxNet', 'discount', 'discount_method', 'tax_method',
    ];

    protected $casts = [
        'total' => 'double',
        'cost' => 'double',
        'TaxNet' => 'double',
        'discount' => 'double',
        'quantity' => 'double',
        'transfer_id' => 'integer',
        'purchase_unit_id' => 'integer',
        'product_id' => 'integer',
        'product_variant_id' => 'integer',
        'dispatched_stock_quantity' => 'double',
        'received_quantity' => 'double',
        'returned_quantity' => 'double',
        'lost_quantity' => 'double',
        'lost_value' => 'double',
    ];

    /** Transfer-unit quantity neither received, returned to the source nor written off. */
    public function outstandingQuantity(): float
    {
        return round($this->quantity - $this->received_quantity - (float) $this->returned_quantity - (float) $this->lost_quantity, 3);
    }

    public function transfer()
    {
        return $this->belongsTo('App\Models\Transfer');
    }

    public function product()
    {
        return $this->belongsTo('App\Models\Product');
    }
}
