<?php

namespace App\Imports;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubCategory;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Catalog\VariantAxes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Heading-row reader used by every product importer (Excel::toArray), plus
 * the colour/size importer (products/import/color-size).
 *
 * Colour/size template — one row per variant; rows sharing product_code (or,
 * when the code is blank, product_name) become ONE variant product:
 *
 *   product_name *     first row of the product; later rows may stay blank
 *   product_code       blank = generated
 *   category *         created when missing      sub_category  (optional)
 *   unit *             must exist (name or short name)
 *   brand              created when missing      material, season (optional)
 *   color, size        at least one of them (or variant_name)
 *   variant_name       only when there is no colour/size
 *   variant_code       blank = generated; must be unique
 *   cost, price *      product defaults for its rows
 *   variant_cost, variant_price   override cost/price for that row
 *   variant_wholesale, variant_min_price (optional)
 *
 * If the product code already exists as a variant product, only its missing
 * colour/size combinations are added (existing ones are skipped). The whole
 * file is checked first; any error rejects the file with row numbers.
 * Stock starts at 0 in every warehouse (opening stock has its own import).
 */
class ProductImport implements WithHeadingRow
{
    public const COLOR_SIZE_COLUMNS = [
        'product_name', 'product_code', 'category', 'sub_category', 'unit', 'brand', 'material', 'season',
        'color', 'size', 'variant_name', 'variant_code', 'cost', 'price',
        'variant_cost', 'variant_price', 'variant_wholesale', 'variant_min_price',
    ];

    private const MAX_ERRORS = 50;

    public function collection(Collection $rows) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows  heading-row arrays (first sheet)
     * @return array{products:int, extended:int, variants:int, skipped:int}
     *
     * @throws ValidationException
     */
    public static function importColorSize(array $rows): array
    {
        return (new self)->runColorSize($rows);
    }

    private array $errors = [];

    private function runColorSize(array $rows): array
    {
        $groups = [];
        $fileCodes = [];

        foreach ($rows as $index => $raw) {
            $row = $this->normalize(is_array($raw) ? $raw : []);
            if (! array_filter($row, fn ($v) => $v !== '')) {
                continue; // blank line
            }
            $line = $index + 2; // + heading row, 1-based

            $name = $row['product_name'] ?: ($row['name'] ?? '');
            $code = $row['product_code'] ?: ($row['code'] ?? '');
            $groupKey = $code !== '' ? 'c:'.mb_strtolower($code) : 'n:'.mb_strtolower($name);
            if ($code === '' && $name === '') {
                $this->error($line, 'Product name or code is missing.', 'اسم الصنف أو كوده ناقص.');

                continue;
            }

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = ['line' => $line, 'code' => $code, 'name' => $name, 'variants' => [], 'combos' => []]
                    + array_intersect_key($row, array_flip(['category', 'sub_category', 'unit', 'brand', 'material', 'season', 'cost', 'price']));
            }
            $group = &$groups[$groupKey];
            // Product columns: blank = same as the product's first row; a
            // different value is a mistake in the file.
            foreach (['name', 'category', 'unit', 'brand'] as $field) {
                $value = $field === 'name' ? $name : $row[$field];
                if ($value === '') {
                    continue;
                }
                if ($group[$field] === '') {
                    $group[$field] = $value;
                } elseif (mb_strtolower($group[$field]) !== mb_strtolower($value)) {
                    $this->error($line, "{$field} differs from the product's first row (row {$group['line']}).", "{$this->arField($field)} مختلف عن أول سطر للصنف (سطر {$group['line']}).");
                }
            }

            $color = $row['color'];
            $size = $row['size'];
            $variantName = ($color !== '' || $size !== '') ? implode(' / ', array_filter([$color, $size], fn ($v) => $v !== '')) : $row['variant_name'];
            if ($variantName === '') {
                $this->error($line, 'Color and size are missing (use the single products import for products without variants).', 'اللون والمقاس ناقصين (الأصناف من غير ألوان ومقاسات ليها استيراد الأصناف العادية).');
                unset($group);

                continue;
            }
            $combo = mb_strtolower($variantName);
            if (isset($group['combos'][$combo])) {
                $this->error($line, "\"{$variantName}\" is repeated for this product (row {$group['combos'][$combo]}).", "«{$variantName}» متكرر للصنف ده (سطر {$group['combos'][$combo]}).");
                unset($group);

                continue;
            }
            $group['combos'][$combo] = $line;

            $cost = $row['variant_cost'] !== '' ? $row['variant_cost'] : ($row['cost'] !== '' ? $row['cost'] : $group['cost']);
            $price = $row['variant_price'] !== '' ? $row['variant_price'] : ($row['price'] !== '' ? $row['price'] : $group['price']);
            foreach (['cost' => $cost, 'price' => $price, 'variant_wholesale' => $row['variant_wholesale'], 'variant_min_price' => $row['variant_min_price']] as $field => $value) {
                $required = in_array($field, ['cost', 'price'], true);
                if (($required && $value === '') || ($value !== '' && (! is_numeric($value) || (float) $value < 0))) {
                    $this->error($line, "{$field} must be a number of 0 or more.", "{$this->arField($field)} لازم يكون رقم صفر أو أكتر.");
                }
            }

            $variantCode = $row['variant_code'];
            if ($variantCode !== '') {
                $k = mb_strtolower($variantCode);
                if (isset($fileCodes[$k])) {
                    $this->error($line, "Variant code \"{$variantCode}\" is repeated in the file (row {$fileCodes[$k]}).", "كود التركيبة «{$variantCode}» متكرر في الملف (سطر {$fileCodes[$k]}).");
                }
                $fileCodes[$k] = $line;
            }

            $group['variants'][] = [
                'line' => $line, 'name' => $variantName, 'combo' => $combo,
                'color' => $color !== '' ? $color : null, 'size' => $size !== '' ? $size : null,
                'code' => $variantCode, 'cost' => (float) $cost, 'price' => (float) $price,
                'wholesale' => is_numeric($row['variant_wholesale']) ? (float) $row['variant_wholesale'] : 0,
                'min_price' => is_numeric($row['variant_min_price']) ? (float) $row['variant_min_price'] : 0,
            ];
            unset($group);
        }

