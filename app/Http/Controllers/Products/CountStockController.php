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
 * Stock-count sheets: list, generate and download.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class CountStockController extends BaseController
{
    // ----------------- count_stock_list

    public function count_stock_list(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'count_stock', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $helpers = new helpers;

        $user_auth = $request->user('api');
        $count_stock = CountStock::whereNull('deleted_at')
            ->with(['warehouse', 'user', 'category'])
            // Branch users only see their own branches' sheets.
            ->when(! $user_auth->is_all_warehouses, function ($query) use ($user_auth) {
                $query->whereIn('warehouse_id', UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id'));
            })
            ->where(function ($query) use ($request) {
                $query->when($request->filled('search'), function ($query) use ($request) {
                    $search = $request->search;

                    $query->whereHas('warehouse', function ($q) use ($search) {
                        $q->where('name', 'LIKE', "%{$search}%");
                    })->orWhereHas('category', function ($q) use ($search) {
                        $q->where('name', 'LIKE', "%{$search}%");
                    });
                });
            });
        $totalRows = $count_stock->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $stocks = $count_stock->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        $data = [];

        foreach ($stocks as $stock) {

            $item['id'] = $stock->id;
            $item['date'] = $stock->date;
            $item['warehouse_name'] = $stock['warehouse']->name;
            $item['category_name'] = $stock['category'] ? $stock['category']->name : '---';
            $item['file_stock'] = $stock->file_stock;

            $data[] = $item;
        }

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $categories = Category::where('deleted_at', '=', null)->get(['id', 'name']);

        return response()->json([
            'totalRows' => $totalRows,
            'stocks' => $data,
            'warehouses' => $warehouses,
            'categories' => $categories,
        ]);
    }

    // ----------------- store_count_stock

    public function store_count_stock(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'count_stock', Product::class);

        $request->validate([
            'date' => 'required',
            'warehouse_id' => 'required',
        ]);
        // The sheet lists every quantity in the branch.
        WarehouseAccess::authorize($request->user('api'), $request->warehouse_id);

        $products = product_warehouse::join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->where('product_warehouse.deleted_at', '=', null)
            ->where('product_warehouse.warehouse_id', '=', $request->warehouse_id)
            ->when($request->filled('category_id'), function ($query) use ($request) {
                $query->where('products.category_id', $request->category_id);
            })
            ->select(
                'product_warehouse.product_id as productID',
                'products.name',
                'product_warehouse.product_variant_id as productVariantID',
                'product_warehouse.qte'
            )
            ->get();

        $stock = [];
        $incorrect_stock = [];

        foreach ($products as $product) {

            if ($product->productVariantID) {
                $variant = ProductVariant::where('product_id', $product->productID)->where('id', $product->productVariantID)->first();
                $item['product_name'] = $variant->name.'-'.$product->name;
            } else {
                $item['product_name'] = $product->name;
            }

            $item['quantity'] = $product->qte === 0.0 ? '0' : $product->qte;

            $stock[] = $item;
        }

        // Create an instance of StockExport with the warehouse name
        $stockExport = new StockExport($stock);

        // Private folder + random name; served only by download_count_stock().
        $excelFileName = CountStockFiles::newName();
        CountStockFiles::write($excelFileName, Excel::raw($stockExport, \Maatwebsite\Excel\Excel::XLSX));

        // Save the file name in the count_stock table
        CountStock::create([
            'date' => $request->date,
            'warehouse_id' => $request->warehouse_id,
            'category_id' => $request->category_id,
            'user_id' => Auth::user()->id,
            'file_stock' => $excelFileName,
        ]);

        return response()->json(['success' => true]);

    }

    // ----------------- download_count_stock

    public function download_count_stock(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'count_stock', Product::class);

        $sheet = CountStock::whereNull('deleted_at')->findOrFail($id);
        $user = $request->user('api');
        abort_unless($user->is_all_warehouses || WarehouseAccess::allows($user, $sheet->warehouse_id), 403, __('inventory.warehouse_denied'));

        $path = CountStockFiles::resolve((string) $sheet->file_stock);
        abort_unless($path, 404);

        return response()->download($path, 'count_stock_'.$sheet->id.'_'.$sheet->date.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
