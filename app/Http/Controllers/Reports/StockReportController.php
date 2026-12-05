<?php

namespace App\Http\Controllers\Reports;

use Illuminate\Support\Facades\Schema;
use App\Models\Account;
use App\Models\Adjustment;
use App\Models\AdjustmentDetail;
use App\Models\Attendance;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PaymentMethod;
use App\Models\PaymentOpeningBalance;
use App\Models\PaymentPurchase;
use App\Models\PaymentPurchaseReturns;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductWarehouseLocation;
use App\Models\WarehouseLocation;
use App\Models\ProductVariant;
use App\Models\Provider;
use App\Models\ProviderPaymentOpeningBalance;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnDetails;
use App\Models\Quotation;
use App\Models\QuotationDetail;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\ServiceJobPayment;
use App\Models\Setting;
use App\Models\Transfer;
use App\Models\TransferDetail;
use App\Models\Unit;
use App\Models\User;
use App\Models\ProductBatch;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Models\Staff;
use App\Http\Controllers\Reports\Concerns\SortsReportRows;
use App\Traits\CalculatesCogsAndAverageCost;
use App\utils\helpers;
use ArPHP\I18N\Arabic;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\BaseController;

/**
 * Stock and inventory reports: stock report, negative stock, inventory valuation,
 * zero-sales and dead stock, stock aging, stock transfers / adjustments, expiry.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class StockReportController extends BaseController
{
    // ----------------- stock Report -----------------------\\

    public function stock_Report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'stock_report', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];

        // `quantity` is summed per product (with a unit suffix), so it is not a
        // real `products` column. Order the SQL query by a real column and sort
        // computed columns on the built rows below.
        $sqlOrder = in_array($order, ['id', 'code', 'name', 'price', 'cost'], true) ? $order : 'id';

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
            $warehouses_id = Warehouse::where('deleted_at', '=', null)->pluck('id')->toArray();
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $products_data = Product::with('unit', 'category', 'brand')
            ->where('deleted_at', '=', null)
        // ->where('type', '!=', 'is_service')
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('products.name', 'LIKE', "%{$request->search}%")
                        ->orWhere('products.code', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('category', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $products_data->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        // ---- Whole-set stock health (summary strip + charts) -------------
        // Per-product stock summed over the allowed warehouses (same rule as
        // the row loop below); services excluded from health states.
        $stockAgg = DB::table('product_warehouse')
            ->selectRaw('product_id, SUM(qte) as qty')
            ->whereNull('deleted_at')
            ->whereIn('warehouse_id', $warehouses_id)
            ->when($request->filled('warehouse_id'), function ($q) use ($request) {
                $q->where('warehouse_id', $request->warehouse_id);
            })
            ->groupBy('product_id');

        $healthBase = function () use ($stockAgg, $request) {
            return DB::table('products')
                ->leftJoinSub($stockAgg, 'pw', 'pw.product_id', '=', 'products.id')
                ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
                ->whereNull('products.deleted_at')
                ->where('products.type', '!=', 'is_service')
                ->when($request->filled('search'), function ($q) use ($request) {
                    $s = $request->search;
                    $q->where(function ($qq) use ($s) {
                        $qq->where('products.name', 'LIKE', "%{$s}%")
                            ->orWhere('products.code', 'LIKE', "%{$s}%")
                            ->orWhere('categories.name', 'LIKE', "%{$s}%");
                    });
                });
        };

        // Health states: negative < 0, out = 0, low = under the product's own
        // stock_alert threshold, healthy = the rest.
        $summaryRow = $healthBase()->selectRaw("
            COUNT(*) as products,
            ROUND(COALESCE(SUM(pw.qty), 0), 2) as units,
            SUM(CASE WHEN COALESCE(pw.qty, 0) < 0 THEN 1 ELSE 0 END) as negative,
            SUM(CASE WHEN COALESCE(pw.qty, 0) = 0 THEN 1 ELSE 0 END) as out_of_stock,
            SUM(CASE WHEN COALESCE(pw.qty, 0) > 0 AND COALESCE(products.stock_alert, 0) > 0 AND COALESCE(pw.qty, 0) <= products.stock_alert THEN 1 ELSE 0 END) as low,
            SUM(CASE WHEN COALESCE(pw.qty, 0) > 0 AND (COALESCE(products.stock_alert, 0) = 0 OR COALESCE(pw.qty, 0) > products.stock_alert) THEN 1 ELSE 0 END) as healthy
        ")->first();
        $summary = [
            'products' => (int) ($summaryRow->products ?? 0),
            'units' => (float) ($summaryRow->units ?? 0),
            'healthy' => (int) ($summaryRow->healthy ?? 0),
            'low' => (int) ($summaryRow->low ?? 0),
            'out_of_stock' => (int) ($summaryRow->out_of_stock ?? 0),
            'negative' => (int) ($summaryRow->negative ?? 0),
        ];

        // Units per category (positive only — feeds the treemap).
        $category_units = $healthBase()
            ->selectRaw("COALESCE(categories.name, '---') as name, ROUND(SUM(COALESCE(pw.qty, 0)), 2) as value")
            ->groupBy('categories.id', 'categories.name')
            ->havingRaw('SUM(COALESCE(pw.qty, 0)) > 0')
            ->orderByDesc('value')
            ->get();

        // Watchlist: the most urgent products (negative, out, or under alert).
        $low_stock = $healthBase()
            ->whereRaw('(COALESCE(pw.qty, 0) <= 0 OR (COALESCE(products.stock_alert, 0) > 0 AND COALESCE(pw.qty, 0) <= products.stock_alert))')
            ->selectRaw('products.id, products.name, products.code, ROUND(COALESCE(pw.qty, 0), 2) as qty, COALESCE(products.stock_alert, 0) as stock_alert')
            ->orderByRaw('COALESCE(pw.qty, 0) asc')
            ->limit(8)
            ->get();
        // -------------------------------------------------------------------

        $products = $products_data->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'asc')
            ->get();

        foreach ($products as $product) {

            if ($product->type != 'is_service') {

                $item['id'] = $product->id;
                $item['code'] = $product->code;
                $item['name'] = $product->name;
                $item['category'] = $product['category']->name;

                $current_stock = product_warehouse::where('product_id', $product->id)
                    ->where('deleted_at', '=', null)
                    ->whereIn('warehouse_id', $warehouses_id)
                    ->where(function ($query) use ($request) {
                        return $query->when($request->filled('warehouse_id'), function ($query) use ($request) {
                            return $query->where('warehouse_id', $request->warehouse_id);
                        });
                    })
                    ->sum('qte');

                $item['quantity'] = $current_stock.' '.$product['unit']->ShortName;

                $data[] = $item;

            } else {

                $item['id'] = $product->id;
                $item['code'] = $product->code;
                $item['name'] = $product->name;
                $item['category'] = $product['category']->name;
                $item['quantity'] = 0;

                $data[] = $item;
            }

        }

        // Sort the built page by the computed `quantity` column when requested;
        // the value carries a unit suffix, so (float) reads the leading number.
        if (!in_array($order, ['id', 'code', 'name', 'price', 'cost'], true)) {
            $asc = strtolower((string) $dir) !== 'desc';
            usort($data, function ($a, $b) use ($order, $asc) {
                $av = (float) str_replace(',', '', (string) ($a[$order] ?? 0));
                $bv = (float) str_replace(',', '', (string) ($b[$order] ?? 0));
                return $asc ? $av <=> $bv : $bv <=> $av;
            });
        }

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'summary' => $summary,
            'category_units' => $category_units,
            'low_stock' => $low_stock,
            'warehouses' => $warehouses,
        ]);

    }

    // ----------------- Negative Stock Report -----------------------\\

    public function negative_stock_report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'negative_stock_report', Product::class);

        $perPage = $request->limit ?? 10;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;

        // Warehouses visible to user
        $user = $request->user('api');
        if ($user->is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
            $warehouseIds = $warehouses->pluck('id')->all();
        } else {
            $warehouseIds = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->all();
            $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $warehouseIds)->get(['id', 'name']);
        }
        $warehouseId = (int) ($request->warehouse_id ?: 0);

        $rowsQuery = product_warehouse::query()
            ->join('products', 'products.id', '=', 'product_warehouse.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'product_warehouse.product_variant_id')
            ->join('warehouses', 'warehouses.id', '=', 'product_warehouse.warehouse_id')
            ->whereNull('product_warehouse.deleted_at')
            ->where('product_warehouse.qte', '<', 0)
            ->when($warehouseId, fn ($q) => $q->where('product_warehouse.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('product_warehouse.warehouse_id', $warehouseIds))
            ->where(function ($q) use ($request) {
                if ($request->filled('search')) {
                    $s = '%'.$request->search.'%';
                    $q->where('products.name', 'LIKE', $s)
                        ->orWhere('products.code', 'LIKE', $s)
                        ->orWhere('warehouses.name', 'LIKE', $s)
                        ->orWhere('product_variants.name', 'LIKE', $s);
                }
            })
            ->select([
                'product_warehouse.id',
                'products.id as product_id',
                'products.code as product_code',
                'products.name as product_name',
                'product_variants.name as variant_name',
                'warehouses.name as warehouse_name',
                'product_warehouse.qte as quantity',
            ]);

        $totalRows = (clone $rowsQuery)->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        // ---- Whole-set aggregates (alert banner + charts) ----------------
        // Base query builder (joins + wheres, select/order reset); shortage is
        // valued at variant cost when the line is a variant, else product cost.
        $aggBase = function () use ($rowsQuery) {
            $q = (clone $rowsQuery)->getQuery();
            $q->columns = null;
            $q->orders = null;
            return $q;
        };
        $costExpr = 'COALESCE(product_variants.cost, products.cost)';

        $totals = $aggBase()->selectRaw("
            COUNT(*) as `lines`,
            ROUND(-SUM(product_warehouse.qte), 2) as units_short,
            ROUND(-SUM(product_warehouse.qte * {$costExpr}), 2) as shortage_value,
            COUNT(DISTINCT product_warehouse.product_id) as products,
            COUNT(DISTINCT product_warehouse.warehouse_id) as warehouses_affected
        ")->first();
        $summary = [
            'lines' => (int) ($totals->lines ?? 0),
            'units_short' => (float) ($totals->units_short ?? 0),
            'shortage_value' => (float) ($totals->shortage_value ?? 0),
            'products' => (int) ($totals->products ?? 0),
            'warehouses_affected' => (int) ($totals->warehouses_affected ?? 0),
        ];

        $worst_products = $aggBase()
            ->selectRaw('products.name as product_name, product_variants.name as variant_name, ROUND(-SUM(product_warehouse.qte), 2) as units_short')
            ->groupBy('product_warehouse.product_id', 'product_warehouse.product_variant_id', 'products.name', 'product_variants.name')
            ->orderByDesc('units_short')
            ->limit(8)
            ->get()
            ->map(function ($r) {
                return [
                    'name' => $r->variant_name ? ('['.$r->variant_name.'] '.$r->product_name) : $r->product_name,
                    'units_short' => (float) $r->units_short,
                ];
            })
            ->values();

        $by_warehouse = $aggBase()
            ->selectRaw('warehouses.name as name, COUNT(*) as `lines`, ROUND(-SUM(product_warehouse.qte), 2) as units_short')
            ->groupBy('product_warehouse.warehouse_id', 'warehouses.name')
            ->orderByDesc('units_short')
            ->get();
        // -------------------------------------------------------------------

        $rows = $rowsQuery->orderBy('product_warehouse.qte', 'asc')
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        $data = [];
        foreach ($rows as $r) {
            $name = $r->variant_name ? ('['.$r->variant_name.'] '.$r->product_name) : $r->product_name;
            $data[] = [
                'id' => $r->id,
                'product_id' => $r->product_id,
                'code' => $r->product_code,
                'name' => $name,
                'warehouse_name' => $r->warehouse_name,
                'quantity' => (float) $r->quantity,
            ];
        }

        return response()->json([
            'totalRows' => $totalRows,
            'rows' => $data,
            'summary' => $summary,
            'worst_products' => $worst_products,
            'by_warehouse' => $by_warehouse,
            'warehouses' => $warehouses,
        ]);
    }

    // ----------------- inventory_valuation_summary -----------------------\\

    public function inventory_valuation_summary(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'inventory_valuation', Product::class);

        // pagination
        $perPage = (int) ($request->limit ?? 10);
        $pageStart = (int) ($request->get('page', 1));
        $offSet = ($pageStart * max($perPage, 1)) - max($perPage, 1);
        $order = $request->get('SortField', 'id');
        $dir = $request->get('SortType', 'desc');

        // stock_hand / cost / inventory_value are computed in PHP below, so they
        // are not real `products` columns. Keep the SQL query on a real column
        // and sort the built rows afterwards for computed fields.
        $sqlOrder = in_array($order, ['id', 'code', 'name', 'price', 'cost'], true) ? $order : 'id';

        // warehouses

         // get warehouses assigned to user
         $user_auth = auth()->user();
         if ($user_auth->is_all_warehouses) {
             $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
         } else {
             $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
             $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
         }

        $allWarehouseIds = $warehouses->pluck('id')->toArray();
        $warehouse_id = (int) ($request->warehouse_id ?? 0);
        $selectedWarehouseIds = $warehouse_id !== 0 ? [$warehouse_id] : $allWarehouseIds;

        // base query + search
        $productsQuery = Product::with('unit')
            ->whereNull('deleted_at')
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->search;
                $q->where(function ($qq) use ($s) {
                    $qq->where('products.name', 'LIKE', "%{$s}%")
                        ->orWhere('products.code', 'LIKE', "%{$s}%");
                });
            });

        $totalRows = (clone $productsQuery)->count();
        if ($perPage === -1) {
            $perPage = $totalRows;
        }

        // ---- Whole-set aggregates (summary cards + charts) --------------
        // Same valuation rule as the row loop below: variant rows use the
        // variant cost, plain rows the product cost; services excluded.
        $applySearch = function ($q) use ($request) {
            if ($request->filled('search')) {
                $s = $request->search;
                $q->where(function ($qq) use ($s) {
                    $qq->where('products.name', 'LIKE', "%{$s}%")
                        ->orWhere('products.code', 'LIKE', "%{$s}%");
                });
            }
        };
        $valuationBase = function () use ($selectedWarehouseIds, $applySearch) {
            $q = DB::table('product_warehouse')
                ->join('products', 'product_warehouse.product_id', '=', 'products.id')
                ->leftJoin('product_variants', 'product_warehouse.product_variant_id', '=', 'product_variants.id')
                ->whereNull('product_warehouse.deleted_at')
                ->whereNull('products.deleted_at')
                ->where('products.type', '!=', 'is_service')
                ->where(function ($qq) {
                    $qq->whereNull('product_warehouse.product_variant_id')
                        ->orWhereNull('product_variants.deleted_at');
                })
                ->whereIn('product_warehouse.warehouse_id', $selectedWarehouseIds);
            $applySearch($q);
            return $q;
        };
        $costExpr = 'COALESCE(product_variants.cost, products.cost)';

        $totalsRow = $valuationBase()
            ->selectRaw("ROUND(SUM(product_warehouse.qte), 2) as units, ROUND(SUM(product_warehouse.qte * {$costExpr}), 2) as asset_value")
            ->first();

        $inStock = $valuationBase()
            ->groupBy('product_warehouse.product_id')
            ->havingRaw('SUM(product_warehouse.qte) > 0')
            ->pluck('product_warehouse.product_id')
            ->count();

        $summary = [
            'asset_value' => (float) ($totalsRow->asset_value ?? 0),
            'units' => (float) ($totalsRow->units ?? 0),
            'products' => $totalRows,
            'in_stock' => $inStock,
        ];

        $topRows = $valuationBase()
            ->groupBy('product_warehouse.product_id', 'products.name')
            ->selectRaw("products.name as name, ROUND(SUM(product_warehouse.qte * {$costExpr}), 2) as value")
            ->orderByDesc('value')
            ->limit(7)
            ->get()
            ->filter(fn ($r) => $r->value > 0)
            ->values();
        $top_products = $topRows->map(fn ($r) => ['name' => $r->name, 'value' => (float) $r->value])->all();
        $otherValue = round($summary['asset_value'] - $topRows->sum('value'), 2);
        if ($otherValue > 0) {
            $top_products[] = ['name' => 'Other', 'value' => $otherValue];
        }

        $warehouse_values = $valuationBase()
            ->join('warehouses', 'product_warehouse.warehouse_id', '=', 'warehouses.id')
            ->groupBy('warehouses.id', 'warehouses.name')
            ->selectRaw("warehouses.name as name, ROUND(SUM(product_warehouse.qte * {$costExpr}), 2) as value")
            ->orderByDesc('value')
            ->get();
        // ------------------------------------------------------------------

        $products = $productsQuery
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        // prefetch variants for page products
        $productIds = $products->pluck('id')->all();
        $variantsByProduct = ProductVariant::whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('product_id');

        // one grouped query for stock across selected warehouses
        $stockRows = product_warehouse::select(
            'product_id',
            'product_variant_id',
            DB::raw('SUM(qte) as qty')
        )
            ->whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->when(! empty($selectedWarehouseIds), function ($q) use ($selectedWarehouseIds) {
                $q->whereIn('warehouse_id', $selectedWarehouseIds);
            })
            ->groupBy('product_id', 'product_variant_id')
            ->get();

        // build lookups: $stockMap[product_id][variant_id or 0] = qty
        $stockMap = [];
        foreach ($stockRows as $r) {
            $pid = (int) $r->product_id;
            $vid = (int) ($r->product_variant_id ?? 0);
            $stockMap[$pid][$vid] = (float) $r->qty;
        }

        $data = [];

        foreach ($products as $product) {
            $item = [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name, // plain text (escaped on client)
                'unit_name' => optional($product->unit)->ShortName ?: '',
            ];

            // default values (newline-delimited strings, no HTML)
            $item['variant_name'] = '---';
            $item['stock_hand'] = '0.00';
            $item['cost'] = '0.00';
            $item['inventory_value'] = '0.00';

            if ($product->type === 'is_variant') {
                $variants = $variantsByProduct->get($product->id, collect());

                $names = [];
                $stocks = [];
                $costs = [];
                $values = [];

                foreach ($variants as $variant) {
                    $vid = (int) $variant->id;
                    $qty = (float) ($stockMap[$product->id][$vid] ?? 0.0);
                    $cost = (float) $variant->cost;               // ✅ default cost from variant
                    $value = $qty * $cost;

                    $names[] = $variant->name.' ('.$item['unit_name'].')';
                    $stocks[] = number_format($qty, helpers::price_decimals(), '.', '');   // no thousands sep
                    $costs[] = number_format($cost, helpers::price_decimals(), '.', '');
                    $values[] = number_format($value, helpers::price_decimals(), '.', '');
                }

                if (! empty($names)) {
                    $item['variant_name'] = implode("\n", $names);
                    $item['stock_hand'] = implode("\n", $stocks);
                    $item['cost'] = implode("\n", $costs);
                    $item['inventory_value'] = implode("\n", $values);
                }
            } else {
                // non-variant product (Single/Combo/Service)
                $qty = (float) ($stockMap[$product->id][0] ?? 0.0);
                $cost = (float) $product->cost;                   // ✅ default cost from product
                $value = $product->type === 'is_service' ? 0.0 : ($qty * $cost);

                $item['variant_name'] = '---';
                $item['stock_hand'] = $product->type !== 'is_service'
                    ? number_format($qty, helpers::price_decimals(), '.', '')
                    : '0.00';

                $item['cost'] = $product->type !== 'is_service'
                    ? number_format($cost, helpers::price_decimals(), '.', '')
                    : '0.00';

                $item['inventory_value'] = $product->type !== 'is_service'
                    ? number_format($value, helpers::price_decimals(), '.', '')
                    : '0.00';
            }

            $data[] = $item;
        }

        // Sort the built page by a computed column (stock_hand / inventory_value)
        // when the requested field is not a real `products` column. Values may be
        // newline-joined for variant products; (float) reads the leading number.
        if (!in_array($order, ['id', 'code', 'name', 'price', 'cost'], true)) {
            $asc = strtolower($dir) === 'asc';
            usort($data, function ($a, $b) use ($order, $asc) {
                $av = (float) str_replace(',', '', (string) ($a[$order] ?? 0));
                $bv = (float) str_replace(',', '', (string) ($b[$order] ?? 0));
                return $asc ? $av <=> $bv : $bv <=> $av;
            });
        }

        return response()->json([
            'reports' => $data,
            'totalRows' => $totalRows,
            'summary' => $summary,
            'top_products' => $top_products,
            'warehouse_values' => $warehouse_values,
            'warehouses' => $warehouses,
        ]);
    }

    // ----------------- stock_inventory_valuation -----------------------\\

    public function stock_inventory_valuation(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Inventory_Valuation', Product::class);

        // pagination
        $perPage = (int) ($request->limit ?? 10);
        $pageStart = (int) ($request->get('page', 1));
        $offSet = ($pageStart * max($perPage, 1)) - max($perPage, 1);
        $order = $request->get('SortField', 'id');
        $dir = $request->get('SortType', 'desc');

        // The report rows are assembled in PHP (per product/variant/warehouse)
        // with computed columns like stock_value_cost, so the requested sort
        // field is usually NOT a real `products` column. Keep the SQL query on a
        // real column and sort the built rows afterwards.
        $productColumnMap = ['sku' => 'code', 'product_name' => 'name'];
        $sqlOrder = $productColumnMap[$order]
            ?? (in_array($order, ['id', 'code', 'name', 'price', 'cost'], true) ? $order : 'id');

        // warehouses
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
            $allWarehouseIds = $warehouses->pluck('id')->toArray();
        } else {
            $allWarehouseIds = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $allWarehouseIds)->get(['id', 'name']);
        }

        $warehouse_id = (int) ($request->warehouse_id ?? 0);
        $selectedWarehouseIds = $warehouse_id !== 0 ? [$warehouse_id] : $allWarehouseIds;

        // base query + search
        $productsQuery = Product::with('unit', 'category')
            ->whereNull('deleted_at')
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->search;
                $q->where(function ($qq) use ($s) {
                    $qq->where('products.name', 'LIKE', "%{$s}%")
                        ->orWhere('products.code', 'LIKE', "%{$s}%");
                });
            });

        $totalRows = (clone $productsQuery)->count();
        if ($perPage === -1) {
            $perPage = $totalRows;
        }

        $products = $productsQuery
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        // prefetch variants
        $productIds = $products->pluck('id')->all();
        $variantsByProduct = ProductVariant::whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('product_id');

        // Get stock data per warehouse
        $stockRows = product_warehouse::select(
            'product_id',
            'product_variant_id',
            'warehouse_id',
            DB::raw('SUM(qte) as qty')
        )
            ->whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->whereIn('warehouse_id', $selectedWarehouseIds)
            ->groupBy('product_id', 'product_variant_id', 'warehouse_id')
            ->get();

        // Date range filter — normalize to Y-m-d and default to last 30 days if missing
        $today = Carbon::today();
        $dateFromStr = $request->filled('date_from')
            ? Carbon::parse($request->date_from)->toDateString()
            : $today->copy()->subDays(29)->toDateString();
        $dateToStr = $request->filled('date_to')
            ? Carbon::parse($request->date_to)->toDateString()
            : $today->toDateString();
        if ($dateFromStr > $dateToStr) {
            $dateFromStr = $dateToStr;
        }
        $dateFrom = Carbon::parse($dateFromStr)->startOfDay();
        $dateTo = Carbon::parse($dateToStr)->endOfDay();

        // Get totals for sold, transferred, adjusted per warehouse
        $soldQuery = SaleDetail::select(
            'sale_details.product_id',
            'sale_details.product_variant_id',
            'sales.warehouse_id',
            DB::raw('SUM(sale_details.quantity) as total')
        )
            ->join('sales', 'sales.id', '=', 'sale_details.sale_id')
            ->whereIn('sale_details.product_id', $productIds)
            ->whereIn('sales.warehouse_id', $selectedWarehouseIds)
            ->whereNull('sales.deleted_at');

        if ($dateFrom && $dateTo) {
            $soldQuery->whereBetween('sales.date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        }

        $soldTotals = $soldQuery
            ->groupBy('sale_details.product_id', 'sale_details.product_variant_id', 'sales.warehouse_id')
            ->get()
            ->keyBy(function($item) {
                return $item->product_id . '_' . ($item->product_variant_id ?? 0) . '_' . $item->warehouse_id;
            });

        // Get most common sale_unit_id per product/variant/warehouse
        $soldUnitsQuery = SaleDetail::select(
            'sale_details.product_id',
            'sale_details.product_variant_id',
            'sales.warehouse_id',
            'sale_details.sale_unit_id',
            DB::raw('COUNT(*) as count')
        )
            ->join('sales', 'sales.id', '=', 'sale_details.sale_id')
            ->whereIn('sale_details.product_id', $productIds)
            ->whereIn('sales.warehouse_id', $selectedWarehouseIds)
            ->whereNotNull('sale_details.sale_unit_id')
            ->whereNull('sales.deleted_at');

        if ($dateFrom && $dateTo) {
            $soldUnitsQuery->whereBetween('sales.date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        }

        $soldUnits = $soldUnitsQuery
            ->groupBy('sale_details.product_id', 'sale_details.product_variant_id', 'sales.warehouse_id', 'sale_details.sale_unit_id')
            ->get()
            ->groupBy(function($item) {
                return $item->product_id . '_' . ($item->product_variant_id ?? 0) . '_' . $item->warehouse_id;
            })
            ->map(function($group) {
                return $group->sortByDesc('count')->first()->sale_unit_id;
            });

        $transferredQuery = TransferDetail::select(
            'transfer_details.product_id',
            'transfer_details.product_variant_id',
            'transfers.from_warehouse_id as warehouse_id',
            DB::raw('SUM(transfer_details.quantity) as total')
        )
            ->join('transfers', 'transfers.id', '=', 'transfer_details.transfer_id')
            ->whereIn('transfer_details.product_id', $productIds)
            ->whereIn('transfers.from_warehouse_id', $selectedWarehouseIds)
            ->whereNull('transfers.deleted_at');

        if ($dateFrom && $dateTo) {
            $transferredQuery->whereBetween('transfers.date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        }

        $transferredTotals = $transferredQuery
            ->groupBy('transfer_details.product_id', 'transfer_details.product_variant_id', 'transfers.from_warehouse_id')
            ->get()
            ->keyBy(function($item) {
                return $item->product_id . '_' . ($item->product_variant_id ?? 0) . '_' . $item->warehouse_id;
            });

        // Get most common purchase_unit_id per product/variant/warehouse
        $transferredUnitsQuery = TransferDetail::select(
            'transfer_details.product_id',
            'transfer_details.product_variant_id',
            'transfers.from_warehouse_id as warehouse_id',
            'transfer_details.purchase_unit_id',
            DB::raw('COUNT(*) as count')
        )
            ->join('transfers', 'transfers.id', '=', 'transfer_details.transfer_id')
            ->whereIn('transfer_details.product_id', $productIds)
            ->whereIn('transfers.from_warehouse_id', $selectedWarehouseIds)
            ->whereNotNull('transfer_details.purchase_unit_id')
            ->whereNull('transfers.deleted_at');

        if ($dateFrom && $dateTo) {
            $transferredUnitsQuery->whereBetween('transfers.date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        }

        $transferredUnits = $transferredUnitsQuery
            ->groupBy('transfer_details.product_id', 'transfer_details.product_variant_id', 'transfers.from_warehouse_id', 'transfer_details.purchase_unit_id')
            ->get()
            ->groupBy(function($item) {
                return $item->product_id . '_' . ($item->product_variant_id ?? 0) . '_' . $item->warehouse_id;
            })
            ->map(function($group) {
                return $group->sortByDesc('count')->first()->purchase_unit_id;
            });

        $adjustedQuery = AdjustmentDetail::select(
            'adjustment_details.product_id',
            'adjustment_details.product_variant_id',
            'adjustments.warehouse_id',
            DB::raw('SUM(CASE WHEN adjustment_details.type = "add" THEN adjustment_details.quantity ELSE -adjustment_details.quantity END) as total')
        )
            ->join('adjustments', 'adjustments.id', '=', 'adjustment_details.adjustment_id')
            ->whereIn('adjustment_details.product_id', $productIds)
            ->whereIn('adjustments.warehouse_id', $selectedWarehouseIds)
            ->whereNull('adjustments.deleted_at');

        if ($dateFrom && $dateTo) {
            $adjustedQuery->whereBetween('adjustments.date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        }

        $adjustedTotals = $adjustedQuery
            ->groupBy('adjustment_details.product_id', 'adjustment_details.product_variant_id', 'adjustments.warehouse_id')
            ->get()
            ->keyBy(function($item) {
                return $item->product_id . '_' . ($item->product_variant_id ?? 0) . '_' . $item->warehouse_id;
            });

        $data = [];

        foreach ($products as $product) {
            // Handle variant products
            if ($product->type === 'is_variant') {
                $variants = $variantsByProduct->get($product->id, collect());

                foreach ($variants as $variant) {
                    $vid = (int) $variant->id;
                    
                    // Get stock per warehouse
                    $warehouseStocks = $stockRows->where('product_id', $product->id)
                        ->where('product_variant_id', $vid)
                        ->groupBy('warehouse_id');

                    foreach ($warehouseStocks as $whId => $whStocks) {
                        $warehouse = $warehouses->firstWhere('id', $whId);
                        if (!$warehouse) continue;

                        $currentQty = (float) $whStocks->sum('qty');
                        $costPrice = (float) $variant->cost;
                        $sellingPrice = (float) $variant->price;
                        
                        $stockValueCost = $currentQty * $costPrice;
                        $stockValueSelling = $currentQty * $sellingPrice;
                        $potentialProfit = $stockValueSelling - $stockValueCost;

                        $key = $product->id . '_' . $vid . '_' . $whId;
                        $soldTotal = $soldTotals->get($key);
                        $transferredTotal = $transferredTotals->get($key);
                        $totalSold = (float) ($soldTotal->total ?? 0);
                        $totalTransferred = (float) ($transferredTotal->total ?? 0);
                        $totalAdjusted = (float) ($adjustedTotals->get($key)->total ?? 0);

                        // Get units
                        $currentQtyUnit = optional($product->unit)->ShortName ?? 'Pcs';
                        $soldUnitId = $soldUnits->get($key) ?? $product->unit_sale_id ?? $product->unit_id;
                        $soldUnit = $soldUnitId ? optional(Unit::find($soldUnitId))->ShortName ?? 'Pcs' : 'Pcs';
                        $transferredUnitId = $transferredUnits->get($key) ?? $product->unit_purchase_id ?? $product->unit_id;
                        $transferredUnit = $transferredUnitId ? optional(Unit::find($transferredUnitId))->ShortName ?? 'Pcs' : 'Pcs';
                        $adjustedUnit = $currentQtyUnit; // Adjusted uses product unit_id

                        $data[] = [
                            'sku' => $product->code,
                            'product_name' => $product->name,
                            'variant' => $variant->name,
                            'category' => optional($product->category)->name ?? '',
                            'warehouse' => $warehouse->name,
                            'selling_price' => $sellingPrice,
                            'current_quantity' => $currentQty,
                            'current_quantity_unit' => $currentQtyUnit,
                            'stock_value_cost' => $stockValueCost,
                            'stock_value_selling' => $stockValueSelling,
                            'potential_profit' => $potentialProfit,
                            'total_units_sold' => $totalSold,
                            'total_units_sold_unit' => $soldUnit,
                            'total_units_transferred' => $totalTransferred,
                            'total_units_transferred_unit' => $transferredUnit,
                            'total_units_adjusted' => abs($totalAdjusted),
                            'total_units_adjusted_unit' => $adjustedUnit,
                        ];
                    }
                }
            } else {
                // Non-variant products
                $warehouseStocks = $stockRows->where('product_id', $product->id)
                    ->whereNull('product_variant_id')
                    ->groupBy('warehouse_id');

                foreach ($warehouseStocks as $whId => $whStocks) {
                    $warehouse = $warehouses->firstWhere('id', $whId);
                    if (!$warehouse) continue;

                    $currentQty = (float) $whStocks->sum('qty');
                    $costPrice = (float) $product->cost;
                    $sellingPrice = (float) $product->price;
                    
                    $stockValueCost = $currentQty * $costPrice;
                    $stockValueSelling = $currentQty * $sellingPrice;
                    $potentialProfit = $stockValueSelling - $stockValueCost;

                    $key = $product->id . '_0_' . $whId;
                    $soldTotal = $soldTotals->get($key);
                    $transferredTotal = $transferredTotals->get($key);
                    $totalSold = (float) ($soldTotal->total ?? 0);
                    $totalTransferred = (float) ($transferredTotal->total ?? 0);
                    $totalAdjusted = (float) ($adjustedTotals->get($key)->total ?? 0);

                    // Get units
                    $currentQtyUnit = optional($product->unit)->ShortName ?? 'Pcs';
                    $soldUnitId = $soldUnits->get($key) ?? $product->unit_sale_id ?? $product->unit_id;
                    $soldUnit = $soldUnitId ? optional(Unit::find($soldUnitId))->ShortName ?? 'Pcs' : 'Pcs';
                    $transferredUnitId = $transferredUnits->get($key) ?? $product->unit_purchase_id ?? $product->unit_id;
                    $transferredUnit = $transferredUnitId ? optional(Unit::find($transferredUnitId))->ShortName ?? 'Pcs' : 'Pcs';
                    $adjustedUnit = $currentQtyUnit; // Adjusted uses product unit_id

                    $data[] = [
                        'sku' => $product->code,
                        'product_name' => $product->name,
                        'variant' => '---',
                        'category' => optional($product->category)->name ?? '',
                        'warehouse' => $warehouse->name,
                        'selling_price' => $sellingPrice,
                        'current_quantity' => $currentQty,
                        'current_quantity_unit' => $currentQtyUnit,
                        'stock_value_cost' => $stockValueCost,
                        'stock_value_selling' => $stockValueSelling,
                        'potential_profit' => $potentialProfit,
                        'total_units_sold' => $totalSold,
                        'total_units_sold_unit' => $soldUnit,
                        'total_units_transferred' => $totalTransferred,
                        'total_units_transferred_unit' => $transferredUnit,
                        'total_units_adjusted' => abs($totalAdjusted),
                        'total_units_adjusted_unit' => $adjustedUnit,
                    ];
                }
            }
        }

        // Sort the built page by a computed numeric column (stock_value_cost,
        // potential_profit, current_quantity, ...) when the requested field is
        // not one already handled by the SQL query above (sku/product_name map
        // to real columns; id/code/name/price/cost are real too).
        if (!in_array($order, ['id', 'code', 'name', 'price', 'cost', 'sku', 'product_name'], true)) {
            $asc = strtolower($dir) === 'asc';
            usort($data, function ($a, $b) use ($order, $asc) {
                $av = (float) str_replace(',', '', (string) ($a[$order] ?? 0));
                $bv = (float) str_replace(',', '', (string) ($b[$order] ?? 0));
                return $asc ? $av <=> $bv : $bv <=> $av;
            });
        }

        return response()->json([
            'reports' => $data,
            'totalRows' => count($data),
            'warehouses' => $warehouses,
        ]);
    }

    public function zeroSalesProducts(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'zeroSalesProducts', Product::class);

        $perPage = (int) ($request->input('limit', 10));
        $page = max(1, (int) $request->input('page', 1));
        $offSet = ($page - 1) * ($perPage === -1 ? 0 : $perPage);

        $order = $request->input('SortField', 'last_sale_at');
        $dirRaw = strtolower($request->input('SortType', 'asc'));
        $dir = $dirRaw === 'desc' ? 'desc' : 'asc';

        // --- Period handling ---
        $periodRaw = $request->input('period', 30);
        $isAllTime = ($periodRaw === 'all' || $periodRaw === 'ALL' || (int) $periodRaw === -1 || (int) $periodRaw === 0);

        if ($isAllTime) {
            $cutoff = null; // no cutoff => 'never sold ever'
        } else {
            $period = (int) $periodRaw;
            // Match the page's period options (180/365 used to silently fall back to 30).
            if (! in_array($period, [30, 60, 90, 180, 365], true)) {
                $period = 30;
            }
            $cutoff = now()->subDays($period)->toDateTimeString();
        }

        // Optional filters
        $warehouseId = $request->input('warehouse_id');
        $brandId = $request->input('brand_id');
        $categoryId = $request->input('category_id');

        // Sales within window (or lifetime if $cutoff null)
        $periodAgg = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->whereNull('s.deleted_at')
            ->where('s.statut', 'completed')
            ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId))
            ->when($cutoff, fn ($q) => $q->whereRaw('CONCAT(s.date, " ", IFNULL(s.time, "00:00:00")) >= ?', [$cutoff]))
            ->groupBy('sd.product_id')
            ->select([
                'sd.product_id',
                DB::raw('SUM(sd.quantity) as period_qty'),
            ]);

        // Lifetime last sale timestamp
        $lastAgg = DB::table('sale_details as sd2')
            ->join('sales as s2', 's2.id', '=', 'sd2.sale_id')
            ->whereNull('s2.deleted_at')
            ->where('s2.statut', 'completed')
            ->when($warehouseId, fn ($q) => $q->where('s2.warehouse_id', $warehouseId))
            ->groupBy('sd2.product_id')
            ->select([
                'sd2.product_id',
                DB::raw('MAX(CONCAT(s2.date, " ", IFNULL(s2.time, "00:00:00"))) as last_sale_dt'),
            ]);

        $base = Product::query()
            ->from('products')
            ->leftJoinSub($periodAgg, 'p', 'p.product_id', '=', 'products.id')
            ->leftJoinSub($lastAgg, 'l', 'l.product_id', '=', 'products.id')
            ->whereNull('products.deleted_at')
            ->where('products.type', '!=', 'ingredient') // exclude non-stock
            ->when($brandId, fn ($q) => $q->where('products.brand_id', $brandId))
            ->when($categoryId, fn ($q) => $q->where('products.category_id', $categoryId))
            // zero sales in the chosen window (or ever if "all")
            ->where(function ($q) {
                $q->whereNull('p.period_qty')->orWhere('p.period_qty', '=', 0);
            })
            // search
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->input('search');
                $q->where(function ($qq) use ($s) {
                    $qq->where('products.name', 'LIKE', "%{$s}%")
                        ->orWhere('products.code', 'LIKE', "%{$s}%");
                });
            });

        // total rows (before pagination)
        $totalRows = (clone $base)->count();

        // ---- Whole-set aggregates (summary band + charts) ----------------
        $summaryRow = (clone $base)->selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN l.last_sale_dt IS NULL THEN 1 ELSE 0 END) as never_sold,
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL THEN 1 ELSE 0 END) as inactive,
            ROUND(AVG(CASE WHEN l.last_sale_dt IS NOT NULL THEN TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) END)) as avg_idle_days
        ')->first();
        $summary = [
            'total' => (int) ($summaryRow->total ?? 0),
            'never_sold' => (int) ($summaryRow->never_sold ?? 0),
            'inactive' => (int) ($summaryRow->inactive ?? 0),
            'avg_idle_days' => (int) ($summaryRow->avg_idle_days ?? 0),
        ];

        // Staleness distribution: how long since the last sale.
        $bucketRow = (clone $base)->selectRaw('
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL AND TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) <= 60 THEN 1 ELSE 0 END) as b60,
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL AND TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) BETWEEN 61 AND 90 THEN 1 ELSE 0 END) as b90,
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL AND TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) BETWEEN 91 AND 180 THEN 1 ELSE 0 END) as b180,
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL AND TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) BETWEEN 181 AND 365 THEN 1 ELSE 0 END) as b365,
            SUM(CASE WHEN l.last_sale_dt IS NOT NULL AND TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()) > 365 THEN 1 ELSE 0 END) as bmax,
            SUM(CASE WHEN l.last_sale_dt IS NULL THEN 1 ELSE 0 END) as bnever
        ')->first();
        $idle_buckets = [
            ['key' => 'le60', 'count' => (int) ($bucketRow->b60 ?? 0)],
            ['key' => 'd61_90', 'count' => (int) ($bucketRow->b90 ?? 0)],
            ['key' => 'd91_180', 'count' => (int) ($bucketRow->b180 ?? 0)],
            ['key' => 'd181_365', 'count' => (int) ($bucketRow->b365 ?? 0)],
            ['key' => 'gt365', 'count' => (int) ($bucketRow->bmax ?? 0)],
            ['key' => 'never', 'count' => (int) ($bucketRow->bnever ?? 0)],
        ];

        // Where the dormant products sit in the catalogue.
        $by_category = (clone $base)
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->selectRaw("COALESCE(categories.name, '---') as name, COUNT(*) as count")
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('count')
            ->limit(8)
            ->get();
        // -------------------------------------------------------------------

        // Sorting (support computed)
        $sortableComputed = [
            'last_sale_at' => 'l.last_sale_dt',
            'days_since_last_sale' => 'COALESCE(TIMESTAMPDIFF(DAY, l.last_sale_dt, NOW()), 99999)',
            'period_qty' => 'COALESCE(p.period_qty, 0)',
        ];

        if (array_key_exists($order, $sortableComputed)) {
            if ($order === 'last_sale_at') {
                // Put "Never sold" first on ASC (NULLs first)
                $base->orderByRaw('l.last_sale_dt IS NULL DESC, l.last_sale_dt '.($dir === 'desc' ? 'DESC' : 'ASC'));
            } else {
                $base->orderByRaw($sortableComputed[$order].' '.strtoupper($dir));
            }
        } else {
            // default column sorting
            $base->orderBy($order, $dir);
        }

        $rows = $base
            ->select([
                'products.id',
                'products.code',
                'products.name',
                'products.price',
                DB::raw('COALESCE(p.period_qty, 0) as period_qty'),
                DB::raw('l.last_sale_dt'),
            ])
            ->when($perPage !== -1, fn ($q) => $q->offset($offSet)->limit($perPage))
            ->get();

        $data = $rows->map(function ($r) {
            $last = $r->last_sale_dt ? \Carbon\Carbon::parse($r->last_sale_dt) : null;

            return [
                'id' => (int) $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'price' => (float) $r->price,
                'period_qty' => (int) $r->period_qty, // 0 or null
                'last_sale_at' => $last ? $last->format('Y-m-d H:i') : null,
                'days_since_last_sale' => $last ? (int) $last->diffInDays(now()) : null,
                'status' => $last ? 'InactiveInPeriod' : 'NeverSold',
            ];
        })->all();

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'summary' => $summary,
            'idle_buckets' => $idle_buckets,
            'by_category' => $by_category,
            // Filter dropdowns (brand / category).
            'brands' => Brand::where('deleted_at', '=', null)->get(['id', 'name']),
            'categories' => Category::where('deleted_at', '=', null)->get(['id', 'name']),
        ]);
    }

    public function deadStock(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Dead_Stock_Report', Product::class);

        // ---- Inputs
        $perPage = (int) ($request->limit ?? 10);           // -1 => ALL
        if ($perPage === 0) {
            $perPage = 10;
        }
        $page = max(1, (int) ($request->page ?? 1));
        $offset = $perPage === -1 ? 0 : ($page - 1) * $perPage;

        $order = $request->SortField ?: 'days_since_last_movement';
        $dir = strtolower($request->SortType ?: 'desc') === 'asc' ? 'asc' : 'desc';

        $period = (int) $request->period;
        // Match the page's period options (180/365 used to silently fall back to 60).
        if (! in_array($period, [30, 60, 90, 180, 365], true)) {
            $period = 60;
        }
        $cutoff = now()->subDays($period)->toDateTimeString();

        $warehouseId = $request->warehouse_id;
        $brandId = $request->brand_id;
        $categoryId = $request->category_id;
        $search = trim((string) $request->search);

        // ---------------- Movement WITHIN the period (product-level) ----------------
        $saleWithin = DB::table('sale_details as d')
            ->join('sales as h', 'h.id', '=', 'd.sale_id')
            ->whereNull('h.deleted_at')
            ->where('h.statut', 'completed')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->whereRaw('CONCAT(h.date," ",IFNULL(h.time,"00:00:00")) >= ?', [$cutoff])
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(CONCAT(h.date," ",IFNULL(h.time,"00:00:00"))) as last_dt'));

        $purchaseWithin = DB::table('purchase_details as d')
            ->join('purchases as h', 'h.id', '=', 'd.purchase_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->whereRaw('COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at) >= ?', [$cutoff])
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        $transferWithin = DB::table('transfer_details as d')
            ->join('transfers as h', 'h.id', '=', 'd.transfer_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where(function ($qq) use ($warehouseId) {
                    $qq->where('h.from_warehouse_id', $warehouseId)
                        ->orWhere('h.to_warehouse_id', $warehouseId);
                });
            })
            ->whereRaw('COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at) >= ?', [$cutoff])
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        $adjustWithin = DB::table('adjustment_details as d')
            ->join('adjustments as h', 'h.id', '=', 'd.adjustment_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->whereRaw('COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at) >= ?', [$cutoff])
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        // ---------------- Lifetime LAST movement (all-time, product-level) ----------------
        $saleAll = DB::table('sale_details as d')->join('sales as h', 'h.id', '=', 'd.sale_id')
            ->whereNull('h.deleted_at')->where('h.statut', 'completed')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(CONCAT(h.date," ",IFNULL(h.time,"00:00:00"))) as last_dt'));

        $purchaseAll = DB::table('purchase_details as d')->join('purchases as h', 'h.id', '=', 'd.purchase_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        $transferAll = DB::table('transfer_details as d')->join('transfers as h', 'h.id', '=', 'd.transfer_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where(function ($qq) use ($warehouseId) {
                    $qq->where('h.from_warehouse_id', $warehouseId)
                        ->orWhere('h.to_warehouse_id', $warehouseId);
                });
            })
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        $adjustAll = DB::table('adjustment_details as d')->join('adjustments as h', 'h.id', '=', 'd.adjustment_id')
            ->whereNull('h.deleted_at')
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->groupBy('d.product_id')
            ->select('d.product_id', DB::raw('MAX(COALESCE(CONCAT(h.date," ",IFNULL(h.time,"00:00:00")), h.created_at)) as last_dt'));

        // ---------------- BASE (product-level only) ----------------
        $base = DB::table('products as pr')
            ->leftJoinSub($saleWithin, 'sw', 'sw.product_id', '=', 'pr.id')
            ->leftJoinSub($purchaseWithin, 'pw', 'pw.product_id', '=', 'pr.id')
            ->leftJoinSub($transferWithin, 'tw', 'tw.product_id', '=', 'pr.id')
            ->leftJoinSub($adjustWithin, 'aw', 'aw.product_id', '=', 'pr.id')
            ->leftJoinSub($saleAll, 'sa', 'sa.product_id', '=', 'pr.id')
            ->leftJoinSub($purchaseAll, 'pa', 'pa.product_id', '=', 'pr.id')
            ->leftJoinSub($transferAll, 'ta', 'ta.product_id', '=', 'pr.id')
            ->leftJoinSub($adjustAll, 'aa', 'aa.product_id', '=', 'pr.id')
            ->leftJoin('product_warehouse as pwh', function ($j) use ($warehouseId) {
                $j->on('pwh.product_id', '=', 'pr.id');
                if ($warehouseId) {
                    $j->where('pwh.warehouse_id', $warehouseId);
                }
            })
            ->whereNull('pr.deleted_at')
            ->where('pr.type', '!=', 'ingredient')
            ->when($brandId, fn ($q) => $q->where('pr.brand_id', $brandId))
            ->when($categoryId, fn ($q) => $q->where('pr.category_id', $categoryId))
            // Dead in period: no movement from ANY source
            ->whereRaw('(sw.last_dt IS NULL AND pw.last_dt IS NULL AND tw.last_dt IS NULL AND aw.last_dt IS NULL)');

        if ($search !== '') {
            $base->where(function ($q) use ($search) {
                $q->where('pr.name', 'LIKE', "%{$search}%")
                    ->orWhere('pr.code', 'LIKE', "%{$search}%");
            });
        }

        $select = [
            'pr.id as product_id',
            DB::raw('NULL as product_variant_id'),
            'pr.code',
            'pr.name as product_name',
            DB::raw('NULL as variant_name'),
            DB::raw('COALESCE(SUM(pwh.qte),0) as on_hand'),
            DB::raw('GREATEST(
                IFNULL(sa.last_dt,"0000-01-01 00:00:00"),
                IFNULL(pa.last_dt,"0000-01-01 00:00:00"),
                IFNULL(ta.last_dt,"0000-01-01 00:00:00"),
                IFNULL(aa.last_dt,"0000-01-01 00:00:00")
            ) as last_movement_dt'),
        ];

        $base->groupBy('pr.id', 'pr.code', 'pr.name');

        // ---------- total rows ----------
        $totalRows = DB::query()
            ->fromSub((clone $base)->select(DB::raw('1')), 't')
            ->count();

        // ---- Whole-set aggregates (summary + charts) ---------------------
        // Frozen value = on-hand (clamped at 0 so negative stock doesn't
        // offset it) × product cost, summed over every dead product.
        $lastDtExpr = 'GREATEST(
                IFNULL(sa.last_dt,"0000-01-01 00:00:00"),
                IFNULL(pa.last_dt,"0000-01-01 00:00:00"),
                IFNULL(ta.last_dt,"0000-01-01 00:00:00"),
                IFNULL(aa.last_dt,"0000-01-01 00:00:00")
            )';

        $sumSub = (clone $base)->select([
            DB::raw('COALESCE(SUM(pwh.qte),0) as on_hand'),
            DB::raw('GREATEST(COALESCE(SUM(pwh.qte),0),0) as on_hand_pos'),
            DB::raw('MAX(pr.cost) as cost'),
            DB::raw($lastDtExpr.' as last_movement_dt'),
        ]);
        $totals = DB::query()->fromSub($sumSub, 't')->selectRaw('
            COUNT(*) as products,
            ROUND(SUM(t.on_hand), 2) as units,
            ROUND(SUM(t.on_hand_pos * t.cost), 2) as frozen_value,
            SUM(CASE WHEN t.last_movement_dt = "0000-01-01 00:00:00" THEN 1 ELSE 0 END) as never_moved
        ')->first();
        $summary = [
            'products' => (int) ($totals->products ?? 0),
            'units' => (float) ($totals->units ?? 0),
            'frozen_value' => (float) ($totals->frozen_value ?? 0),
            'never_moved' => (int) ($totals->never_moved ?? 0),
        ];

        $top_frozen = (clone $base)
            ->select([
                DB::raw('pr.name as name'),
                DB::raw('ROUND(GREATEST(COALESCE(SUM(pwh.qte),0),0) * MAX(pr.cost), 2) as value'),
            ])
            ->havingRaw('value > 0')
            ->orderByDesc('value')
            ->limit(8)
            ->get();

        $catSub = (clone $base)->select([
            DB::raw('MAX(pr.category_id) as category_id'),
            DB::raw('GREATEST(COALESCE(SUM(pwh.qte),0),0) * MAX(pr.cost) as fv'),
        ]);
        $by_category = DB::query()->fromSub($catSub, 't')
            ->leftJoin('categories as c', 'c.id', '=', 't.category_id')
            ->selectRaw('COALESCE(c.name, "---") as name, COUNT(*) as count, ROUND(SUM(t.fv), 2) as value')
            ->groupBy('t.category_id', 'c.name')
            ->orderByDesc('value')
            ->limit(8)
            ->get();
        // -------------------------------------------------------------------

        // ---------- sorting ----------
        $rowsQ = (clone $base)->select($select);
        if ($order === 'days_since_last_movement') {
            $rowsQ->orderByRaw(
                ' (CASE WHEN last_movement_dt = "0000-01-01 00:00:00" THEN 99999 ELSE TIMESTAMPDIFF(DAY, last_movement_dt, NOW()) END) '.
                ($dir === 'asc' ? 'ASC' : 'DESC')
            );
        } elseif ($order === 'last_movement_dt' || $order === 'last_movement_at') {
            $rowsQ->orderByRaw(
                ' (last_movement_dt = "0000-01-01 00:00:00") DESC, last_movement_dt '.
                ($dir === 'asc' ? 'ASC' : 'DESC')
            );
        } else {
            $safe = ['code', 'product_name', 'on_hand'];
            if (in_array($order, $safe, true)) {
                $rowsQ->orderBy($order, $dir);
            } else {
                $rowsQ->orderBy('product_name', 'asc');
            }
        }

        // ---------- pagination ----------
        if ($perPage !== -1) {
            $rowsQ->offset($offset)->limit($perPage);
        }

        $rows = $rowsQ->get();

        // ---------- map ----------
        $data = $rows->map(function ($r) {
            $last = ($r->last_movement_dt === '0000-01-01 00:00:00') ? null : Carbon::parse($r->last_movement_dt);

            return [
                'product_id' => (int) $r->product_id,
                'product_variant_id' => null,
                'code' => $r->code,
                'product_name' => $r->product_name,
                'variant_name' => null,
                'on_hand' => (float) $r->on_hand,
                'last_movement_at' => $last ? $last->format('Y-m-d H:i') : null,
                'days_since_last_movement' => $last ? (int) $last->diffInDays(now()) : null,
                'status' => $last ? 'NoMovementInPeriod' : 'NeverMoved',
            ];
        })->all();

        // ---------- explicit range for the UI ----------
        if ($totalRows === 0) {
            $from = 0;
            $to = 0;
        } else {
            if ($perPage === -1) {
                $from = 1;
                $to = (int) $totalRows;
            } else {
                $from = $offset + 1;
                $to = min($offset + $perPage, (int) $totalRows);
            }
        }

        return response()->json([
            'report' => $data,
            'totalRows' => (int) $totalRows,
            'summary' => $summary,
            'top_frozen' => $top_frozen,
            'by_category' => $by_category,
            'page' => (int) $page,
            'perPage' => (int) $perPage,                 // -1 when “All”
            'range' => ['from' => (int) $from, 'to' => (int) $to],
            // Filter dropdowns (brand / category).
            'brands' => Brand::where('deleted_at', '=', null)->get(['id', 'name']),
            'categories' => Category::where('deleted_at', '=', null)->get(['id', 'name']),
        ]);
    }

    public function stockAging(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Aging_Report', Product::class);

        // ---- paging/sort ----
        $perPage = (int) ($request->limit ?? 10);
        if ($perPage === 0) {
            $perPage = 10;
        }
        $pageStart = max((int) ($request->page ?? 1), 1);
        $offSet = ($pageStart * $perPage) - $perPage;

        $order = $request->get('SortField', 'age_days');
        if ($order === 'last_inbound_at') {
            $order = 'last_inbound_dt';
        }
        $dir = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';

        // ---- filters ----
        $dimension = in_array($request->dimension, ['product', 'variant'], true) ? $request->dimension : 'product';
        $warehouseId = $request->filled('warehouse_id') ? $request->warehouse_id : null;
        $brandId = $request->filled('brand_id') ? $request->brand_id : null;
        $categoryId = $request->filled('category_id') ? $request->category_id : null;
        $search = trim((string) $request->search);

        // ---- buckets ----
        $cuts = collect(explode(',', (string) $request->buckets))
            ->map(fn ($x) => (int) trim($x))
            ->filter(fn ($n) => $n > 0)
            ->sort()->values();
        if ($cuts->isEmpty()) {
            $cuts = collect([30, 60, 90]);
        }

        // ---------- helpers to build inbound subqueries ----------
        $buildPurchaseInbound = function (array $groupCols) use ($warehouseId) {
            return DB::table('purchase_details as d')
                ->join('purchases as h', 'h.id', '=', 'd.purchase_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
                ->groupBy($groupCols)
                ->select(array_merge($groupCols, [
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]));
        };

        $buildTransferInbound = function (array $groupCols) use ($warehouseId) {
            return DB::table('transfer_details as d')
                ->join('transfers as h', 'h.id', '=', 'd.transfer_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.to_warehouse_id', $warehouseId))
                ->groupBy($groupCols)
                ->select(array_merge($groupCols, [
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]));
        };

        $buildAdjustInbound = function (array $groupCols) use ($warehouseId) {
            return DB::table('adjustment_details as d')
                ->join('adjustments as h', 'h.id', '=', 'd.adjustment_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
                ->where(function ($q) {
                    $q->where('d.type', '=', 'add')
                        ->orWhere('d.quantity', '>', 0);
                })
                ->groupBy($groupCols)
                ->select(array_merge($groupCols, [
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]));
        };

        if ($dimension === 'variant') {
            // ---------------- VARIANT dimension ----------------
            $cols = ['product_id', 'product_variant_id'];

            $purchaseInbound = $buildPurchaseInbound($cols);
            $transferInbound = $buildTransferInbound($cols);
            $adjustInbound = $buildAdjustInbound($cols);

            $base = DB::table('product_variants as pv')
                ->join('products as pr', 'pr.id', '=', 'pv.product_id')
                ->leftJoinSub($purchaseInbound, 'pi', fn ($j) => $j
                    ->on('pi.product_id', '=', 'pv.product_id')
                    ->on('pi.product_variant_id', '=', 'pv.id'))
                ->leftJoinSub($transferInbound, 'ti', fn ($j) => $j
                    ->on('ti.product_id', '=', 'pv.product_id')
                    ->on('ti.product_variant_id', '=', 'pv.id'))
                ->leftJoinSub($adjustInbound, 'ai', fn ($j) => $j
                    ->on('ai.product_id', '=', 'pv.product_id')
                    ->on('ai.product_variant_id', '=', 'pv.id'))
                ->leftJoin('product_warehouse as pwh', function ($j) use ($warehouseId) {
                    $j->on('pwh.product_id', '=', 'pv.product_id')
                        ->on('pwh.product_variant_id', '=', 'pv.id');
                    if ($warehouseId) {
                        $j->where('pwh.warehouse_id', $warehouseId);
                    }
                })
                ->whereNull('pr.deleted_at')
                ->where('pr.type', '!=', 'ingredient')
                ->when($brandId, fn ($q) => $q->where('pr.brand_id', $brandId))
                ->when($categoryId, fn ($q) => $q->where('pr.category_id', $categoryId));

            if ($search !== '') {
                $base->where(function ($q) use ($search) {
                    $q->where('pr.name', 'LIKE', "%{$search}%")
                        ->orWhere('pr.code', 'LIKE', "%{$search}%")
                        ->orWhere('pv.name', 'LIKE', "%{$search}%");
                });
            }

            // COUNT via subquery (1 row per variant)
            $totalRows = DB::query()
                ->fromSub(
                    (clone $base)->select('pv.id')->groupBy('pv.id'),
                    't'
                )->count();

            $rowsQ = (clone $base)->select([
                'pr.id as product_id',
                'pv.id as product_variant_id',
                'pr.code',
                'pr.name as product_name',
                'pv.name as variant_name',
                DB::raw('COALESCE(SUM(pwh.qte),0) as on_hand'),
                DB::raw("GREATEST(
                    IFNULL(pi.in_dt,'1970-01-01 00:00:00'),
                    IFNULL(ti.in_dt,'1970-01-01 00:00:00'),
                    IFNULL(ai.in_dt,'1970-01-01 00:00:00')
                ) as last_inbound_dt"),
            ])->groupBy('pr.id', 'pv.id');

        } else {
            // ---------------- PRODUCT dimension ----------------
            // Build product-level inbound subqueries directly (so alias `in_dt` exists here)
            $pi = DB::table('purchase_details as d')
                ->join('purchases as h', 'h.id', '=', 'd.purchase_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
                ->groupBy('product_id')
                ->select([
                    'product_id',
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]);

            $ti = DB::table('transfer_details as d')
                ->join('transfers as h', 'h.id', '=', 'd.transfer_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.to_warehouse_id', $warehouseId))
                ->groupBy('product_id')
                ->select([
                    'product_id',
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]);

            $ai = DB::table('adjustment_details as d')
                ->join('adjustments as h', 'h.id', '=', 'd.adjustment_id')
                ->whereNull('h.deleted_at')
                ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
                ->where(function ($q) {
                    $q->where('d.type', '=', 'add')
                        ->orWhere('d.quantity', '>', 0);
                })
                ->groupBy('product_id')
                ->select([
                    'product_id',
                    DB::raw("MAX(COALESCE(TIMESTAMP(h.`date`, IFNULL(h.`time`,'00:00:00')), h.`created_at`)) as in_dt"),
                ]);

            $base = DB::table('products as pr')
                ->leftJoinSub($pi, 'pi', 'pi.product_id', '=', 'pr.id')
                ->leftJoinSub($ti, 'ti', 'ti.product_id', '=', 'pr.id')
                ->leftJoinSub($ai, 'ai', 'ai.product_id', '=', 'pr.id')
                ->leftJoin('product_warehouse as pwh', function ($j) use ($warehouseId) {
                    $j->on('pwh.product_id', '=', 'pr.id');
                    if ($warehouseId) {
                        $j->where('pwh.warehouse_id', $warehouseId);
                    }
                })
                ->whereNull('pr.deleted_at')
                ->where('pr.type', '!=', 'ingredient')
                ->when($brandId, fn ($q) => $q->where('pr.brand_id', $brandId))
                ->when($categoryId, fn ($q) => $q->where('pr.category_id', $categoryId));

            if ($search !== '') {
                $base->where(function ($q) use ($search) {
                    $q->where('pr.name', 'LIKE', "%{$search}%")
                        ->orWhere('pr.code', 'LIKE', "%{$search}%");
                });
            }

            // COUNT via subquery (1 row per product)
            $totalRows = DB::query()
                ->fromSub(
                    (clone $base)->select('pr.id')->groupBy('pr.id'),
                    't'
                )->count();

            $rowsQ = (clone $base)->select([
                'pr.id as product_id',
                DB::raw('NULL as product_variant_id'),
                'pr.code',
                'pr.name as product_name',
                DB::raw('NULL as variant_name'),
                DB::raw('COALESCE(SUM(pwh.qte),0) as on_hand'),
                DB::raw("GREATEST(
                    IFNULL(pi.in_dt,'1970-01-01 00:00:00'),
                    IFNULL(ti.in_dt,'1970-01-01 00:00:00'),
                    IFNULL(ai.in_dt,'1970-01-01 00:00:00')
                ) as last_inbound_dt"),
            ])->groupBy('pr.id');
        }

        // ---- sorting ----
        if ($order === 'age_days') {
            $rowsQ->orderByRaw(
                " (CASE WHEN last_inbound_dt = '1970-01-01 00:00:00'
                        THEN 99999
                        ELSE TIMESTAMPDIFF(DAY, last_inbound_dt, NOW())
                END) ".($dir === 'asc' ? 'ASC' : 'DESC')
            );
        } elseif ($order === 'last_inbound_dt') {
            $rowsQ->orderByRaw(
                " (last_inbound_dt = '1970-01-01 00:00:00') DESC, last_inbound_dt ".($dir === 'asc' ? 'ASC' : 'DESC')
            );
        } else {
            $safe = ['code', 'product_name', 'variant_name', 'on_hand'];
            if (in_array($order, $safe, true)) {
                $rowsQ->orderBy($order, $dir);
            } else {
                $rowsQ->orderBy('product_name', 'asc');
            }
        }

        if ($perPage !== -1) {
            $rowsQ->offset($offSet)->limit($perPage);
        }

        $rows = $rowsQ->get();

        // ---- bucket label helper ----
        $labelBucket = function (?int $age) use ($cuts) {
            if ($age === null) {
                return null;
            }
            $c = $cuts->all(); // ascending
            if ($age <= $c[0]) {
                return "0–{$c[0]}";
            }
            if (count($c) === 1) {
                return ">{$c[0]}";
            }
            if ($age <= $c[1]) {
                return ($c[0] + 1)."–{$c[1]}";
            }
            if (count($c) === 2) {
                return ">{$c[1]}";
            }
            if ($age <= $c[2]) {
                return ($c[1] + 1)."–{$c[2]}";
            }

            return ">{$c[2]}";
        };

        $data = $rows->map(function ($r) use ($labelBucket) {
            $last = ($r->last_inbound_dt === '1970-01-01 00:00:00') ? null : Carbon::parse($r->last_inbound_dt);
            $ageDays = $last ? (int) $last->diffInDays(now()) : null;

            return [
                'product_id' => (int) $r->product_id,
                'product_variant_id' => $r->product_variant_id ? (int) $r->product_variant_id : null,
                'code' => $r->code,
                'product_name' => $r->product_name,
                'variant_name' => $r->variant_name,
                'on_hand' => (float) $r->on_hand,
                'last_inbound_at' => $last ? $last->format('Y-m-d H:i') : null,
                'age_days' => $ageDays,
                'age_bucket' => $labelBucket($ageDays),
            ];
        })->all();

        return response()->json([
            'report' => $data,
            'totalRows' => (int) $totalRows,
        ]);
    }

    public function stockAgingFilters(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Aging_Report', Product::class);

        // Fetch visible options; adjust table/column names if yours differ
        $warehouses = DB::table('warehouses')
            ->whereNull('deleted_at')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        $brands = DB::table('brands')
            ->whereNull('deleted_at')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        $categories = DB::table('categories')
            ->whereNull('deleted_at')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return response()->json([
            'warehouses' => $warehouses,
            'brands' => $brands,
            'categories' => $categories,
        ]);
    }

    public function stockTransferReport(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Stock_Transfer_Report', Transfer::class);

        $start = Carbon::parse($request->from ?? now()->subDays(6))->startOfDay();
        $end   = Carbon::parse($request->to ?? now())->endOfDay();

        /**
         * ✅ Restrict by user's assigned warehouses + record_view
         * - Restricted user can only see transfers where:
         *   from_warehouse_id IN allowed OR to_warehouse_id IN allowed
         * - If request warehouse filters are not allowed => ignore them (set null)
         * - If record_view = false => only his own transfers (t.user_id = auth user)
         */
        $user         = Auth::user();
        $view_records = $user->hasRecordView(); // ✅ apply this
        $is_all_warehouses = (bool) $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Filters
        $fromWarehouseId = $request->integer('from_warehouse_id') ?: null;
        $toWarehouseId   = $request->integer('to_warehouse_id') ?: null;
        $warehouseId     = $request->integer('warehouse_id') ?: null; // if set, “direction” applies
        $direction       = in_array($request->direction, ['all', 'inbound', 'outbound'], true) ? $request->direction : 'all';
        $statut          = $request->get('statut');
        $search          = trim((string) $request->get('search', ''));

        // ✅ Validate request filters against allowed warehouses (only when restricted)
        if (! $is_all_warehouses) {
            if ($warehouseId && ! in_array($warehouseId, $allowedWarehouseIds, true)) {
                $warehouseId = null;
            }
            if ($fromWarehouseId && ! in_array($fromWarehouseId, $allowedWarehouseIds, true)) {
                $fromWarehouseId = null;
            }
            if ($toWarehouseId && ! in_array($toWarehouseId, $allowedWarehouseIds, true)) {
                $toWarehouseId = null;
            }
        }

        // Table params
        $perPage = max(1, (int) ($request->get('limit', 10)));
        $page    = max(1, (int) ($request->get('page', 1)));
        $offset  = ($page - 1) * $perPage;

        $sortField = $request->get('SortField', 'dt');
        $sortType  = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';

        // ✅ Warehouses dropdown must return ONLY assigned warehouses (or all if allowed)
        if ($is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        } else {
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $allowedWarehouseIds)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        // Base join (details + header)
        $base = TransferDetail::from('transfer_details as d')
            ->join('transfers as t', 't.id', '=', 'd.transfer_id')
            ->whereNull('t.deleted_at')
            ->whereBetween(
                DB::raw('COALESCE(CONCAT(t.date," ",IFNULL(t.time,"00:00:00")), t.created_at)'),
                [$start, $end]
            )

            // ✅ Restrict by record_view (if user cannot view all records)
            ->when(! $view_records, function ($q) use ($user) {
                $q->where('t.user_id', $user->id);
            })

            // ✅ Restrict visibility by assigned warehouses
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->where(function ($qq) use ($allowedWarehouseIds) {
                    $qq->whereIn('t.from_warehouse_id', $allowedWarehouseIds)
                    ->orWhereIn('t.to_warehouse_id', $allowedWarehouseIds);
                });
            })

            ->when($statut, fn ($q) => $q->where('t.statut', $statut))
            ->when($fromWarehouseId, fn ($q) => $q->where('t.from_warehouse_id', $fromWarehouseId))
            ->when($toWarehouseId, fn ($q) => $q->where('t.to_warehouse_id', $toWarehouseId))
            ->when($warehouseId && $direction === 'inbound', fn ($q) => $q->where('t.to_warehouse_id', $warehouseId))
            ->when($warehouseId && $direction === 'outbound', fn ($q) => $q->where('t.from_warehouse_id', $warehouseId))
            ->when($warehouseId && $direction === 'all', fn ($q) => $q->where(function ($qq) use ($warehouseId) {
                $qq->where('t.from_warehouse_id', $warehouseId)
                ->orWhere('t.to_warehouse_id', $warehouseId);
            }))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('t.notes', 'LIKE', "%{$search}%")
                    ->orWhere('t.id', 'LIKE', "%{$search}%");
                });
            });

        // ---------- KPIs ----------
        $kpi = (clone $base)
            ->selectRaw('COUNT(DISTINCT t.id) as transfers_count')
            ->selectRaw('COUNT(d.id) as lines_count')
            ->selectRaw('COALESCE(SUM(d.quantity),0) as qty_sum')
            ->selectRaw('COALESCE(SUM(d.total),0) as value_sum')
            ->first();

        // ---------- Time-series (day) ----------
        $timeseries = (clone $base)
            ->selectRaw('DATE(COALESCE(t.date, DATE(t.created_at))) as d')
            ->selectRaw('COALESCE(SUM(d.quantity),0) as qty')
            ->selectRaw('COALESCE(SUM(d.total),0) as val')
            ->groupBy('d')->orderBy('d', 'asc')->get();

        // ---------- Top routes ----------
        $routes = (clone $base)
            ->join('warehouses as wf', 'wf.id', '=', 't.from_warehouse_id')
            ->join('warehouses as wt', 'wt.id', '=', 't.to_warehouse_id')
            ->selectRaw('t.from_warehouse_id, wf.name as from_name')
            ->selectRaw('t.to_warehouse_id, wt.name as to_name')
            ->selectRaw('COUNT(DISTINCT t.id) as transfers')
            ->selectRaw('COALESCE(SUM(d.quantity),0) as qty')
            ->selectRaw('COALESCE(SUM(d.total),0) as val')
            ->groupBy('t.from_warehouse_id', 'wf.name', 't.to_warehouse_id', 'wt.name')
            ->orderBy('val', 'desc')
            ->limit(10)->get();

        // ---------- Table (one row per transfer) ----------
        $tableBase = (clone $base)
            ->leftJoin('warehouses as wf', 'wf.id', '=', 't.from_warehouse_id')
            ->leftJoin('warehouses as wt', 'wt.id', '=', 't.to_warehouse_id')
            ->selectRaw('t.id as transfer_id')
            ->selectRaw('COALESCE(CONCAT(t.date," ",IFNULL(t.time,"00:00:00")), t.created_at) as dt')
            ->selectRaw('wf.name as from_wh, wt.name as to_wh')
            ->selectRaw('COALESCE(SUM(d.quantity),0) as qty')
            ->selectRaw('COALESCE(SUM(d.total),0) as val')
            ->selectRaw('t.statut as statut, t.receipt_status')
            ->groupBy('t.id', 'dt', 'from_wh', 'to_wh', 't.statut', 't.receipt_status');

        $totalRows = DB::table(DB::raw("({$tableBase->toSql()}) as x"))
            ->mergeBindings($tableBase->getQuery())
            ->count();

        $sortable = ['dt', 'from_wh', 'to_wh', 'qty', 'val', 'statut', 'transfer_id'];
        if (! in_array($sortField, $sortable, true)) {
            $sortField = 'dt';
        }

        $rows = $tableBase
            ->orderBy($sortField, $sortType)
            ->offset($offset)->limit($perPage)
            ->get()
            ->map(function ($r) {
                return [
                    'transfer_id' => (int) $r->transfer_id,
                    'date_time'   => Carbon::parse($r->dt)->format('Y-m-d H:i'),
                    'from'        => $r->from_wh,
                    'to'          => $r->to_wh,
                    'qty'         => (float) $r->qty,
                    'value'       => (float) $r->val,
                    'statut'      => $r->statut,
                    'receipt_status' => $r->receipt_status,
                ];
            });

        return response()->json([
            'data' => [
                'kpis' => [
                    'transfers_count'        => (int) $kpi->transfers_count,
                    'lines_count'            => (int) $kpi->lines_count,
                    'qty_sum'                => (float) $kpi->qty_sum,
                    'value_sum'              => (float) $kpi->value_sum,
                    'avg_items_per_transfer' => $kpi->transfers_count ? round($kpi->qty_sum / $kpi->transfers_count, 2) : 0,
                    'avg_value_per_transfer' => $kpi->transfers_count ? round($kpi->value_sum / $kpi->transfers_count, 2) : 0,
                ],
                'timeseries' => $timeseries,
                'routes'     => $routes,
                'rows'       => $rows,
                'totalRows'  => $totalRows,
            ],
            'warehouses' => $warehouses,
        ]);
    }

   public function stockAdjustmentReport(Request $request)
    {
        // Permission (adjust to your policy/ability name if different)
        $this->authorizeForUser($request->user('api'), 'Stock_Adjustment_Report', Adjustment::class);

        // Dates
        $start = $request->from ? Carbon::parse($request->from . ' 00:00:00') : now()->subDays(6)->startOfDay();
        $end   = $request->to   ? Carbon::parse($request->to   . ' 23:59:59') : now()->endOfDay();

        // ✅ Add ShowRecord like you asked (no behavior change by itself)
        $user = auth()->user();
        $view_records = $user->hasRecordView(); // ✅ apply this

        // Warehouse scope (user)
        if ($user->is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
            $array_warehouses_id = Warehouse::where('deleted_at', '=', null)->pluck('id')->toArray();
        } else {
            $array_warehouses_id = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->all();
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $array_warehouses_id)
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        // Filters
        $warehouseId = $request->integer('warehouse_id') ?: null;
        $search = trim((string) $request->get('search', ''));

        /**
         * ✅ Restriction by warehouse (NO other logic changed)
         * - If user is restricted, and he passes a warehouse_id not allowed => ignore it (set null)
         * - Base query will always be limited to allowed warehouses when not is_all_warehouses
         */
        if (! $user->is_all_warehouses && $warehouseId && ! in_array($warehouseId, $array_warehouses_id, true)) {
            $warehouseId = null;
        }

        // Base (details + header)
        $base = AdjustmentDetail::from('adjustment_details as d')
            ->join('adjustments as a', 'a.id', '=', 'd.adjustment_id')
            ->whereNull('a.deleted_at')
            ->whereBetween(
                DB::raw("COALESCE(CONCAT(a.date,' ',IFNULL(a.time,'00:00:00')), a.created_at)"),
                [$start->toDateTimeString(), $end->toDateTimeString()]
            )
            // ✅ Restrict by record_view (if user cannot view all records)
            ->when(! $view_records, function ($q) use ($user) {
                $q->where('a.user_id', $user->id);
            })
            ->when($warehouseId, fn ($q) => $q->where('a.warehouse_id', $warehouseId))
            ->when(! $warehouseId, fn ($q) => $q->whereIn('a.warehouse_id', $array_warehouses_id))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('a.Ref', 'LIKE', "%{$search}%")
                    ->orWhere('a.notes', 'LIKE', "%{$search}%");
                });
            });

        // ---- KPIs
        $kpi = (clone $base)
            ->selectRaw('COUNT(DISTINCT a.id) as adjustments_count')
            ->selectRaw("SUM(CASE WHEN d.type='add' THEN d.quantity ELSE 0 END) as qty_added")
            ->selectRaw("SUM(CASE WHEN d.type='sub' THEN d.quantity ELSE 0 END) as qty_removed")
            ->first();

        // ---- Time series (by day)
        $timeseries = (clone $base)
            ->selectRaw('DATE(COALESCE(a.date, DATE(a.created_at))) as d')
            ->selectRaw("SUM(CASE WHEN d.type='add' THEN d.quantity ELSE -d.quantity END) as net_qty")
            ->groupBy('d')->orderBy('d', 'asc')->get();

        // ---- By type (pie)  ✅ alias renamed from `lines` to `total_lines`
        $byType = (clone $base)
            ->select('d.type')
            ->selectRaw('COUNT(d.id) as total_lines')
            ->selectRaw('SUM(d.quantity) as qty')
            ->groupBy('d.type')->get();

        // ---- Table (paginated)
        $rawLimit = $request->get('limit', 10);
        $showAll = ($rawLimit === '-1' || (int) $rawLimit === -1);
        $perPage = $showAll ? 0 : max(1, (int) $rawLimit);
        $page = max(1, (int) ($request->get('page', 1)));
        $offset = $showAll ? 0 : ($page - 1) * $perPage;
        $sortField = $request->get('SortField', 'dt');
        $sortType = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortable = ['dt', 'warehouse', 'qty', 'net_qty', 'ref', 'adj_id'];

        $tableBase = (clone $base)
            ->leftJoin('warehouses as w', 'w.id', '=', 'a.warehouse_id')
            ->leftJoin('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('product_variants as pv', function ($join) {
                $join->on('pv.id', '=', 'd.product_variant_id')->whereNotNull('d.product_variant_id');
            })
            ->selectRaw('a.id as adj_id, a.Ref as ref')
            ->selectRaw('COALESCE(CONCAT(a.date," ",IFNULL(a.time,"00:00:00")), a.created_at) as dt')
            ->selectRaw('w.name as warehouse')
            ->selectRaw('SUM(d.quantity) as qty')
            ->selectRaw('SUM(CASE WHEN d.type="add" THEN d.quantity ELSE -d.quantity END) as net_qty')
            ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * d.quantity), 0) as purchase_cost')
            ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * d.quantity), 0) as sale_price')
            ->groupBy('a.id', 'a.Ref', 'dt', 'w.name');

        // total rows (count groups)
        $totalRows = DB::table(DB::raw("({$tableBase->toSql()}) as t"))
            ->mergeBindings($tableBase->getQuery())
            ->count();

        $rows = (clone $tableBase)
            ->orderBy(in_array($sortField, $sortable, true) ? $sortField : 'dt', $sortType)
            ->when(!$showAll, fn ($q) => $q->offset($offset)->limit($perPage))
            ->get()
            ->map(function ($r) {
                return [
                    'adj_id' => (int) $r->adj_id,
                    'ref' => $r->ref,
                    'date' => Carbon::parse($r->dt)->format('Y-m-d H:i'),
                    'warehouse' => $r->warehouse,
                    'qty' => (float) $r->qty,
                    'net_qty' => (float) $r->net_qty,
                    'purchase_cost' => (float) $r->purchase_cost,
                    'sale_price' => (float) $r->sale_price,
                ];
            });

        return response()->json([
            'data' => [
                'kpis' => [
                    'adjustments_count' => (int) $kpi->adjustments_count,
                    'qty_added' => (float) $kpi->qty_added,
                    'qty_removed' => (float) $kpi->qty_removed,
                    'net_qty' => (float) $kpi->qty_added - (float) $kpi->qty_removed,
                ],
                'timeseries' => $timeseries,
                'byType' => $byType,
                'rows' => $rows,
                'totalRows' => $totalRows,
            ],
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * GET /report/expiry
     *
     * Pharmacy-mode expiry report. Returns paginated batches with filters and
     * KPIs per expiry bucket (expired / near / valid). Returns an empty-but-valid
     * payload if the pharmacy migration hasn't been run.
     */
    public function expiryReport(Request $request)
    {
        if (! Schema::hasTable('product_batches')) {
            return response()->json([
                'batches' => [],
                'totalRows' => 0,
                'warehouses' => [],
                'kpis' => ['expired' => 0, 'near' => 0, 'valid' => 0, 'expired_value' => 0, 'near_value' => 0],
                'expiry_warning_days' => 90,
                'supported' => false,
            ]);
        }

        $user = $request->user('api');
        if (! $user) {
            abort(401);
        }
        $perms = $user->roles()->with('permissions:id,name')->get()
            ->flatMap(function ($r) {
                return $r->permissions->pluck('name');
            })
            ->unique()
            ->values()
            ->all();
        $allowed = in_array('expiry_report', $perms, true)
            || in_array('view_batches', $perms, true)
            || in_array('batch_view', $perms, true);
        if (! $allowed) {
            abort(403, 'Permission denied: expiry_report');
        }

        $perPage = (int) ($request->input('limit', 10));
        if ($perPage === 0) {
            $perPage = 10;
        }
        $perPage = $perPage === -1 ? -1 : min(max($perPage, 1), 500);
        $page = max(1, (int) ($request->input('page', 1)));

        $sortField = (string) $request->input('SortField', 'expiry_date');
        $allowedSorts = ['expiry_date', 'batch_no', 'qty', 'status', 'id'];
        if (! in_array($sortField, $allowedSorts, true)) {
            $sortField = 'expiry_date';
        }
        $sortType = strtolower((string) $request->input('SortType', 'asc')) === 'desc' ? 'desc' : 'asc';

        $search = trim((string) $request->input('search', ''));
        $window = (string) $request->input('expiry_window', 'expired_or_near');
        $warehouseId = $request->input('warehouse_id');

        $warningDays = (int) (Setting::value('expiry_warning_days') ?? 90);
        $today = Carbon::today()->toDateString();
        $nearEnd = Carbon::today()->addDays(max(0, $warningDays))->toDateString();

        $accessibleWarehouseIds = null;
        if (! $user->is_all_warehouses) {
            $accessibleWarehouseIds = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->all();
        }

        $base = ProductBatch::query()
            ->with([
                'product:id,name,code,generic_name,strength,dosage_form',
                'variant:id,name,code',
                'warehouse:id,name',
            ])
            ->whereNull('product_batches.deleted_at')
            ->where('qty', '>', 0)
            ->where('status', '!=', 'written_off');

        if ($accessibleWarehouseIds !== null) {
            $base->whereIn('warehouse_id', $accessibleWarehouseIds);
        }
        if (! empty($warehouseId)) {
            $base->where('warehouse_id', (int) $warehouseId);
        }

        if ($window === 'expired') {
            $base->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $today);
        } elseif ($window === 'near') {
            $base->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', $today)
                ->whereDate('expiry_date', '<=', $nearEnd);
        } elseif ($window === 'valid') {
            $base->where(function ($q) use ($nearEnd) {
                $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>', $nearEnd);
            });
        } elseif ($window === 'expired_or_near') {
            $base->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $nearEnd);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $base->where(function ($q) use ($like) {
                $q->where('batch_no', 'like', $like)
                    ->orWhereHas('product', function ($pq) use ($like) {
                        $pq->where('name', 'like', $like)
                            ->orWhere('code', 'like', $like)
                            ->orWhere('generic_name', 'like', $like);
                    });
            });
        }

        $total = (clone $base)->count();

        $q = (clone $base)->orderBy($sortField, $sortType)->orderBy('id', 'asc');
        if ($perPage !== -1) {
            $q->offset(($page - 1) * $perPage)->limit($perPage);
        }
        $rows = $q->get();

        $batches = $rows->map(function ($b) use ($warningDays, $today) {
            $expiry = $b->expiry_date ? $b->expiry_date->format('Y-m-d') : null;
            $daysToExpiry = $expiry ? Carbon::parse($expiry)->diffInDays($today, false) * -1 : null;
            $bucket = 'valid';
            if ($expiry !== null) {
                if ($daysToExpiry < 0) {
                    $bucket = 'expired';
                } elseif ($daysToExpiry <= $warningDays) {
                    $bucket = 'near';
                }
            }
            $unitCost = $b->unit_cost !== null ? (float) $b->unit_cost : null;
            $value = $unitCost !== null ? (float) $b->qty * $unitCost : null;

            return [
                'id' => (int) $b->id,
                'batch_no' => (string) $b->batch_no,
                'product_id' => (int) $b->product_id,
                'product_name' => $b->product->name ?? '',
                'product_code' => $b->product->code ?? '',
                'generic_name' => $b->product->generic_name ?? '',
                'strength' => $b->product->strength ?? '',
                'dosage_form' => $b->product->dosage_form ?? '',
                'variant_name' => $b->variant->name ?? '',
                'warehouse_id' => (int) $b->warehouse_id,
                'warehouse_name' => $b->warehouse->name ?? '',
                'expiry_date' => $expiry,
                'mfg_date' => $b->mfg_date ? $b->mfg_date->format('Y-m-d') : null,
                'qty' => (float) $b->qty,
                'unit_cost' => $unitCost,
                'value' => $value,
                'status' => (string) $b->status,
                'days_to_expiry' => $daysToExpiry,
                'expiry_bucket' => $bucket,
            ];
        })->values();

        // KPI aggregation across the same access scope (ignoring expiry_window, search, sort)
        $kpiBase = ProductBatch::query()
            ->whereNull('product_batches.deleted_at')
            ->where('qty', '>', 0)
            ->where('status', '!=', 'written_off');
        if ($accessibleWarehouseIds !== null) {
            $kpiBase->whereIn('warehouse_id', $accessibleWarehouseIds);
        }
        if (! empty($warehouseId)) {
            $kpiBase->where('warehouse_id', (int) $warehouseId);
        }

        $expiredCount = (clone $kpiBase)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)->count();
        $nearCount = (clone $kpiBase)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $nearEnd)->count();
        $validCount = (clone $kpiBase)->where(function ($q) use ($nearEnd) {
            $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>', $nearEnd);
        })->count();

        $expiredValue = (float) (clone $kpiBase)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today)
            ->sum(DB::raw('COALESCE(unit_cost, 0) * qty'));
        $nearValue = (float) (clone $kpiBase)->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $nearEnd)
            ->sum(DB::raw('COALESCE(unit_cost, 0) * qty'));

        $warehouses = $accessibleWarehouseIds === null
            ? Warehouse::whereNull('deleted_at')->get(['id', 'name'])
            : Warehouse::whereNull('deleted_at')->whereIn('id', $accessibleWarehouseIds)->get(['id', 'name']);

        return response()->json([
            'batches' => $batches,
            'totalRows' => $total,
            'warehouses' => $warehouses,
            'kpis' => [
                'expired' => $expiredCount,
                'near' => $nearCount,
                'valid' => $validCount,
                'expired_value' => round($expiredValue, 2),
                'near_value' => round($nearValue, 2),
            ],
            'expiry_warning_days' => $warningDays,
            'supported' => true,
        ]);
    }
}
