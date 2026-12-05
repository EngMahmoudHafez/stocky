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
use App\Http\Controllers\AdjustmentController;
use App\Http\Controllers\BaseController;

/**
 * Opening-stock import: meta, single and variant sheets, and applying the quantities.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class OpeningStockController extends BaseController
{
    // GET /opening-stock/import/meta
    public function opening_stock_meta(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'opening_stock_import', Product::class);

        // warehouses for user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json(['warehouses' => $warehouses]);
    }

    // POST /opening-stock/import/single
    public function opening_stock_import_single(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'opening_stock_import', Product::class);

        $v = Validator::make($request->all(), [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'products' => 'required|mimes:xls,xlsx',
        ]);

        if ($v->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $v->errors()->all(),
            ], 422);
        }

        WarehouseAccess::authorize($request->user('api'), $request->warehouse_id);

        $rows = Excel::toArray(new OpeningStockRowsImport, $request->file('products'))[0] ?? [];
        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.', 'errors' => ['The imported file is empty.']]);
        }

        // Normalize keys expected: product_code, qty
        $errors = [];
        $clean = [];
        $seenCodes = [];

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2; // heading row = 1
            $code = trim((string) ($row['product_code'] ?? ''));
            $qty = $row['qty'] ?? null;

            if ($code === '') {
                $errors[] = "Row {$rowNum}: product_code is required.";
            }
            if ($qty === null || ! is_numeric($qty)) {
                $errors[] = "Row {$rowNum}: qty must be a number.";
            } elseif ((float) $qty < 0) {
                $errors[] = __('inventory.opening_negative', ['row' => $rowNum]);
            }

            if ($code !== '') {
                if (isset($seenCodes[$code])) {
                    $errors[] = "Row {$rowNum}: duplicate product_code '{$code}' in file.";
                } else {
                    $seenCodes[$code] = true;
                }
            }

            $clean[] = ['row' => $rowNum, 'code' => $code, 'qty' => (float) $qty];
        }

        // Validate existence of products
        $codes = array_values(array_unique(array_column($clean, 'code')));
        $existing = Product::whereNull('deleted_at')->whereIn('code', $codes)->pluck('id', 'code')->toArray();
        $variantProducts = Product::whereNull('deleted_at')->whereIn('code', $codes)->where('type', 'is_variant')->pluck('code')->all();
        foreach ($clean as $c) {
            if (in_array($c['code'], $variantProducts, true)) {
                $errors[] = "Row {$c['row']}: '{$c['code']}' has colours/sizes, use the variants import.";
            }
        }
        foreach ($codes as $code) {
            if ($code !== '' && ! isset($existing[$code])) {
                // Provide detailed, row-by-row errors:
                foreach ($clean as $c) {
                    if ($c['code'] === $code) {
                        $errors[] = "Row {$c['row']}: product_code '{$code}' does not exist.";
                    }
                }
            }
        }

        if (! empty($errors)) {
            return response()->json(['status' => false, 'message' => 'Validation failed', 'errors' => $errors]);
        }

        DB::transaction(function () use ($clean, $existing, $request) {
            $items = array_map(fn ($c) => [$existing[$c['code']], null, (float) $c['qty']], $clean);
            $this->applyOpeningStock((int) $request->warehouse_id, $items, __('inventory.opening_note'));
        });

        return response()->json(['status' => true]);
    }

    // POST /opening-stock/import/variants
    public function opening_stock_import_variants(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'opening_stock_import', Product::class);

        $v = Validator::make($request->all(), [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'products' => 'required|mimes:xls,xlsx',
        ]);

        if ($v->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $v->errors()->all(),
            ], 422);
        }

        WarehouseAccess::authorize($request->user('api'), $request->warehouse_id);

        $rows = Excel::toArray(new OpeningStockRowsImport, $request->file('products'))[0] ?? [];
        if (empty($rows)) {
            return response()->json(['status' => false, 'message' => 'The imported file is empty.', 'errors' => ['The imported file is empty.']]);
        }

        // Expected keys: product_code, variant_code, qty
        $errors = [];
        $clean = [];
        $seenVariants = [];

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2;
            $pcode = trim((string) ($row['product_code'] ?? ''));
            $vcode = trim((string) ($row['variant_code'] ?? ''));
            $qty = $row['qty'] ?? null;

            if ($pcode === '') {
                $errors[] = "Row {$rowNum}: product_code is required.";
            }
            if ($vcode === '') {
                $errors[] = "Row {$rowNum}: variant_code is required.";
            }
            if ($qty === null || ! is_numeric($qty)) {
                $errors[] = "Row {$rowNum}: qty must be a number.";
            } elseif ((float) $qty < 0) {
                $errors[] = __('inventory.opening_negative', ['row' => $rowNum]);
            }
            if ($vcode !== '' && isset($seenVariants[$vcode])) {
                $errors[] = "Row {$rowNum}: duplicate variant_code '{$vcode}' in file.";
            }
            $seenVariants[$vcode] = true;

            $clean[] = ['row' => $rowNum, 'pcode' => $pcode, 'vcode' => $vcode, 'qty' => (float) $qty];
        }

        // Validate existence + relationships
        $productCodes = array_values(array_unique(array_column($clean, 'pcode')));
        $products = Product::whereNull('deleted_at')->whereIn('code', $productCodes)->pluck('id', 'code')->toArray();

        // variant lookup
        $variantCodes = array_values(array_unique(array_column($clean, 'vcode')));
        $variants = ProductVariant::whereNull('deleted_at')
            ->whereIn('code', $variantCodes)
            ->get(['id', 'product_id', 'code'])
            ->keyBy('code');

        foreach ($clean as $c) {
            if ($c['pcode'] !== '' && ! isset($products[$c['pcode']])) {
                $errors[] = "Row {$c['row']}: product_code '{$c['pcode']}' does not exist.";

                continue;
            }
            if ($c['vcode'] !== '' && ! $variants->has($c['vcode'])) {
                $errors[] = "Row {$c['row']}: variant_code '{$c['vcode']}' does not exist.";

                continue;
            }
            // match product-variant
            if ($c['pcode'] !== '' && $c['vcode'] !== '' && $variants->has($c['vcode'])) {
                $pid = $products[$c['pcode']];
                $vProd = $variants->get($c['vcode'])->product_id;
                if ((int) $pid !== (int) $vProd) {
                    $errors[] = "Row {$c['row']}: variant_code '{$c['vcode']}' does not belong to product_code '{$c['pcode']}'.";
                }
            }
        }

        if (! empty($errors)) {
            return response()->json(['status' => false, 'message' => 'Validation failed', 'errors' => $errors]);
        }

        DB::transaction(function () use ($clean, $products, $variants, $request) {
            $items = array_map(fn ($c) => [$products[$c['pcode']], $variants->get($c['vcode'])->id, (float) $c['qty']], $clean);
            $this->applyOpeningStock((int) $request->warehouse_id, $items, __('inventory.opening_note'));
        });

        return response()->json(['status' => true]);
    }

    /**
     * Opening stock import SETS the balance: the quantity in the file becomes
     * the warehouse's stock of that item, so importing the same file twice
     * changes nothing (it used to ADD every time, doubling the stock). The
     * auto adjustment records only the change (add or sub) and the stock moves
     * through StockService, so adjustment history, ledger and balance agree.
     *
     * @param  array<int, array{0:int,1:?int,2:float}>  $items  [product_id, variant_id, quantity]
     */
    private function applyOpeningStock(int $warehouseId, array $items, string $note): void
    {
        $changes = [];
        foreach ($items as [$productId, $variantId, $qty]) {
            $current = (float) DB::table('product_warehouse')
                ->where('warehouse_id', $warehouseId)->where('product_id', $productId)
                ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
                ->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->value('qte');
            $delta = round($qty - $current, 4);
            if (abs($delta) >= 1e-9) {
                $changes[] = [$productId, $variantId, $delta];
            }
        }
        if (! $changes) {
            return;
        }

        $adjustment = Adjustment::create([
            'date' => now()->toDateString(),
            'time' => now()->toTimeString(),
            'Ref' => app(AdjustmentController::class)->getNumberOrder(),
            'warehouse_id' => $warehouseId,
            'items' => count($changes),
            'notes' => $note,
            'user_id' => Auth::id(),
        ]);

        $stock = new StockBatch('adjustment', $adjustment->id);
        foreach ($changes as [$productId, $variantId, $delta]) {
            AdjustmentDetail::create([
                'adjustment_id' => $adjustment->id,
                'product_id' => $productId,
                'product_variant_id' => $variantId,
                'quantity' => abs($delta),
                'type' => $delta > 0 ? 'add' : 'sub',
            ]);
            $stock->add($warehouseId, $productId, $variantId, $delta);
        }
        $stock->apply(['reason' => 'opening_stock']);
    }
}