        if (! $groups && ! $this->errors) {
            $this->errors[] = $this->msg('The file is empty.', 'الملف فاضي.');
        }

        // ---- database checks ----
        $takenCodes = array_fill_keys(array_map('mb_strtolower', array_merge(
            Product::whereNull('deleted_at')->pluck('code')->all(),
            ProductVariant::whereNull('deleted_at')->pluck('code')->all()
        )), true);
        $units = [];

        foreach ($groups as $key => &$group) {
            $line = $group['line'];
            if ($group['name'] === '') {
                $this->error($line, 'Product name is missing.', 'اسم الصنف ناقص.');
            }
            $group['product'] = $group['code'] !== ''
                ? Product::whereNull('deleted_at')->where('code', $group['code'])->first()
                : null;

            if ($group['product'] && $group['product']->type !== 'is_variant') {
                $this->error($line, "Product code \"{$group['code']}\" already belongs to a product without colors/sizes.", "كود الصنف «{$group['code']}» مستخدم لصنف من غير ألوان ومقاسات.");

                continue;
            }
            if (! $group['product']) {
                if ($group['code'] !== '' && isset($takenCodes[mb_strtolower($group['code'])])) {
                    $this->error($line, "Product code \"{$group['code']}\" is already used by a variant.", "كود الصنف «{$group['code']}» مستخدم لتركيبة.");
                }
                if ($group['category'] === '') {
                    $this->error($line, 'Category is missing.', 'التصنيف ناقص.');
                }
                if ($group['unit'] === '') {
                    $this->error($line, 'Unit is missing.', 'الوحدة ناقصة.');
                } else {
                    $unitKey = mb_strtolower($group['unit']);
                    $units[$unitKey] ??= Unit::whereNull('deleted_at')
                        ->where(fn ($q) => $q->where('ShortName', $group['unit'])->orWhere('name', $group['unit']))->first();
                    if (! $units[$unitKey]) {
                        $this->error($line, "Unit \"{$group['unit']}\" does not exist.", "الوحدة «{$group['unit']}» مش موجودة.");
                    }
                }
            }

            // Existing variant product: skip combinations it already has.
            $existing = [];
            if ($group['product']) {
                foreach (ProductVariant::whereNull('deleted_at')->where('product_id', $group['product']->id)->get(['name', 'color', 'size']) as $v) {
                    $existing[mb_strtolower((string) $v->name)] = true;
                    if ($v->color || $v->size) {
                        $existing[mb_strtolower(implode(' / ', array_filter([$v->color, $v->size])))] = true;
                    }
                }
            }
            $group['skipped'] = 0;
            $group['variants'] = array_values(array_filter($group['variants'], function ($v) use ($existing, &$group) {
                if (isset($existing[$v['combo']])) {
                    $group['skipped']++;

                    return false;
                }

                return true;
            }));
            foreach ($group['variants'] as $v) {
                if ($v['code'] !== '' && isset($takenCodes[mb_strtolower($v['code'])])) {
                    $this->error($v['line'], "Variant code \"{$v['code']}\" already exists.", "كود التركيبة «{$v['code']}» موجود قبل كده.");
                }
            }
        }
        unset($group);

        if ($this->errors) {
            throw ValidationException::withMessages(['file' => array_slice($this->errors, 0, self::MAX_ERRORS)]);
        }

