<?php

namespace App\Services\Catalog;

use App\Models\CatalogAttribute;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Product specs («المواصفات»): one value per attribute for the whole product
 * (الخامة: قطن، الماركة الأصلية: سامسونج…). Variant axes are different: their
 * values change between a product's variants.
 *
 * The built-in «الخامة» / «الموسم» specs keep products.material / .season in
 * step, because the admin list, the sales report and the import read them.
 */
class ProductSpecs
{
    public const MAX = 40;

    /** Built-in spec attributes and the product column each one fills. */
    public const COLUMNS = ['material' => 'material', 'season' => 'season'];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= VariantAxes::ready() && Schema::hasTable('product_spec_values');
    }

    public static function reset(): void
    {
        self::$ready = null;
    }

    /**
     * Check the specs sent by the product form: [{attribute_id, value}…], in
     * display order. Empty values are dropped. Returns [attributeId => value],
     * or null when the request did not send specs (older clients).
     *
     * @param  array<int, int>  $axisIds  the product's variant axes: an attribute can't be both
     * @return array<int, string>|null
     */
    public function prepare($input, array $axisIds = []): ?array
    {
        if ($input === null || ! self::ready()) {
            return null;
        }
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input)) {
            return [];
        }

        $specs = [];
        foreach ($input as $row) {
            $attributeId = (int) ($row['attribute_id'] ?? 0);
            $value = trim((string) ($row['value'] ?? ''));
            if ($attributeId <= 0 || $value === '') {
                continue;
            }
            if (mb_strlen($value) > 100) {
                throw ValidationException::withMessages(['specs' => [self::msg('قيمة المواصفة طويلة: أقصى حاجة ١٠٠ حرف.', 'A spec value can be at most 100 characters.')]]);
            }
            $specs[$attributeId] = $value; // the last one wins if an attribute is repeated
        }
        if (count($specs) > self::MAX) {
            throw ValidationException::withMessages(['specs' => [self::msg('أقصى عدد للمواصفات '.self::MAX.'.', 'A product can have at most '.self::MAX.' specs.')]]);
        }
        if (! $specs) {
            return [];
        }

        $attributes = CatalogAttribute::whereIn('id', array_keys($specs))->get()->keyBy('id');
        if ($attributes->count() !== count($specs)) {
            throw ValidationException::withMessages(['specs' => [self::msg('خاصية من المواصفات مش موجودة. حدّث الصفحة وجرّب تاني.', 'One of the spec attributes no longer exists. Reload and try again.')]]);
        }
        foreach (array_intersect(array_keys($specs), $axisIds) as $attributeId) {
            $name = $attributes[$attributeId]->name;
            throw ValidationException::withMessages(['specs' => [self::msg(
                "«{$name}» مختارة كخاصية للمتغيرات، فمينفعش تبقى مواصفة كمان.",
                "\"{$name}\" is already a variant attribute, so it can't also be a spec."
            )]]);
        }

        return $specs;
    }

    /**
     * The product's spec values for prepare()'s result. Fills the material /
     * season columns from the built-in specs (null when removed).
     *
     * @param  array<int, string>  $specs
     */
    public function sync(Product $product, array $specs): void
    {
        if (! self::ready()) {
            return;
        }
        $attributes = CatalogAttribute::whereIn('id', array_keys($specs))->get()->keyBy('id');
        $axes = app(VariantAxes::class);
        $now = now();

        $rows = [];
        $position = 0;
        foreach ($specs as $attributeId => $value) {
            $attribute = $attributes[$attributeId] ?? null;
            if (! $attribute) {
                continue;
            }
            $rows[] = [
                'product_id' => $product->id, 'catalog_attribute_id' => $attribute->id,
                'catalog_attribute_value_id' => $axes->valueId($attribute, $value),
                'position' => $position++, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        DB::table('product_spec_values')->where('product_id', $product->id)->delete();
        DB::table('product_spec_values')->insert($rows);

        $columns = [];
        $byCode = $attributes->filter(fn ($a) => isset(self::COLUMNS[$a->code ?? '']))->keyBy('code');
        foreach (self::COLUMNS as $code => $column) {
            $columns[$column] = isset($byCode[$code]) ? $specs[$byCode[$code]->id] : null;
        }
        if (array_diff_assoc(array_map('strval', $columns), array_map('strval', $product->only(array_keys($columns))))) {
            $product->forceFill($columns)->saveQuietly();
        }
    }

    /**
     * Older paths that only set products.material / .season (import, API
     * clients without specs): link those to the built-in specs, keeping the
     * product's other specs.
     */
    public function syncFromColumns(Product $product): void
    {
        if (! self::ready()) {
            return;
        }
        $builtIn = CatalogAttribute::whereIn('code', array_keys(self::COLUMNS))->get()->keyBy('code');
        $axes = app(VariantAxes::class);
        $now = now();
        foreach (self::COLUMNS as $code => $column) {
            $attribute = $builtIn[$code] ?? null;
            if (! $attribute) {
                continue;
            }
            $value = trim((string) $product->{$column});
            if ($value === '' || mb_strlen($value) > 100) {
                DB::table('product_spec_values')->where('product_id', $product->id)->where('catalog_attribute_id', $attribute->id)->delete();

                continue;
            }
            $valueId = $axes->valueId($attribute, $value);
            $key = ['product_id' => $product->id, 'catalog_attribute_id' => $attribute->id];
            if (DB::table('product_spec_values')->where($key)->exists()) {
                DB::table('product_spec_values')->where($key)->update(['catalog_attribute_value_id' => $valueId, 'updated_at' => $now]);
            } else {
                $position = DB::table('product_spec_values')->where('product_id', $product->id)->max('position');
                DB::table('product_spec_values')->insert($key + [
                    'catalog_attribute_value_id' => $valueId, 'position' => $position === null ? 0 : $position + 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function copy(Product $from, Product $to): void
    {
        if (! self::ready()) {
            return;
        }
        $now = now();
        $rows = DB::table('product_spec_values')->where('product_id', $from->id)->orderBy('position')->get()
            ->map(fn ($r) => [
                'product_id' => $to->id, 'catalog_attribute_id' => $r->catalog_attribute_id,
                'catalog_attribute_value_id' => $r->catalog_attribute_value_id, 'position' => $r->position,
                'created_at' => $now, 'updated_at' => $now,
            ])->all();
        DB::table('product_spec_values')->where('product_id', $to->id)->delete();
        DB::table('product_spec_values')->insert($rows);
    }

    /**
     * For the product form: [{attribute_id, value}] in display order. Products
     * not linked yet fall back to their material / season columns.
     *
     * @return array<int, array{attribute_id: int, value: string}>
     */
    public function forProduct(int $productId): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('product_spec_values as s')
            ->join('catalog_attributes as a', 'a.id', '=', 's.catalog_attribute_id')
            ->join('catalog_attribute_values as v', 'v.id', '=', 's.catalog_attribute_value_id')
            ->where('s.product_id', $productId)->whereNull('a.deleted_at')
            ->orderBy('s.position')->orderBy('s.id')
            ->get(['s.catalog_attribute_id', 'v.value', 'a.code']);

        $specs = $rows->map(fn ($r) => ['attribute_id' => (int) $r->catalog_attribute_id, 'value' => (string) $r->value])->all();

        $linked = $rows->pluck('code')->filter()->all();
        $product = DB::table('products')->where('id', $productId)->first(array_values(self::COLUMNS));
        $builtIn = CatalogAttribute::whereIn('code', array_keys(self::COLUMNS))->pluck('id', 'code');
        foreach (self::COLUMNS as $code => $column) {
            $value = trim((string) ($product->{$column} ?? ''));
            if ($value !== '' && ! in_array($code, $linked, true) && isset($builtIn[$code])) {
                $specs[] = ['attribute_id' => (int) $builtIn[$code], 'value' => $value];
            }
        }

        return $specs;
    }

    /**
     * For the online product page: [{name, value, unit}] in display order,
     * in the visitor's language.
     *
     * @return Collection<int, array{name: string, value: string, unit: ?string}>
     */
    public function forStorefront(int $productId): Collection
    {
        if (! self::ready()) {
            return collect();
        }
        $en = app()->getLocale() === 'en';

        return DB::table('product_spec_values as s')
            ->join('catalog_attributes as a', 'a.id', '=', 's.catalog_attribute_id')
            ->join('catalog_attribute_values as v', 'v.id', '=', 's.catalog_attribute_value_id')
            ->where('s.product_id', $productId)->whereNull('a.deleted_at')
            ->orderBy('s.position')->orderBy('s.id')
            ->get(['a.name', 'a.name_en', 'a.unit', 'v.value', 'v.value_en'])
            ->map(fn ($r) => [
                'name' => ($en && $r->name_en) ? $r->name_en : $r->name,
                'value' => ($en && $r->value_en) ? $r->value_en : $r->value,
                'unit' => $r->unit,
            ]);
    }

    /** Built-in spec values were renamed: rewrite the product columns that hold the old text. */
    public function renameColumnsUsing(array $valueIds): void
    {
        if (! self::ready() || ! $valueIds) {
            return;
        }
        $rows = DB::table('product_spec_values as s')
            ->join('catalog_attributes as a', 'a.id', '=', 's.catalog_attribute_id')
            ->join('catalog_attribute_values as v', 'v.id', '=', 's.catalog_attribute_value_id')
            ->whereIn('s.catalog_attribute_value_id', $valueIds)->whereIn('a.code', array_keys(self::COLUMNS))
            ->get(['s.product_id', 'a.code', 'v.value']);
        foreach ($rows as $row) {
            DB::table('products')->where('id', $row->product_id)->update([self::COLUMNS[$row->code] => $row->value]);
        }
    }

    private static function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
