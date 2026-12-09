<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Services\CustomerTierPricing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The admin product page's summary of a product, on top of the legacy detail
 * payload: its variant axes and specs, the price / cost range of a variant
 * product, stock as variants × branches, and what each price level charges
 * (the item's own level price or the level's formula).
 */
class ProductOverview
{
    public function __construct(private VariantAxes $axes, private ProductSpecs $specs, private CustomerTierPricing $tiers) {}

    /**
     * @param  Collection<int, object>  $warehouses  the branches the user may see (id, name)
     */
    public function build(Product $product, Collection $warehouses): array
    {
        $isVariant = $product->type === 'is_variant';
        $variants = $isVariant
            ? DB::table('product_variants')->where('product_id', $product->id)->whereNull('deleted_at')->orderBy('id')
                ->get(['id', 'name', 'code', 'cost', 'price', 'wholesale', 'min_price'])
            : collect();

        return [
            'axes' => $this->axesOf($product, $variants),
            'specs' => $this->specs->forStorefront((int) $product->id)->values()->all(),
            'price_range' => $isVariant && $variants->isNotEmpty() ? [
                'price_min' => (float) $variants->min('price'), 'price_max' => (float) $variants->max('price'),
                'cost_min' => (float) $variants->min('cost'), 'cost_max' => (float) $variants->max('cost'),
            ] : null,
            'stock_matrix' => $product->type === 'is_service' ? null : $this->stockMatrix($product, $variants, $warehouses),
            'price_levels' => in_array($product->type, ['is_single', 'is_variant'], true) ? $this->priceLevels($product, $variants) : [],
        ];
    }

    /** [{name, values: [variantId => value]}] in axis order. */
    private function axesOf(Product $product, Collection $variants): array
    {
        if ($variants->isEmpty()) {
            return [];
        }
        $data = $this->axes->forProduct((int) $product->id);
        if (! $data['axes']) {
            return [];
        }
        $en = app()->getLocale() === 'en';
        $names = DB::table('catalog_attributes')->whereIn('id', $data['axes'])->get(['id', 'name', 'name_en'])->keyBy('id');

        return array_values(array_map(fn (int $axisId) => [
            'id' => $axisId,
            'name' => ($en && ($names[$axisId]->name_en ?? null)) ? $names[$axisId]->name_en : ($names[$axisId]->name ?? ''),
            'values' => (object) collect($data['options'])->map(fn ($row) => $row[$axisId] ?? null)->filter()->all(),
        ], $data['axes']));
    }

    /**
     * Rows = the product or each variant, columns = branches, with totals.
     *
     * @return array{warehouses: array, rows: array, totals: array<int, float>, total: float}
     */
    private function stockMatrix(Product $product, Collection $variants, Collection $warehouses): array
    {
        $ids = $warehouses->pluck('id')->map(fn ($id) => (int) $id)->all();
        $cells = [];
        DB::table('product_warehouse')->where('product_id', $product->id)->whereNull('deleted_at')
            ->whereIn('warehouse_id', $ids ?: [-1])
            ->groupBy('product_variant_id', 'warehouse_id')
            ->get([DB::raw('COALESCE(product_variant_id, 0) as variant_id'), 'warehouse_id', DB::raw('SUM(qte) as qty')])
            ->each(function ($r) use (&$cells) {
                $cells[(int) $r->variant_id][(int) $r->warehouse_id] = (float) $r->qty;
            });

        $items = $variants->isNotEmpty()
            ? $variants->map(fn ($v) => ['id' => (int) $v->id, 'name' => $v->name, 'code' => $v->code])->all()
            : [['id' => 0, 'name' => $product->name, 'code' => $product->code]];

        $totals = array_fill_keys($ids, 0.0);
        $rows = [];
        foreach ($items as $item) {
            $qty = [];
            foreach ($ids as $warehouseId) {
                $qty[$warehouseId] = $cells[$item['id']][$warehouseId] ?? 0.0;
                $totals[$warehouseId] += $qty[$warehouseId];
            }
            $rows[] = $item + ['qty' => (object) $qty, 'total' => array_sum($qty)];
        }

        return [
            'warehouses' => $warehouses->map(fn ($w) => ['id' => (int) $w->id, 'name' => $w->name])->values()->all(),
            'rows' => $rows,
            'totals' => (object) $totals,
            'total' => array_sum($totals),
        ];
    }

    /**
     * Every active level with its price for the product or each variant
     * (base unit), and whether that is the item's own price or the formula.
     */
    private function priceLevels(Product $product, Collection $variants): array
    {
        if (! CustomerTierPricing::ready()) {
            return [];
        }
        $levels = DB::table('customer_tiers')->whereNull('deleted_at')->where('is_active', 1)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'price_type', 'discount_pct']);
        if ($levels->isEmpty()) {
            return [];
        }
        $this->tiers->preloadItemPrices([(int) $product->id]);
        $productWholesale = (float) ($product->wholesale_price ?? 0);
        $productMin = (float) ($product->min_price ?? 0);
        $items = $variants->isNotEmpty()
            ? $variants->map(fn ($v) => [
                'variant_id' => (int) $v->id, 'name' => $v->name, 'retail' => (float) $v->price,
                'wholesale' => (float) $v->wholesale > 0 ? (float) $v->wholesale : $productWholesale,
                'min' => (float) $v->min_price > 0 ? (float) $v->min_price : $productMin,
            ])->all()
            : [['variant_id' => null, 'name' => null, 'retail' => (float) $product->price, 'wholesale' => $productWholesale, 'min' => $productMin]];

        return $levels->map(fn ($level) => [
            'id' => (int) $level->id,
            'name' => $level->name,
            'price_type' => $level->price_type,
            'discount_pct' => (float) $level->discount_pct,
            'items' => array_map(function ($item) use ($level, $product) {
                $own = $this->tiers->itemPrices((int) $product->id, $item['variant_id'])[(int) $level->id] ?? null;

                return [
                    'variant_id' => $item['variant_id'],
                    'name' => $item['name'],
                    'price' => $this->tiers->priceFor($level, (int) $product->id, $item['variant_id'], $item['retail'], $item['wholesale'], $item['min']),
                    'own' => $own !== null,
                ];
            }, $items),
        ])->values()->all();
    }
}
