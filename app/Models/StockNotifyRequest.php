<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** W2-C: a customer asked to be emailed when a product/variant is available again. */
class StockNotifyRequest extends Model
{
    protected $table = 'stock_notify_requests';

    protected $fillable = ['product_id', 'product_variant_id', 'variant_key', 'email', 'locale', 'client_id', 'notified_at'];

    protected $casts = [
        'product_id' => 'integer',
        'product_variant_id' => 'integer',
        'variant_key' => 'integer',
        'client_id' => 'integer',
        'notified_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
