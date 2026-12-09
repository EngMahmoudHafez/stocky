<?php

namespace App\Services\Catalog;

use App\Services\CatalogAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Online-store filters on the shop's own attributes («السعة: 128 جيجا»,
 * «الخامة: قطن»…). Every filterable attribute can filter.
 *
 * URL: the built-in attributes keep their old names (?color=أحمر&size=M,
 * ?material=…, ?season=…); the others go under attr[ID]=value.
 *
 * A product matches when every filter is met by the product itself (a spec,
 * or the material / season column) or, together with that, by one variant
 * (its attribute values, or the colour / size column) — so «أحمر + L» never
 * matches a product that only has red M and blue L. With hide_out_of_stock
 * that variant must be in stock.
 *
 * Admin lists and reports keep filtering on the columns (CatalogAttributes).
 */
class StoreFilters
{
    /** Built-in attributes: URL name and the column older products still have. */
    public const CODED = [
        'color' => ['variant', 'color'],
        'size' => ['variant', 'size'],
        'material' => ['product', 'material'],
        'season' => ['product', 'season'],
    ];

    private ?Collection $attributes = null;

    public static function ready(): bool
    {
        return ProductSpecs::ready();
    }

    /**
     * The filters in the request: [param => value], e.g. ['color' => 'أحمر', 'attr[12]' => '128'].
     *
     * @return array<string, string>
     */
    public function fromRequest(Request $request): array
    {
        if (! self::ready()) {
            return CatalogAttributes::filters($request);
        }
        $custom = $request->query('attr');
        $custom = is_array($custom) ? $custom : [];

        $filters = [];
        foreach ($this->attributes() as $attribute) {
            $value = isset(self::CODED[$attribute->code ?? '']) ? $request->query($attribute->code) : ($custom[$attribute->id] ?? null);
            if (is_string($value) && trim($value) !== '' && mb_strlen($value) <= 100) {
                $filters[$this->param($attribute)] = trim($value);
            }
        }

        return $filters;
    }

    /**
     * Limit the listing to products matching $filters (from fromRequest()).
     *
     * @param  array<string, string>  $filters
     * @param  array<int, int>|null  $stockWarehouses  the matching variant must be in stock here
     */
    public function apply(Builder $products, array $filters, ?array $stockWarehouses = null): void
    {
        if (! $filters) {
            return;
        }
        if (! self::ready()) {
            CatalogAttributes::filterProducts($products, $filters, $stockWarehouses);

            return;
        }

        $wanted = [];
        $byParam = $this->attributes()->keyBy(fn ($a) => $this->param($a));
        foreach ($filters as $param => $text) {
            if ($attribute = $byParam[$param] ?? null) {
                $valueIds = DB::table('catalog_attribute_values')->where('catalog_attribute_id', $attribute->id)
                    ->whereNull('deleted_at')->where('value', $text)->pluck('id')->all();
                $wanted[] = ['attribute' => $attribute, 'text' => $text, 'valueIds' => $valueIds, 'coded' => self::CODED[$attribute->code ?? ''] ?? null];
            }
        }
        if (! $wanted) {
            return;
        }

        $products->where(function (Builder $match) use ($wanted, $stockWarehouses) {
            // Met by the product alone (specs / material, season)…
            $match->where(function (Builder $all) use ($wanted) {
                foreach ($wanted as $filter) {
                    $all->where(fn ($q) => $this->productLevel($q, $filter, 'products.id'));
                }
            })
            // …or by the product plus one variant.
                ->orWhereHas('variants', function (Builder $variants) use ($wanted, $stockWarehouses) {
                    $variants->whereNull('product_variants.deleted_at');
                    foreach ($wanted as $filter) {
                        $variants->where(function ($q) use ($filter) {
                            $this->productLevel($q, $filter, 'product_variants.product_id');
                            $q->orWhere(fn ($v) => $this->variantLevel($v, $filter));
                        });
                    }
                    if ($stockWarehouses !== null) {
                        $variants->whereExists(fn ($stock) => $stock->from('product_warehouse')
                            ->whereColumn('product_variant_id', 'product_variants.id')
                            ->whereIn('warehouse_id', $stockWarehouses)->whereNull('deleted_at')->where('qte', '>', 0));
                    }
                });
        });
    }

