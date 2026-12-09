<?php

namespace App\Services\Catalog;

use App\Services\StoreSwatches;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The variant picker on the online product page: one row of choices per
 * attribute the product varies by (colour swatches for a colour attribute,
 * buttons for the rest), in the product's axis order.
 *
 * Variants linked to attribute values use those. Older variants that only
 * have color/size columns use them as two axes; variants with only a name
 * get no axes and the page lists them by name.
 */
class StorefrontVariants
{
    /**
     * @param  Collection<int, array>  $variants  page payload rows (id, color, size, image, buyable…)
     * @return array{axes: array<int, array>, variants: Collection<int, array>}
     */
    public static function build(Collection $variants, array $swatchMap = []): array
    {
        if ($variants->isEmpty()) {
            return ['axes' => [], 'variants' => $variants];
        }

        [$axes, $opts] = self::fromLinks($variants) ?? self::fromColumns($variants) ?? [[], []];
        if (! $axes) {
            return ['axes' => [], 'variants' => $variants];
        }

        $variants = $variants->map(fn ($v) => $v + ['opts' => $opts[$v['id']]])->values();

        foreach ($axes as $i => &$axis) {
            if ($axis['code'] === 'size') {
                $axis['order'] = SizeOrder::sort($axis['order']); // S, M, L… even if the values were added out of order
            }
            $seen = [];
            foreach ($axis['order'] as $value) {
                $group = $variants->filter(fn ($v) => $v['opts'][$i] === $value);
                if ($group->isEmpty() || isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
                $hex = $axis['type'] === 'color'
                    ? ($axis['hex'][$value] ?? null) ?: StoreSwatches::hexFor($value, $swatchMap)
                    : null;
                $axis['values'][] = [
                    'value' => $value,
                    'label' => $axis['labels'][$value] ?? $value,
                    'hex' => $hex,
                    'image' => optional($group->first(fn ($v) => ! empty($v['image'])))['image'],
                    'buyable' => $group->contains(fn ($v) => $v['buyable']),
                ];
            }
            unset($axis['order'], $axis['hex'], $axis['labels']);
        }
        unset($axis);

        return ['axes' => $axes, 'variants' => $variants];
    }

    /** Axes from the attribute links (every variant must have a value on every axis). */
    private static function fromLinks(Collection $variants): ?array
    {
        if (! VariantAxes::ready()) {
            return null;
        }
        $ids = $variants->pluck('id')->all();
        $productId = DB::table('product_variants')->whereIn('id', $ids)->value('product_id');
        $locale = app()->getLocale();

        $axisRows = DB::table('product_catalog_attributes as pca')
            ->join('catalog_attributes as a', 'a.id', '=', 'pca.catalog_attribute_id')
            ->where('pca.product_id', $productId)->where('pca.role', 'axis')->whereNull('a.deleted_at')
            ->orderBy('pca.position')->get(['a.id', 'a.name', 'a.name_en', 'a.code', 'a.type', 'a.unit']);
        if ($axisRows->isEmpty()) {
            return null;
        }

        $links = DB::table('product_variant_attribute_values as l')
            ->join('catalog_attribute_values as cv', 'cv.id', '=', 'l.catalog_attribute_value_id')
            ->whereIn('l.product_variant_id', $ids)
            ->get(['l.product_variant_id', 'l.catalog_attribute_id', 'cv.value', 'cv.value_en', 'cv.hex', 'cv.sort_order', 'cv.id']);

        $opts = [];
        foreach ($variants as $v) {
            $row = [];
            foreach ($axisRows as $axis) {
                $link = $links->first(fn ($l) => (int) $l->product_variant_id === $v['id'] && (int) $l->catalog_attribute_id === (int) $axis->id);
                if (! $link) {
                    return null; // incomplete: fall back to the columns / names
                }
                $row[] = (string) $link->value;
            }
            $opts[$v['id']] = $row;
        }

        $axes = $axisRows->map(function ($axis) use ($links, $locale) {
            $values = $links->where('catalog_attribute_id', $axis->id)->sortBy(fn ($l) => [$l->sort_order, $l->id]);

            return [
                'id' => (int) $axis->id,
                'code' => $axis->code,
                'type' => $axis->type,
                'name' => ($locale === 'en' && $axis->name_en) ? $axis->name_en : $axis->name,
                'unit' => $axis->unit,
                'order' => $values->pluck('value')->map(fn ($x) => (string) $x)->unique()->values()->all(),
                'hex' => $values->pluck('hex', 'value')->filter()->all(),
                'labels' => $locale === 'en' ? $values->pluck('value_en', 'value')->filter()->all() : [],
                'values' => [],
            ];
        })->values()->all();

        return [$axes, $opts];
    }

    /** Older variants: the color and size columns, when every variant has them. */
    private static function fromColumns(Collection $variants): ?array
    {
        $fields = array_values(array_filter(['color', 'size'],
            fn ($field) => $variants->every(fn ($v) => filled($v[$field] ?? null))));
        if (! $fields) {
            return null;
        }
        $opts = $variants->mapWithKeys(fn ($v) => [$v['id'] => array_map(fn ($f) => (string) $v[$f], $fields)])->all();
        $axes = array_map(fn ($field) => [
            'id' => 0,
            'code' => $field,
            'type' => $field === 'color' ? 'color' : 'select',
            'name' => __('catalog.'.$field),
            'unit' => null,
            'order' => $variants->pluck($field)->map(fn ($x) => (string) $x)->unique()->values()->all(),
            'hex' => [],
            'labels' => [],
            'values' => [],
        ], $fields);

        return [$axes, $opts];
    }
}
