<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product attribute the shop defines («اللون», «السعة», «النكهة»…).
 * code is set only on the built-in color / size attributes, whose values are
 * also written to product_variants.color / .size for older readers.
 */
class CatalogAttribute extends Model
{
    use SoftDeletes;

    public const TYPES = ['select', 'color'];

    public const MAX_AXES = 3;

    protected $table = 'catalog_attributes';

    protected $fillable = ['name', 'name_en', 'code', 'type', 'unit', 'is_filterable', 'sort_order'];

    protected $casts = [
        'is_filterable' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function values(): HasMany
    {
        return $this->hasMany(CatalogAttributeValue::class, 'catalog_attribute_id')
            ->orderBy('sort_order')->orderBy('id');
    }
}
