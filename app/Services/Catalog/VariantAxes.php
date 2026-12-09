<?php

namespace App\Services\Catalog;

use App\Models\CatalogAttribute;
use App\Models\CatalogAttributeValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreSetting;
use App\Services\StoreSwatches;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Variant axes: the attributes a variant product varies by (اللون × المقاس,
 * النكهة × الحجم, السعة…), up to CatalogAttribute::MAX_AXES.
 *
 * The product form sends `axes` (attribute ids, in order) and, on each
 * variant, `options` ({attribute id: value text}). prepare() checks them and
 * builds each variant's name from its values («أسود / 128 جيجا»), and fills
 * the color/size columns for the built-in attributes. After the variants are
 * saved, sync() stores the links, creating values the shop typed for the
 * first time. Variants are matched by code (one live code = one variant).
 *
 * Older clients that send only color/size keep working: those become the
 * built-in «اللون» / «المقاس» axes.
 */
class VariantAxes
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('catalog_attributes')
            && Schema::hasTable('product_variant_attribute_values');
    }

    public static function reset(): void
    {
        self::$ready = null;
    }

    /**
     * Check axes/options on the decoded variants array and return it with
     * names and color/size filled in. Returns [$axisIds, $variants].
     *
     * @return array{0: array<int, int>, 1: array<int, array>}
     */
    public function prepare($axesInput, array $variants): array
    {
        $axisIds = $this->decodeAxes($axesInput);
        if (! $axisIds || ! self::ready()) {
            return [[], $variants];
        }

        $attributes = CatalogAttribute::whereIn('id', $axisIds)->get()->keyBy('id');
        if ($attributes->count() !== count($axisIds)) {
            throw ValidationException::withMessages(['axes' => [self::msg('خاصية من خصائص المتغيرات مش موجودة. حدّث الصفحة وجرّب تاني.', 'One of the variant attributes no longer exists. Reload and try again.')]]);
        }

        $seen = [];
        foreach ($variants as $index => &$variant) {
            $options = $variant['options'] ?? [];
            if (is_string($options)) {
                $options = json_decode($options, true) ?: [];
            }
            $values = [];
            foreach ($axisIds as $attributeId) {
                $value = trim((string) ($options[$attributeId] ?? $options[(string) $attributeId] ?? ''));
                if ($value === '' || mb_strlen($value) > 100) {
                    throw ValidationException::withMessages([
                        "variants.$index.options" => [self::msg(
                            'اكتب قيمة «'.$attributes[$attributeId]->name.'» للمتغير رقم '.($index + 1).'.',
                            'Enter a value for "'.($attributes[$attributeId]->name_en ?: $attributes[$attributeId]->name).'" on variant '.($index + 1).'.'
                        )],
                    ]);
                }
                $values[$attributeId] = $value;
            }

            $combination = mb_strtolower(implode("\0", $values));
            if (isset($seen[$combination])) {
                throw ValidationException::withMessages([
                    "variants.$index.options" => [self::msg('المتغير رقم '.($index + 1).' ليه نفس قيم متغير تاني.', 'Variant '.($index + 1).' has the same values as another variant.')],
                ]);
            }
            $seen[$combination] = true;

            $variant['options'] = $values;
            $variant['text'] = implode(' / ', $values);
            $variant['color'] = null;
            $variant['size'] = null;
            foreach ($values as $attributeId => $value) {
                $code = $attributes[$attributeId]->code;
                if ($code === 'color' || $code === 'size') {
                    $variant[$code] = $value;
                }
            }
        }
        unset($variant);

        return [$axisIds, $variants];
    }

    /**
     * Store the product's axes and each variant's values, after the variants
     * were saved. $requestVariants is what prepare() returned.
     */
    public function sync(Product $product, array $axisIds, array $requestVariants): void
    {
        if (! self::ready()) {
            return;
        }

        $variantIds = ProductVariant::where('product_id', $product->id)->pluck('id');

        if ($product->type !== 'is_variant') {
            $this->clear($product, $variantIds);

            return;
        }

        if (! $axisIds) {
            [$axisIds, $requestVariants] = $this->legacyAxes($requestVariants);
        }
        if (! $axisIds) {
            $this->clear($product, $variantIds);

            return;
        }

        $attributes = CatalogAttribute::whereIn('id', $axisIds)->get()->keyBy('id');
        $byCode = ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')
            ->get(['id', 'code'])->keyBy(fn ($v) => trim((string) $v->code));

        $now = now();
        $links = [];
        $valueIds = [];
        foreach ($requestVariants as $variant) {
            $saved = $byCode[trim((string) ($variant['code'] ?? ''))] ?? null;
            if (! $saved) {
                continue;
            }
            foreach ($axisIds as $attributeId) {
                $text = trim((string) ($variant['options'][$attributeId] ?? ''));
                if ($text === '' || ! isset($attributes[$attributeId])) {
                    continue;
                }
                $key = $attributeId."\0".mb_strtolower($text);
                $valueIds[$key] ??= $this->valueId($attributes[$attributeId], $text);
                $links[] = [
                    'product_variant_id' => $saved->id, 'catalog_attribute_id' => $attributeId,
                    'catalog_attribute_value_id' => $valueIds[$key], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        DB::table('product_variant_attribute_values')->whereIn('product_variant_id', $variantIds)->delete();
        foreach (array_chunk($links, 500) as $chunk) {
            DB::table('product_variant_attribute_values')->insert($chunk);
        }

        DB::table('product_catalog_attributes')->where('product_id', $product->id)->where('role', 'axis')
            ->whereNotIn('catalog_attribute_id', $axisIds)->delete();
        foreach (array_values($axisIds) as $position => $attributeId) {
            DB::table('product_catalog_attributes')->updateOrInsert(
                ['product_id' => $product->id, 'catalog_attribute_id' => $attributeId],
                ['role' => 'axis', 'position' => $position, 'updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    /**
     * Link a product's variants from their color/size columns (the colour/size
     * importer writes those directly). Skipped when the product already varies
     * by an attribute the shop defined, which the columns cannot express.
     */
    public function syncFromColumns(Product $product): void
    {
        if (! self::ready()) {
            return;
        }
        $custom = DB::table('product_catalog_attributes as pca')
            ->join('catalog_attributes as a', 'a.id', '=', 'pca.catalog_attribute_id')
            ->where('pca.product_id', $product->id)->where('pca.role', 'axis')->whereNull('a.code')->exists();
        if ($custom) {
            return;
        }
        $variants = ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')
            ->get(['code', 'color', 'size'])->map(fn ($v) => $v->only(['code', 'color', 'size']))->all();
        $this->sync($product, [], $variants);
    }

    /**
     * Copy a product's axes and variant values onto its duplicate.
     *
     * @param  array<int, int>  $variantIdMap  original variant id => copy's variant id
     */
    public function copy(Product $from, Product $to, array $variantIdMap): void
    {
        if (! self::ready() || ! $variantIdMap) {
            return;
        }
        $now = now();
        foreach (DB::table('product_catalog_attributes')->where('product_id', $from->id)->get() as $row) {
            DB::table('product_catalog_attributes')->insertOrIgnore([
                'product_id' => $to->id, 'catalog_attribute_id' => $row->catalog_attribute_id,
                'role' => $row->role, 'position' => $row->position, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $rows = [];
        foreach (DB::table('product_variant_attribute_values')->whereIn('product_variant_id', array_keys($variantIdMap))->get() as $link) {
            $rows[] = [
                'product_variant_id' => $variantIdMap[$link->product_variant_id], 'catalog_attribute_id' => $link->catalog_attribute_id,
                'catalog_attribute_value_id' => $link->catalog_attribute_value_id, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('product_variant_attribute_values')->insertOrIgnore($rows);
    }

    /**
     * Rebuild the names (and color/size columns) of the live variants that use
     * these values, after the values were renamed on the attributes screen.
     *
     * @param  array<int, int>  $valueIds
     */
    public function renameVariantsUsing(array $valueIds): void
    {
        $variantIds = DB::table('product_variant_attribute_values as l')
            ->join('product_variants as v', 'v.id', '=', 'l.product_variant_id')
            ->whereNull('v.deleted_at')->whereIn('l.catalog_attribute_value_id', $valueIds)
            ->distinct()->pluck('l.product_variant_id');

        foreach ($variantIds->chunk(500) as $chunk) {
            $rows = DB::table('product_variant_attribute_values as l')
                ->join('product_variants as v', 'v.id', '=', 'l.product_variant_id')
                ->join('catalog_attribute_values as cv', 'cv.id', '=', 'l.catalog_attribute_value_id')
                ->join('catalog_attributes as a', 'a.id', '=', 'l.catalog_attribute_id')
                ->leftJoin('product_catalog_attributes as pca', function ($join) {
                    $join->on('pca.product_id', '=', 'v.product_id')->on('pca.catalog_attribute_id', '=', 'l.catalog_attribute_id');
                })
                ->whereIn('l.product_variant_id', $chunk)
                ->orderBy('l.product_variant_id')->orderBy('pca.position')
                ->get(['l.product_variant_id', 'cv.value', 'a.code']);

            foreach ($rows->groupBy('product_variant_id') as $variantId => $values) {
                $update = ['name' => $values->pluck('value')->implode(' / ')];
                foreach ($values as $value) {
                    if ($value->code === 'color' || $value->code === 'size') {
                        $update[$value->code] = $value->value;
                    }
                }
                ProductVariant::whereKey($variantId)->update($update);
            }
        }
    }

    /**
     * For the product form: the product's axis ids and each variant's values.
     *
     * @return array{axes: array<int, int>, options: array<int, array<int, string>>}
     */
    public function forProduct(int $productId): array
    {
        if (! self::ready()) {
            return ['axes' => [], 'options' => []];
        }
        $axes = DB::table('product_catalog_attributes as pca')
            ->join('catalog_attributes as a', 'a.id', '=', 'pca.catalog_attribute_id')
            ->where('pca.product_id', $productId)->where('pca.role', 'axis')->whereNull('a.deleted_at')
            ->orderBy('pca.position')->pluck('pca.catalog_attribute_id')->map(fn ($id) => (int) $id)->all();

        $options = [];
        DB::table('product_variant_attribute_values as l')
            ->join('product_variants as v', 'v.id', '=', 'l.product_variant_id')
            ->join('catalog_attribute_values as cv', 'cv.id', '=', 'l.catalog_attribute_value_id')
            ->where('v.product_id', $productId)->whereNull('v.deleted_at')
            ->get(['l.product_variant_id', 'l.catalog_attribute_id', 'cv.value'])
            ->each(function ($row) use (&$options) {
                $options[(int) $row->product_variant_id][(int) $row->catalog_attribute_id] = $row->value;
            });

        if (! $axes) {
            // Not linked yet (WooCommerce sync, older seeds): open the form on the
            // built-in colour / size when every variant has them; saving links them.
            $variants = DB::table('product_variants')->where('product_id', $productId)->whereNull('deleted_at')
                ->get(['id', 'color', 'size']);
            $builtIn = CatalogAttribute::whereIn('code', ['color', 'size'])->pluck('id', 'code');
            foreach (['color', 'size'] as $field) {
                if (! isset($builtIn[$field]) || $variants->isEmpty() || ! $variants->every(fn ($v) => filled($v->{$field}))) {
                    continue;
                }
                $axes[] = (int) $builtIn[$field];
                foreach ($variants as $v) {
                    $options[(int) $v->id][(int) $builtIn[$field]] = trim((string) $v->{$field});
                }
            }
        }

        return ['axes' => $axes, 'options' => $options];
    }

    /**
     * A variant product's axes with every live variant's values, or null when
     * the product has no axes or a variant lacks a value on one of them.
     *
     * @return array{axes: array<int, array{id: int, name: string, code: ?string, type: string, values: array<int, string>}>, values: array<int, array<int, string>>}|null
     */
    public function matrixFor(int $productId): ?array
    {
        if (! self::ready()) {
            return null;
        }
        $en = app()->getLocale() === 'en';
        $axes = DB::table('product_catalog_attributes as pca')
            ->join('catalog_attributes as a', 'a.id', '=', 'pca.catalog_attribute_id')
            ->where('pca.product_id', $productId)->where('pca.role', 'axis')->whereNull('a.deleted_at')
            ->orderBy('pca.position')->get(['a.id', 'a.name', 'a.name_en', 'a.code', 'a.type']);
        if ($axes->isEmpty()) {
            return null;
        }
        $variantIds = ProductVariant::where('product_id', $productId)->whereNull('deleted_at')->orderBy('id')->pluck('id');
        $links = DB::table('product_variant_attribute_values as l')
            ->join('catalog_attribute_values as cv', 'cv.id', '=', 'l.catalog_attribute_value_id')
            ->whereIn('l.product_variant_id', $variantIds)
            ->orderBy('cv.sort_order')->orderBy('cv.id')
            ->get(['l.product_variant_id', 'l.catalog_attribute_id', 'cv.value']);

        $values = [];
        foreach ($variantIds as $variantId) {
            $row = [];
            foreach ($axes as $axis) {
                $link = $links->first(fn ($l) => (int) $l->product_variant_id === (int) $variantId && (int) $l->catalog_attribute_id === (int) $axis->id);
                if (! $link) {
                    return null;
                }
                $row[] = (string) $link->value;
            }
            $values[(int) $variantId] = $row;
        }

        return [
            'axes' => $axes->map(fn ($axis) => [
                'id' => (int) $axis->id,
                'name' => ($en && $axis->name_en) ? $axis->name_en : $axis->name,
                'code' => $axis->code,
                'type' => $axis->type,
                'values' => $links->where('catalog_attribute_id', $axis->id)->pluck('value')->map(fn ($v) => (string) $v)->unique()->values()->all(),
            ])->values()->all(),
            'values' => $values,
        ];
    }

    /** Every attribute with its values, for pickers (product form, attributes screen). */
    public static function catalog(): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        return CatalogAttribute::with(['values' => fn ($q) => $q->select('id', 'catalog_attribute_id', 'value', 'value_en', 'hex', 'sort_order')])
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'name_en', 'code', 'type', 'unit', 'is_filterable', 'sort_order']);
    }

    private function decodeAxes($input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input)) {
            return [];
        }
        $ids = [];
        foreach ($input as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if (count($ids) > CatalogAttribute::MAX_AXES) {
            throw ValidationException::withMessages(['axes' => [self::msg('أقصى عدد للخصائص اللي بتعمل متغيرات '.CatalogAttribute::MAX_AXES.'.', 'A product can vary by at most '.CatalogAttribute::MAX_AXES.' attributes.')]]);
        }

        return $ids;
    }

    /** color/size only (older clients, imports): the built-in attributes become the axes. */
    private function legacyAxes(array $variants): array
    {
        $builtIn = CatalogAttribute::whereIn('code', ['color', 'size'])->pluck('id', 'code');
        $axes = [];
        foreach (['color', 'size'] as $field) {
            if (isset($builtIn[$field]) && collect($variants)->contains(fn ($v) => filled($v[$field] ?? null))) {
                $axes[] = (int) $builtIn[$field];
            }
        }
        foreach ($variants as &$variant) {
            foreach (['color', 'size'] as $field) {
                if (isset($builtIn[$field]) && filled($variant[$field] ?? null)) {
                    $variant['options'][(int) $builtIn[$field]] = trim((string) $variant[$field]);
                }
            }
        }
        unset($variant);

        return [$axes, $variants];
    }

    /** The id of the attribute value with this text, adding it (or restoring a deleted one) when missing. */
    public function valueId(CatalogAttribute $attribute, string $text): int
    {
        $existing = CatalogAttributeValue::withTrashed()->where('catalog_attribute_id', $attribute->id)
            ->where('value', $text)->first();
        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            return (int) $existing->id;
        }

        return (int) CatalogAttributeValue::create([
            'catalog_attribute_id' => $attribute->id, 'value' => $text,
            'hex' => $attribute->type === 'color' ? StoreSwatches::hexFor($text, $this->swatches()) : null,
            'sort_order' => (int) CatalogAttributeValue::where('catalog_attribute_id', $attribute->id)->max('sort_order') + 1,
        ])->id;
    }

    private ?array $swatches = null;

    private function swatches(): array
    {
        if ($this->swatches === null) {
            try {
                $this->swatches = StoreSwatches::sanitize(StoreSetting::query()->value('color_swatches') ?? []);
            } catch (\Throwable) {
                $this->swatches = [];
            }
        }

        return $this->swatches;
    }

    private static function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }

    private function clear(Product $product, Collection $variantIds): void
    {
        DB::table('product_variant_attribute_values')->whereIn('product_variant_id', $variantIds)->delete();
        DB::table('product_catalog_attributes')->where('product_id', $product->id)->where('role', 'axis')->delete();
    }
}
