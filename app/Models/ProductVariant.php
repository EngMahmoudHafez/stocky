<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    protected $table = 'product_variants';

    /** Virtual column (unique live code, migration 2026_12_07_200002): never written, never serialized. */
    protected $hidden = ['active_code'];

    protected $fillable = [
        'product_id', 'name', 'qty', 'cost', 'price', 'wholesale', 'min_price', 'code', 'gtin', 'image',
        'woocommerce_variation_id', 'color', 'size',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'qty' => 'double',
        'cost' => 'double',
        'price' => 'double',
        'wholesale' => 'double',
        'min_price' => 'double',
        'woocommerce_variation_id' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** The virtual active_code column cannot be inserted: leave it out of copies. */
    public function replicate(?array $except = null)
    {
        return parent::replicate(array_merge($except ?? [], ['active_code']));
    }
}
