<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CatalogAttributeValue extends Model
{
    use SoftDeletes;

    protected $table = 'catalog_attribute_values';

    protected $fillable = ['catalog_attribute_id', 'value', 'value_en', 'hex', 'sort_order'];

    protected $casts = [
        'catalog_attribute_id' => 'integer',
        'sort_order' => 'integer',
    ];

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(CatalogAttribute::class, 'catalog_attribute_id');
    }
}