        // ---- save ----
        return DB::transaction(function () use ($groups, $units, $takenCodes) {
            $warehouses = Warehouse::whereNull('deleted_at')->pluck('id')->all();
            $result = ['products' => 0, 'extended' => 0, 'variants' => 0, 'skipped' => 0];

            foreach ($groups as $group) {
                $result['skipped'] += $group['skipped'];
                if (! $group['variants']) {
                    continue;
                }
                $product = $group['product'];
                if ($product) {
                    $result['extended']++;
                } else {
                    $category = Category::firstOrCreate(['name' => $group['category']]);
                    $subCategoryId = null;
                    if (($group['sub_category'] ?? '') !== '') {
                        $subCategoryId = SubCategory::firstOrCreate(['category_id' => $category->id, 'name' => $group['sub_category']], ['status' => true])->id;
                    }
                    $brandId = $group['brand'] !== '' ? Brand::firstOrCreate(['name' => $group['brand']])->id : null;
                    $unit = $units[mb_strtolower($group['unit'])];
                    $code = $group['code'] !== '' ? $group['code'] : $this->freshCode($takenCodes);
                    $takenCodes[mb_strtolower($code)] = true;
                    $first = $group['variants'][0];

                    $product = Product::create([
                        'type' => 'is_variant', 'is_variant' => 1, 'is_imei' => 0, 'not_selling' => 0, 'is_active' => 1,
                        'Type_barcode' => 'CODE128', 'image' => 'no-image.png', 'TaxNet' => 0, 'tax_method' => 1,
                        'name' => $group['name'], 'code' => $code,
                        'price' => $first['price'], 'cost' => $first['cost'], 'wholesale_price' => 0, 'min_price' => 0,
                        'category_id' => $category->id, 'sub_category_id' => $subCategoryId, 'brand_id' => $brandId,
                        'unit_id' => $unit->id, 'unit_sale_id' => $unit->id, 'unit_purchase_id' => $unit->id,
                        'stock_alert' => 0, 'note' => null,
                    ]);
                    foreach (['material', 'season'] as $field) {
                        if (($group[$field] ?? '') !== '') {
                            $product->{$field} = mb_substr($group[$field], 0, 100);
                        }
                    }
                    $product->save();
                    $result['products']++;
                }

                foreach ($group['variants'] as $v) {
                    $variantCode = $v['code'] !== '' ? $v['code'] : $this->freshCode($takenCodes);
                    $takenCodes[mb_strtolower($variantCode)] = true;
                    $variantId = DB::table('product_variants')->insertGetId([
                        'product_id' => $product->id, 'name' => $v['name'], 'code' => $variantCode,
                        'color' => $v['color'] !== null ? mb_substr($v['color'], 0, 100) : null,
                        'size' => $v['size'] !== null ? mb_substr($v['size'], 0, 100) : null,
                        'cost' => $v['cost'], 'price' => $v['price'], 'wholesale' => $v['wholesale'], 'min_price' => $v['min_price'],
                        'image' => 'no-image.png', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $stockRows = array_map(fn ($wid) => [
                        'product_id' => $product->id, 'warehouse_id' => $wid, 'product_variant_id' => $variantId,
                        'manage_stock' => 1, 'qte' => 0, 'created_at' => now(), 'updated_at' => now(),
                    ], $warehouses);
                    if ($stockRows) {
                        DB::table('product_warehouse')->insert($stockRows);
                    }
                    $result['variants']++;
                }
                // Link the new colour / size values and the material / season to the built-in attributes.
                app(VariantAxes::class)->syncFromColumns($product);
                app(\App\Services\Catalog\ProductSpecs::class)->syncFromColumns($product);
            }

            return $result;
        });
    }

    /** Lower-case snake keys, trimmed strings with HTML stripped; known columns always present. */
    private function normalize(array $raw): array
    {
        $row = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            $k = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $key), '_'));
            $v = $value === null ? '' : trim(strip_tags((string) $value));
            $row[$k] = str_replace(['<', '>'], '', $v);
        }
        foreach ([...self::COLOR_SIZE_COLUMNS, 'name', 'code'] as $column) {
            $row[$column] ??= '';
        }

        return $row;
    }

    /** Legacy-style 8-digit code, unique against products and variants. */
    private function freshCode(array $taken): string
    {
        do {
            $code = (string) random_int(10000000, 99999999);
        } while (isset($taken[$code]));

        return $code;
    }

    private function error(int $line, string $en, string $ar): void
    {
        $this->errors[] = $this->msg("Row {$line}: {$en}", "سطر {$line}: {$ar}");
    }

    private function arField(string $field): string
    {
        return [
            'name' => 'اسم الصنف', 'category' => 'التصنيف', 'unit' => 'الوحدة', 'brand' => 'الماركة',
            'cost' => 'التكلفة', 'price' => 'السعر', 'variant_wholesale' => 'سعر الجملة', 'variant_min_price' => 'أقل سعر بيع',
        ][$field] ?? $field;
    }

    private function msg(string $en, string $ar): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