    /**
     * The filters to offer: filterable attributes with the values store
     * products use (in the category when one is open), in the visitor's
     * language.
     *
     * With hide_out_of_stock, pass the store's warehouses and in-stock product
     * ids so a value is only offered when something in stock carries it (the
     * same rule apply() uses).
     *
     * @param  array<string, string>  $active  fromRequest()
     * @param  array<int, int>|null  $stockWarehouses
     * @param  array<int, int>|null  $inStockProductIds
     * @return array<int, array{param: string, name: string, type: string, selected: ?string, values: array<int, array{value: string, label: string, hex: ?string}>}>
     */
    public function options(?int $categoryId = null, array $active = [], ?array $stockWarehouses = null, ?array $inStockProductIds = null): array
    {
        if (! self::ready()) {
            return $this->columnOptions($active);
        }
        $attributes = $this->attributes()->keyBy('id');
        if ($attributes->isEmpty()) {
            return [];
        }
        $en = app()->getLocale() === 'en';
        $visible = DB::table('products')->whereNull('products.deleted_at')->where('products.is_active', 1)
            ->where('products.hide_from_online_store', 0)
            ->when($categoryId, fn ($q) => self::whereInCategory($q, (int) $categoryId))
            ->when($inStockProductIds !== null, fn ($q) => $q->whereIn('products.id', $inStockProductIds ?: [0]))
            ->select('products.id');
        $visibleVariants = DB::table('product_variants')->whereNull('product_variants.deleted_at')->whereIn('product_id', $visible)
            ->when($stockWarehouses !== null, fn ($q) => $q->whereExists(fn ($stock) => $stock->from('product_warehouse')
                ->whereColumn('product_warehouse.product_variant_id', 'product_variants.id')
                ->whereIn('warehouse_id', $stockWarehouses)->whereNull('product_warehouse.deleted_at')->where('qte', '>', 0)))
            ->select('product_variants.id');
        $columns = ['v.catalog_attribute_id', 'v.value', 'v.value_en', 'v.hex', 'v.sort_order'];

        $linked = DB::table('product_spec_values as l')->join('catalog_attribute_values as v', 'v.id', '=', 'l.catalog_attribute_value_id')
            ->whereNull('v.deleted_at')->whereIn('l.product_id', $visible)->whereIn('l.catalog_attribute_id', $attributes->keys())
            ->distinct()->get($columns)
            ->concat(DB::table('product_variant_attribute_values as l')->join('catalog_attribute_values as v', 'v.id', '=', 'l.catalog_attribute_value_id')
                ->whereNull('v.deleted_at')->whereIn('l.product_variant_id', $visibleVariants)->whereIn('l.catalog_attribute_id', $attributes->keys())
                ->distinct()->get($columns));

        // Older products not linked yet: their colour / size / material / season columns.
        $byCode = $attributes->filter(fn ($a) => isset(self::CODED[$a->code ?? '']))->keyBy('code');
        $known = DB::table('catalog_attribute_values as v')->whereNull('v.deleted_at')
            ->whereIn('v.catalog_attribute_id', $byCode->pluck('id'))->get($columns)
            ->keyBy(fn ($v) => $v->catalog_attribute_id.':'.mb_strtolower($v->value));
        foreach ($byCode as $code => $attribute) {
            [$level, $column] = self::CODED[$code];
            if (! Schema::hasColumn($level === 'product' ? 'products' : 'product_variants', $column)) {
                continue;
            }
            $source = $level === 'product'
                ? DB::table('products')->whereIn('id', $visible)
                : DB::table('product_variants')->whereIn('id', $visibleVariants);
            foreach ($source->whereNotNull($column)->where($column, '<>', '')->distinct()->pluck($column) as $text) {
                $text = trim((string) $text);
                $linked->push($known[$attribute->id.':'.mb_strtolower($text)] ?? (object) [
                    'catalog_attribute_id' => $attribute->id, 'value' => $text, 'value_en' => null, 'hex' => null, 'sort_order' => PHP_INT_MAX,
                ]);
            }
        }

        // Keep what the visitor picked in the list even if nothing carries it now.
        foreach ($attributes as $attribute) {
            $picked = $active[$this->param($attribute)] ?? null;
            if ($picked !== null) {
                $linked->push((object) [
                    'catalog_attribute_id' => $attribute->id, 'value' => $picked, 'value_en' => null, 'hex' => null, 'sort_order' => PHP_INT_MAX,
                ]);
            }
        }

        $options = [];
        foreach ($linked->groupBy('catalog_attribute_id') as $attributeId => $values) {
            $attribute = $attributes[$attributeId];
            $values = $values->unique(fn ($v) => mb_strtolower($v->value))
                ->sortBy([['sort_order', 'asc'], ['value', 'asc']])->values();
            if (($attribute->code ?? '') === 'size') {
                $order = array_flip(SizeOrder::sort($values->pluck('value')->all()));
                $values = $values->sortBy(fn ($v) => $order[$v->value])->values();
            }
            $param = $this->param($attribute);
            $options[] = [
                'param' => $param,
                'name' => ($en && $attribute->name_en) ? $attribute->name_en : $attribute->name,
                'type' => $attribute->type,
                'selected' => $active[$param] ?? null,
                'sort' => [$attribute->sort_order, $attribute->id],
                'values' => $values->map(fn ($v) => [
                    'value' => $v->value,
                    'label' => trim((($en && $v->value_en) ? $v->value_en : $v->value).' '.($attribute->unit ?? '')),
                    'hex' => $v->hex,
                ])->all(),
            ];
        }
        usort($options, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return array_map(fn ($o) => array_diff_key($o, ['sort' => 1]), $options);
    }

    /** The shop's category condition: the main category column or the category_product pivot. */
    public static function whereInCategory($query, int $categoryId): void
    {
        $query->where(function ($q) use ($categoryId) {
            $q->where('products.category_id', $categoryId);
            if (Schema::hasTable('category_product')) {
                $q->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('category_product')
                    ->whereColumn('category_product.product_id', 'products.id')
                    ->where('category_product.category_id', $categoryId));
            }
        });
    }

