<?php

namespace App\Http\Controllers\Products;

use App\Exports\StockExport;
use App\Imports\OpeningStockRowsImport;
use App\Imports\ProductImport;
use App\Models\Brand;
use App\Models\Adjustment;
use App\Models\AdjustmentDetail;
use App\Models\Category;
use App\Services\CatalogAttributes;
use App\Services\Inventory\DeleteGuard;
use App\Services\Inventory\StockBatch;
use App\Services\Inventory\WarehouseAccess;
use App\Models\SubCategory;
use App\Models\CombinedProduct;
use App\Models\CountStock;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductPack;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\ProductWarehouseLocation;
use App\Services\ProductGalleryService;
use App\Support\CountStockFiles;
use App\utils\helpers;
use Carbon\Carbon;
use DB;
use Excel;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManagerStatic as Image;
use App\Http\Controllers\BaseController;

/**
 * Excel / CSV product importers: single, service and variant products, and the
 * update-only (cost / price) import.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class ProductImportController extends BaseController
{
    /**
     * IMPORT: Single products (no variants)
     * Expected headers per row:
     * name, code, price, cost, category, unit, brand (opt), stock_alert (opt), note (opt)
     */
    public function import_single_products(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_import', Product::class);
        ini_set('max_execution_time', 2000);

        $request->validate([
            'products' => 'required|mimes:xls,xlsx',
        ]);

        // Read first sheet with headings → associative rows
        $rows = Excel::toArray(new ProductImport, $request->file('products'))[0] ?? [];

        // Drop rows that are entirely empty (all values null/blank)
        $rows = array_values(array_filter($rows, function ($row) {
            if (! is_array($row)) {
                return false;
            }
            foreach ($row as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    return true;
                }
            }

            return false;
        }));

        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.']);
        }

        $warehouses = Warehouse::whereNull('deleted_at')->pluck('id')->toArray();

        // Preload existing codes (products & variants)
        $existingProductCodes = Product::whereNull('deleted_at')->pluck('code')->all();
        $existingVariantCodes = ProductVariant::whereNull('deleted_at')->pluck('code')->all();
        $existingCodesSet = array_fill_keys(array_merge($existingProductCodes, $existingVariantCodes), true);

        $seenCodes = []; // duplicates inside the file
        $toCreate = [];

        foreach ($rows as $row) {
            $name = trim($row['name'] ?? '');
            $code = trim($row['code'] ?? '');
            // Support 'retail_price' as the canonical header; fallback to 'price'
            $price = $row['retail_price'] ?? ($row['price'] ?? null);
            $cost = $row['cost'] ?? null;
            $categoryName = $row['category'] ?? '';
            $subCategoryName = $row['sub_category'] ?? ($row['subcategory'] ?? '');
            $unitName = $row['unit'] ?? '';
            $brandName = $row['brand'] ?? '';
            $stockAlert = $row['stock_alert'] ?? 0;
            $note = $row['note'] ?? null;
            $wholesale = $row['wholesale_price'] ?? null;
            $minPrice = $row['min_price'] ?? null;

            if (! $name) {
                return response()->json(['status' => false, 'message' => 'Product name is missing.']);
            }
            if (! $code) {
                return response()->json(['status' => false, 'message' => "Product \"$name\" has no code."]);
            }

            if (isset($seenCodes[$code])) {
                return response()->json(['status' => false, 'message' => "Duplicate product code \"$code\" found in file."]);
            }
            if (isset($existingCodesSet[$code])) {
                return response()->json(['status' => false, 'message' => "Code \"$code\" already exists (product or variant)."]);
            }
            if (! is_numeric($price)) {
                return response()->json(['status' => false, 'message' => "Retail price for \"$name\" is invalid."]);
            }
            if (! is_numeric($cost)) {
                return response()->json(['status' => false, 'message' => "Cost for \"$name\" is invalid."]);
            }
            if ($wholesale !== null && $wholesale !== '' && ! is_numeric($wholesale)) {
                return response()->json(['status' => false, 'message' => "Wholesale price for \"$name\" is invalid."]);
            }
            if ($minPrice !== null && $minPrice !== '' && ! is_numeric($minPrice)) {
                return response()->json(['status' => false, 'message' => "Minimum price for \"$name\" is invalid."]);
            }

            $categoryName = trim($categoryName);
            if ($categoryName === '') {
                return response()->json(['status' => false, 'message' => "Missing category name for product \"$name\"."]);
            }

            $category = Category::firstOrCreate(['name' => $categoryName]);

            $subCategoryId = null;
            $subCategoryName = trim($subCategoryName);
            if ($subCategoryName !== '') {
                $subCategory = SubCategory::firstOrCreate(
                    ['category_id' => $category->id, 'name' => $subCategoryName],
                    ['status' => true]
                );
                $subCategoryId = $subCategory->id;
            }

            $unit = Unit::where('ShortName', $unitName)->orWhere('name', $unitName)->first();
            if (! $unit) {
                return response()->json(['status' => false, 'message' => "Unit \"$unitName\" for \"$name\" does not exist."]);
            }

            $brandId = null;
            if (trim($brandName) !== '') {
                $brand = Brand::firstOrCreate(['name' => trim($brandName)]);
                $brandId = $brand->id;
            }

            $seenCodes[$code] = true;

            $toCreate[] = [
                'name' => $name,
                'code' => $code,
                'price' => (float) $price,
                'cost' => (float) $cost,
                'category_id' => $category->id,
                'sub_category_id' => $subCategoryId,
                'unit_id' => $unit->id,
                'unit_sale_id' => $unit->id,
                'unit_purchase_id' => $unit->id,
                'brand_id' => $brandId,
                'stock_alert' => is_numeric($stockAlert) ? $stockAlert : 0,
                'note' => $note ?: null,
                'wholesale_price' => is_numeric($wholesale) ? (float) $wholesale : 0,
                'min_price' => is_numeric($minPrice) ? (float) $minPrice : 0,
            ];
        }

        try {
            DB::transaction(function () use ($toCreate, $warehouses) {
                DB::disableQueryLog(); // reduce memory during huge imports

                // MySQL prepared statement cap ≈ 65k placeholders.
                // We insert 4 columns per row → theoretical max ≈ 16k rows.
                // Use a safe margin to avoid "too many placeholders".
                $PW_BATCH_ROWS = 12000;

                $pwRows = [];

                foreach ($toCreate as $data) {
                    $product = Product::create([
                        // base
                        'type' => 'is_single',
                        'is_variant' => 0,
                        'is_imei' => 0,
                        'not_selling' => 0,
                        'is_active' => 1,
                        'Type_barcode' => 'CODE128',
                        'image' => 'no-image.png',
                        'TaxNet' => 0,
                        'tax_method' => 1,
                        'discount' => 0,
                        'discount_method' => 1,
                        // payload
                        ...$data,
                    ]);

                    if (Schema::hasTable('category_product') && ! empty($data['category_id'])) {
                        $product->categories()->sync([(int) $data['category_id']]);
                    }
                    if (Schema::hasTable('product_subcategory') && ! empty($data['sub_category_id'])) {
                        $product->subcategories()->sync([(int) $data['sub_category_id']]);
                    }

                    // Prepare product_warehouse rows for each warehouse
                    foreach ($warehouses as $wid) {
                        $pwRows[] = [
                            'product_id' => $product->id,
                            'warehouse_id' => $wid,
                            'manage_stock' => 1,
                            'qte' => 0,
                        ];
                    }

                    // Flush in batches to avoid exceeding placeholder limits
                    if (count($pwRows) >= $PW_BATCH_ROWS) {
                        DB::table('product_warehouse')->insert($pwRows);
                        $pwRows = [];
                    }
                }

                // Insert any remaining rows
                if (! empty($pwRows)) {
                    DB::table('product_warehouse')->insert($pwRows);
                }
            });

            return response()->json(['status' => true]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while importing: '.$e->getMessage(),
            ]);
        }
    }

    /**
     * IMPORT: Service products (single row per service, type = is_service). Cost is always 0.
     * Expected headers: name, code, retail_price/price, category, unit, wholesale_price (opt), min_price (opt), brand (opt), note (opt)
     */
    public function import_service_products(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_import', Product::class);
        ini_set('max_execution_time', 2000);

        $request->validate([
            'products' => 'required|mimes:xls,xlsx',
        ]);

        $rows = Excel::toArray(new ProductImport, $request->file('products'))[0] ?? [];

        $rows = array_values(array_filter($rows, function ($row) {
            if (! is_array($row)) {
                return false;
            }
            foreach ($row as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    return true;
                }
            }

            return false;
        }));

        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.']);
        }

        $warehouses = Warehouse::whereNull('deleted_at')->pluck('id')->toArray();

        $existingProductCodes = Product::whereNull('deleted_at')->pluck('code')->all();
        $existingVariantCodes = ProductVariant::whereNull('deleted_at')->pluck('code')->all();
        $existingCodesSet = array_fill_keys(array_merge($existingProductCodes, $existingVariantCodes), true);

        $seenCodes = [];
        $toCreate = [];

        foreach ($rows as $row) {
            $name = trim($row['name'] ?? '');
            $code = trim($row['code'] ?? '');
            $price = $row['retail_price'] ?? ($row['price'] ?? null);
            $categoryName = $row['category'] ?? '';
            $subCategoryName = $row['sub_category'] ?? ($row['subcategory'] ?? '');
            $unitName = $row['unit'] ?? '';
            $brandName = $row['brand'] ?? '';
            $note = $row['note'] ?? null;
            $wholesale = $row['wholesale_price'] ?? null;
            $minPrice = $row['min_price'] ?? null;

            if (! $name) {
                return response()->json(['status' => false, 'message' => 'Service name is missing.']);
            }
            if (! $code) {
                return response()->json(['status' => false, 'message' => "Service \"$name\" has no code."]);
            }

            if (isset($seenCodes[$code])) {
                return response()->json(['status' => false, 'message' => "Duplicate service code \"$code\" found in file."]);
            }
            if (isset($existingCodesSet[$code])) {
                return response()->json(['status' => false, 'message' => "Code \"$code\" already exists (product or variant)."]);
            }
            if (! is_numeric($price)) {
                return response()->json(['status' => false, 'message' => "Retail price for \"$name\" is invalid."]);
            }
            if ($wholesale !== null && $wholesale !== '' && ! is_numeric($wholesale)) {
                return response()->json(['status' => false, 'message' => "Wholesale price for \"$name\" is invalid."]);
            }
            if ($minPrice !== null && $minPrice !== '' && ! is_numeric($minPrice)) {
                return response()->json(['status' => false, 'message' => "Minimum price for \"$name\" is invalid."]);
            }

            $categoryName = trim($categoryName);
            if ($categoryName === '') {
                return response()->json(['status' => false, 'message' => "Missing category name for service \"$name\"."]);
            }

            $category = Category::firstOrCreate(['name' => $categoryName]);

            $subCategoryId = null;
            $subCategoryName = trim($subCategoryName);
            if ($subCategoryName !== '') {
                $subCategory = SubCategory::firstOrCreate(
                    ['category_id' => $category->id, 'name' => $subCategoryName],
                    ['status' => true]
                );
                $subCategoryId = $subCategory->id;
            }

            $unit = Unit::where('ShortName', $unitName)->orWhere('name', $unitName)->first();
            if (! $unit) {
                return response()->json(['status' => false, 'message' => "Unit \"$unitName\" for \"$name\" does not exist."]);
            }

            $brandId = null;
            if (trim($brandName) !== '') {
                $brand = Brand::firstOrCreate(['name' => trim($brandName)]);
                $brandId = $brand->id;
            }

            $seenCodes[$code] = true;

            $toCreate[] = [
                'name' => $name,
                'code' => $code,
                'price' => (float) $price,
                'cost' => 0,
                'category_id' => $category->id,
                'sub_category_id' => $subCategoryId,
                'unit_id' => $unit->id,
                'unit_sale_id' => $unit->id,
                'unit_purchase_id' => $unit->id,
                'brand_id' => $brandId,
                'stock_alert' => 0,
                'note' => $note ?: null,
                'wholesale_price' => is_numeric($wholesale) ? (float) $wholesale : 0,
                'min_price' => is_numeric($minPrice) ? (float) $minPrice : 0,
            ];
        }

        try {
            DB::transaction(function () use ($toCreate, $warehouses) {
                DB::disableQueryLog();

                $PW_BATCH_ROWS = 12000;
                $pwRows = [];

                foreach ($toCreate as $data) {
                    $product = Product::create([
                        'type' => 'is_service',
                        'is_variant' => 0,
                        'is_imei' => 0,
                        'not_selling' => 0,
                        'is_active' => 1,
                        'Type_barcode' => 'CODE128',
                        'image' => 'no-image.png',
                        'TaxNet' => 0,
                        'tax_method' => 1,
                        'discount' => 0,
                        'discount_method' => 1,
                        ...$data,
                    ]);

                    if (Schema::hasTable('category_product') && ! empty($data['category_id'])) {
                        $product->categories()->sync([(int) $data['category_id']]);
                    }
                    if (Schema::hasTable('product_subcategory') && ! empty($data['sub_category_id'])) {
                        $product->subcategories()->sync([(int) $data['sub_category_id']]);
                    }

                    foreach ($warehouses as $wid) {
                        $pwRows[] = [
                            'product_id' => $product->id,
                            'warehouse_id' => $wid,
                            'manage_stock' => 0,
                            'qte' => 0,
                        ];
                    }

                    if (count($pwRows) >= $PW_BATCH_ROWS) {
                        DB::table('product_warehouse')->insert($pwRows);
                        $pwRows = [];
                    }
                }

                if (! empty($pwRows)) {
                    DB::table('product_warehouse')->insert($pwRows);
                }
            });

            return response()->json(['status' => true]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while importing: '.$e->getMessage(),
            ]);
        }
    }

    public function import_variant_products(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_import', Product::class);
        ini_set('max_execution_time', 2000);

        $request->validate([
            'products' => 'required|mimes:xls,xlsx',
        ]);

        // First sheet, heading row -> associative rows
        $rows = Excel::toArray(new ProductImport, $request->file('products'))[0] ?? [];

        // Drop rows that are entirely empty (all values null/blank)
        $rows = array_values(array_filter($rows, function ($row) {
            if (! is_array($row)) {
                return false;
            }
            foreach ($row as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    return true;
                }
            }

            return false;
        }));
        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.']);
        }

        // ---- helpers ----
        $normalizeKeys = function (array $row) {
            $out = [];
            foreach ($row as $k => $v) {
                $key = is_string($k) ? strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $k))) : $k;
                $out[$key] = $v;
            }

            return $out;
        };
        $firstVal = function (array $row, array $keys, $default = null) {
            foreach ($keys as $k) {
                if (array_key_exists($k, $row)) {
                    $vv = is_string($row[$k]) ? trim($row[$k]) : $row[$k];
                    if ($vv !== '' && $vv !== null) {
                        return $vv;
                    }
                }
            }

            return $default;
        };

        // sanitize plain text (strip HTML/JS, trim, neutralize common patterns)
        $clean = function ($v, $allowEmpty = false) {
            if (is_null($v)) {
                $v = '';
            }
            $v = (string) $v;
            $v = trim(strip_tags($v));
            $v = str_ireplace(['javascript:', '&#x', '&lt;', '&gt;'], '', $v);
            if (! $allowEmpty && $v === '') {
                return '';
            }
            if (preg_match('/[<>]/', $v)) {
                $v = str_replace(['<', '>'], '', $v);
            }

            return $v;
        };

        $warehouses = Warehouse::whereNull('deleted_at')->pluck('id')->toArray();

        // Global uniqueness set (DB): products.code + product_variants.code
        $existingProductCodes = Product::whereNull('deleted_at')->pluck('code')->all();
        $existingVariantCodes = ProductVariant::whereNull('deleted_at')->pluck('code')->all();
        $existingCodes = array_fill_keys(array_merge($existingProductCodes, $existingVariantCodes), true);

        // In-file sets
        $fileParentCodes = []; // product_code's seen in file
        $fileVariantCodes = []; // variant_code's seen in file

        $groups = []; // product_code => ['parent'=>..., 'variants'=>[]]

        // ---- parse & validate rows ----
        foreach ($rows as $raw) {
            $r = $normalizeKeys($raw);

            // Optional "type" must be is_variant if present
            $type = $firstVal($r, ['type'], null);
            if ($type !== null && strtolower($type) !== 'is_variant') {
                return response()->json(['status' => false, 'message' => 'File contains non-variant rows. Use the single-products importer for those.']);
            }

            // Your headers (then sanitize)
            $parentName = $clean((string) $firstVal($r, ['product_name', 'name'], ''));
            $parentCode = $clean((string) $firstVal($r, ['product_code', 'code', 'parent_code'], ''));
            $category = $clean((string) $firstVal($r, ['category', 'category_name'], ''));
            $subCategoryName = $clean((string) $firstVal($r, ['sub_category', 'subcategory', 'sub_category_name'], ''), true);
            $unitName = $clean((string) $firstVal($r, ['unit', 'unit_name', 'unit_short'], ''));
            $brandName = $clean((string) $firstVal($r, ['brand', 'brand_name'], ''), true);

            $vName = $clean((string) $firstVal($r, ['variant_name', 'name_variant'], ''));
            $vCode = $clean((string) $firstVal($r, ['variant_code', 'sku', 'variant_sku'], ''));
            $vCost = $firstVal($r, ['variant_cost', 'v_cost'], null);
            $vPrice = $firstVal($r, ['variant_price', 'v_price'], null);
            $vWholesale = $firstVal($r, ['variant_wholesale', 'v_wholesale'], null);
            $vMinPrice = $firstVal($r, ['variant_min_price', 'v_min_price'], null);

            // Required checks (same logic, now on sanitized values)
            if ($parentName === '') {
                return response()->json(['status' => false, 'message' => 'Parent product name is missing.']);
            }
            if ($parentCode === '') {
                return response()->json(['status' => false, 'message' => "Parent product \"$parentName\" has no parent code."]);
            }
            if ($category === '') {
                return response()->json(['status' => false, 'message' => "Missing category name for product \"$parentName\"."]);
            }
            if ($unitName === '') {
                return response()->json(['status' => false, 'message' => "Unit is missing for product \"$parentName\"."]);
            }
            if ($vName === '') {
                return response()->json(['status' => false, 'message' => "Variant name is missing for parent \"$parentName\"."]);
            }
            if ($vCode === '') {
                return response()->json(['status' => false, 'message' => "Variant code is missing for parent \"$parentName\"."]);
            }
            if (! is_numeric($vCost)) {
                return response()->json(['status' => false, 'message' => "Variant cost for \"$vName\" is invalid."]);
            }
            if (! is_numeric($vPrice)) {
                return response()->json(['status' => false, 'message' => "Variant price for \"$vName\" is invalid."]);
            }
            if ($vWholesale !== null && $vWholesale !== '' && ! is_numeric($vWholesale)) {
                return response()->json(['status' => false, 'message' => "Variant wholesale for \"$vName\" is invalid."]);
            }
            if ($vMinPrice !== null && $vMinPrice !== '' && ! is_numeric($vMinPrice)) {
                return response()->json(['status' => false, 'message' => "Variant minimum price for \"$vName\" is invalid."]);
            }

            // ---- in-file cross checks ----
            if (isset($fileVariantCodes[$parentCode])) {
                return response()->json([
                    'status' => false,
                    'message' => "Parent code \"$parentCode\" conflicts with a variant_code in the same file.",
                ]);
            }
            if (isset($fileParentCodes[$vCode])) {
                return response()->json([
                    'status' => false,
                    'message' => "Variant code \"$vCode\" conflicts with a product_code in the same file.",
                ]);
            }
            $fileParentCodes[$parentCode] = true;

            if (isset($fileVariantCodes[$vCode])) {
                return response()->json(['status' => false, 'message' => "Duplicate variant code \"$vCode\" found in file."]);
            }
            $fileVariantCodes[$vCode] = true;

            // ---- global (DB) uniqueness ----
            if (isset($existingCodes[$parentCode])) {
                return response()->json(['status' => false, 'message' => "Parent code \"$parentCode\" already exists (product or variant)."]);
            }
            if (isset($existingCodes[$vCode])) {
                return response()->json(['status' => false, 'message' => "Variant code \"$vCode\" already exists (product or variant)."]);
            }

            // Group and keep parent consistency
            if (! isset($groups[$parentCode])) {
                $groups[$parentCode] = [
                    'parent' => [
                        'name' => $parentName,
                        'code' => $parentCode,
                        'category' => $category,
                        'sub_category' => $subCategoryName,
                        'unit' => $unitName,
                        'brand' => $brandName,
                        'stock_alert' => 0,
                        'note' => null,
                    ],
                    'variants' => [],
                ];
            } else {
                $p = $groups[$parentCode]['parent'];
                if ($p['name'] !== $parentName || $p['category'] !== $category || $p['unit'] !== $unitName || (string) $p['brand'] !== (string) $brandName) {
                    return response()->json([
                        'status' => false,
                        'message' => "Inconsistent parent data for code \"$parentCode\". Ensure product_name/category/unit/brand are identical for all its rows.",
                    ]);
                }
            }

            $groups[$parentCode]['variants'][] = [
                'variant_name' => $vName,
                'variant_code' => $vCode,
                'variant_cost' => (float) $vCost,
                'variant_price' => (float) $vPrice,
                'variant_wholesale' => is_numeric($vWholesale) ? (float) $vWholesale : 0,
                'variant_min_price' => is_numeric($vMinPrice) ? (float) $vMinPrice : 0,
                'variant_qty' => 0,
            ];
        }

        // ---- persist ----
        try {
            DB::transaction(function () use ($groups, $warehouses) {
                $pwRows = [];

                foreach ($groups as $parentCode => $bundle) {
                    $p = $bundle['parent'];

                    // Category (create if missing)
                    $category = Category::firstOrCreate(['name' => trim($p['category'])]);

                    // Sub-category (optional, create if missing)
                    $subCategoryId = null;
                    $subCatName = trim((string) ($p['sub_category'] ?? ''));
                    if ($subCatName !== '') {
                        $subCat = SubCategory::firstOrCreate(
                            ['category_id' => $category->id, 'name' => $subCatName],
                            ['status' => true]
                        );
                        $subCategoryId = $subCat->id;
                    }

                    // Unit (must exist)
                    $unit = Unit::where('ShortName', $p['unit'])->orWhere('name', $p['unit'])->first();
                    if (! $unit) {
                        throw new \RuntimeException("Unit \"{$p['unit']}\" for \"{$p['name']}\" does not exist.");
                    }

                    // Brand (optional)
                    $brandId = null;
                    if (trim((string) $p['brand']) !== '') {
                        $brand = Brand::firstOrCreate(['name' => trim((string) $p['brand'])]);
                        $brandId = $brand->id;
                    }

                    // Parent product (variant type)
                    $product = Product::create([
                        'type' => 'is_variant',
                        'is_variant' => 1,
                        'is_imei' => 0,
                        'not_selling' => 0,
                        'is_active' => 1,
                        'Type_barcode' => 'CODE128',
                        'image' => 'no-image.png',
                        'TaxNet' => 0,
                        'tax_method' => 1,
                        'price' => 0,
                        'cost' => 0,
                        'name' => $p['name'],
                        'code' => $p['code'],
                        'category_id' => $category->id,
                        'sub_category_id' => $subCategoryId,
                        'unit_id' => $unit->id,
                        'unit_sale_id' => $unit->id,
                        'unit_purchase_id' => $unit->id,
                        'brand_id' => $brandId,
                        'stock_alert' => 0,
                        'note' => null,
                    ]);

                    // Variants — forced image = 'no-image.png'
                    $variantRows = [];
                    $codesForFetch = [];
                    foreach ($bundle['variants'] as $v) {
                        $variantRows[] = [
                            'product_id' => $product->id,
                            'name' => $v['variant_name'], // sanitized
                            'code' => $v['variant_code'], // sanitized
                            'cost' => $v['variant_cost'],
                            'price' => $v['variant_price'],
                            // optional columns if present in schema
                            'wholesale' => Schema::hasColumn('product_variants', 'wholesale') ? ($v['variant_wholesale'] ?? 0) : null,
                            'min_price' => Schema::hasColumn('product_variants', 'min_price') ? ($v['variant_min_price'] ?? 0) : null,
                            'image' => 'no-image.png',
                        ];
                        $codesForFetch[] = $v['variant_code'];
                    }
                    ProductVariant::insert($variantRows);

                    // Map variant IDs
                    $created = ProductVariant::where('product_id', $product->id)
                        ->whereIn('code', $codesForFetch)
                        ->whereNull('deleted_at')
                        ->get(['id', 'code']);

                    $idByCode = [];
                    foreach ($created as $cv) {
                        $idByCode[$cv->code] = $cv->id;
                    }

                    // product_warehouse (forced qte=0)
                    foreach ($bundle['variants'] as $v) {
                        $vid = $idByCode[$v['variant_code']] ?? null;
                        if (! $vid) {
                            continue;
                        }
                        foreach ($warehouses as $wid) {
                            $pwRows[] = [
                                'product_id' => $product->id,
                                'warehouse_id' => $wid,
                                'product_variant_id' => $vid,
                                'manage_stock' => 1,
                                'qte' => 0,
                            ];
                        }
                    }
                }

                if (! empty($pwRows)) {
                    product_warehouse::insert($pwRows);
                }
            });

            return response()->json(['status' => true]);

        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while importing variants: '.$e->getMessage(),
            ]);
        }
    }

        /**
     * IMPORT: Update Only - Updates existing products by code
     * Expected CSV format: code,cost,retail_price
     * Only updates cost and retail_price (price field) for products matching the code
     */
    public function import_update_only(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_import', Product::class);
        ini_set('max_execution_time', 2000);

        // Validate file - check extension instead of MIME type for better CSV support
        $request->validate([
            'products' => [
                'required',
                'file',
                function ($attribute, $value, $fail) {
                    $extension = strtolower($value->getClientOriginalExtension());
                    $allowedExtensions = ['csv', 'xls', 'xlsx'];
                    if (!in_array($extension, $allowedExtensions)) {
                        $fail('The ' . $attribute . ' must be a file of type: csv, xls, xlsx.');
                    }
                },
            ],
        ]);

        // Read file - support both CSV and Excel
        $fileExtension = strtolower($request->file('products')->getClientOriginalExtension());
        
        if ($fileExtension === 'csv') {
            // Handle CSV file
            $file = fopen($request->file('products')->getRealPath(), 'r');
            $rows = [];
            $headers = null;
            
            // Normalize header function
            $normalizeHeader = function($header) {
                return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $header)));
            };
            
            while (($row = fgetcsv($file)) !== false) {
                if ($headers === null) {
                    // Normalize headers: lowercase, trim, replace spaces/special chars with underscore
                    $headers = array_map($normalizeHeader, $row);
                    continue;
                }
                
                if (count($row) !== count($headers)) {
                    continue; // Skip malformed rows
                }
                
                $rows[] = array_combine($headers, array_map('trim', $row));
            }
            fclose($file);
        } else {
            // Handle Excel file
            $rows = Excel::toArray(new ProductImport, $request->file('products'))[0] ?? [];
        }

        // Drop rows that are entirely empty
        $rows = array_values(array_filter($rows, function ($row) {
            if (! is_array($row)) {
                return false;
            }
            foreach ($row as $cell) {
                if ($cell !== null && trim((string) $cell) !== '') {
                    return true;
                }
            }
            return false;
        }));

        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.']);
        }

        $updated = 0;
        $notFound = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            // Normalize keys (handle case-insensitive and variations)
            $normalizedRow = [];
            foreach ($row as $key => $value) {
                $normalizedKey = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $key)));
                $normalizedRow[$normalizedKey] = $value;
            }

            // Extract values - support multiple possible column names
            $code = trim($normalizedRow['code'] ?? '');
            $cost = $normalizedRow['cost'] ?? null;
            $retailPrice = $normalizedRow['retail_price'] ?? ($normalizedRow['price'] ?? null);

            // Validation
            if (empty($code)) {
                $errors[] = "Row " . ($index + 2) . ": Missing product code.";
                continue;
            }

            if ($cost === null || $cost === '' || !is_numeric($cost)) {
                $errors[] = "Row " . ($index + 2) . " (code: $code): Invalid or missing cost.";
                continue;
            }

            if ($retailPrice === null || $retailPrice === '' || !is_numeric($retailPrice)) {
                $errors[] = "Row " . ($index + 2) . " (code: $code): Invalid or missing retail_price.";
                continue;
            }

            // Find product by code (only non-deleted products)
            $product = Product::where('code', $code)
                ->whereNull('deleted_at')
                ->first();

            if (!$product) {
                $notFound[] = $code;
                continue;
            }

            // Update only cost and price (retail_price maps to price field)
            try {
                $product->cost = (float) $cost;
                $product->price = (float) $retailPrice;
                $product->save();
                $updated++;
            } catch (\Exception $e) {
                $errors[] = "Row " . ($index + 2) . " (code: $code): Failed to update - " . $e->getMessage();
            }
        }

        // Build response message
        $messages = [];
        if ($updated > 0) {
            $messages[] = "Successfully updated $updated product(s).";
        }
        if (count($notFound) > 0) {
            $messages[] = count($notFound) . " product code(s) not found: " . implode(', ', array_slice($notFound, 0, 10)) . (count($notFound) > 10 ? '...' : '');
        }
        if (count($errors) > 0) {
            $messages[] = count($errors) . " error(s) occurred. " . implode(' ', array_slice($errors, 0, 5)) . (count($errors) > 5 ? '...' : '');
        }

        if ($updated === 0 && count($notFound) === 0 && count($errors) === 0) {
            return response()->json([
                'status' => false,
                'message' => 'No products were updated. Please check your file format.',
            ]);
        }

        return response()->json([
            'status' => $updated > 0,
            'message' => implode(' ', $messages),
            'updated' => $updated,
            'not_found' => count($notFound),
            'errors' => count($errors),
        ]);
    }
}
