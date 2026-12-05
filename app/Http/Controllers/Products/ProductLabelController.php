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
 * Barcode label page data and direct (raw TSPL) label printing.
 *
 * Moved verbatim from ProductsController, which keeps thin delegating actions
 * so the routes and their names stay unchanged.
 */
class ProductLabelController extends BaseController
{
    // ---------------- Show Elements Barcode ---------------\\

    public function Get_element_barcode(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'barcode', Product::class);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        $setting = Setting::where('deleted_at', '=', null)->first();
        $label_settings = $setting && $setting->barcode_label_settings
            ? json_decode($setting->barcode_label_settings, true) : null;

        $posSetting = \App\Models\PosSetting::where('deleted_at', '=', null)->first();

        return response()->json([
            'warehouses' => $warehouses,
            'barcode_label_settings' => is_array($label_settings) ? $label_settings : null,
            'label_printer_enabled' => (bool) ($posSetting->label_printer_enabled ?? false),
        ]);

    }

    // ---------------- Direct label printing (raw TSPL, no browser dialog) ---------------\\

    public function Print_Labels_Direct(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'barcode', Product::class);

        $request->validate([
            'labels' => 'required|array|min:1|max:200',
            'labels.*.barcode' => 'nullable|string|max:64',
            'labels.*.name' => 'nullable|string|max:255',
            'labels.*.Net_price' => 'nullable',
            'labels.*.Type_barcode' => 'nullable|string|max:20',
            'labels.*.qte' => 'nullable|integer|min:1|max:1000',
            'design' => 'required|array',
        ]);

        $posSetting = \App\Models\PosSetting::where('deleted_at', '=', null)->first();
        if (! $posSetting || ! $posSetting->label_printer_enabled) {
            return response()->json(['success' => false, 'configured' => false,
                'message' => 'Direct label printing is not enabled.'], 422);
        }

        $payload = (new \App\Services\TsplLabelService())
            ->build($request->input('labels'), $request->input('design'), $posSetting);
        $result = (new \App\Services\LabelPrinterTransport())->send($posSetting, $payload);

        if (! $result['ok']) {
            return response()->json(['success' => false, 'configured' => true,
                'message' => $result['message']], 502);
        }
        return response()->json(['success' => true, 'message' => $result['message']]);
    }
}