    /**
     * Hidden fields that carry a query on through a GET form, nested arrays
     * included (attr[12]=…), as [name, value] pairs.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function hiddenFields(array $query): array
    {
        $query = http_build_query($query);
        if ($query === '') {
            return [];
        }

        return array_map(function ($pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');

            return [urldecode($name), urldecode($value)];
        }, explode('&', $query));
    }

    /** Query names the filters use (for forms that carry the rest of the query on). */
    public function params(): array
    {
        return [...array_keys(self::CODED), 'attr'];
    }

    /** Spec link, or the material / season column, of the product whose id is in $productColumn. */
    private function productLevel($query, array $filter, string $productColumn): void
    {
        $query->where(function ($q) use ($filter, $productColumn) {
            $q->whereRaw('0 = 1');
            if ($filter['valueIds']) {
                $q->orWhereExists(fn ($s) => $s->from('product_spec_values')->whereColumn('product_spec_values.product_id', $productColumn)
                    ->whereIn('product_spec_values.catalog_attribute_value_id', $filter['valueIds']));
            }
            if ($filter['coded'] && $filter['coded'][0] === 'product') {
                $column = $filter['coded'][1];
                $q->orWhereExists(fn ($s) => $s->from('products as fp')->whereColumn('fp.id', $productColumn)->where("fp.{$column}", $filter['text']));
            }
        });
    }

    /** The variant's attribute value, or its colour / size column. */
    private function variantLevel($query, array $filter): void
    {
        $query->whereRaw('0 = 1');
        if ($filter['valueIds']) {
            $query->orWhereExists(fn (QueryBuilder $s) => $s->from('product_variant_attribute_values')
                ->whereColumn('product_variant_attribute_values.product_variant_id', 'product_variants.id')
                ->whereIn('product_variant_attribute_values.catalog_attribute_value_id', $filter['valueIds']));
        }
        if ($filter['coded'] && $filter['coded'][0] === 'variant') {
            $query->orWhere('product_variants.'.$filter['coded'][1], $filter['text']);
        }
    }

    private function param(object $attribute): string
    {
        return isset(self::CODED[$attribute->code ?? '']) ? $attribute->code : "attr[{$attribute->id}]";
    }

    private function attributes(): Collection
    {
        return $this->attributes ??= DB::table('catalog_attributes')->whereNull('deleted_at')->where('is_filterable', 1)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'name_en', 'code', 'type', 'unit', 'sort_order']);
    }

    /** Before the attribute tables exist: the old colour / size / material / season lists. */
    private function columnOptions(array $active): array
    {
        $options = [];
        foreach (CatalogAttributes::options(storefront: true) as $field => $values) {
            if ($values) {
                $options[] = [
                    'param' => $field, 'name' => __('catalog.'.$field), 'type' => 'select', 'selected' => $active[$field] ?? null,
                    'values' => array_map(fn ($v) => ['value' => $v, 'label' => $v, 'hex' => null], $values),
                ];
            }
        }

        return $options;
    }
}
