<?php

namespace App\Http\Controllers;

use App\Models\Adjustment;
use App\Models\AdjustmentDetail;
use App\Models\CombinedProduct;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Services\BatchService;
use App\Services\Inventory\StockBatch;
use App\Services\Inventory\WarehouseAccess;
use App\utils\helpers;
use ArPHP\I18N\Arabic;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PDF;

class AdjustmentController extends BaseController
{
    // ------------ Show All Adjustement  -----------\\

    public function index(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Adjustment::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $is_all_warehouses = $user->is_all_warehouses;
        // If the user is restricted, fetch their assigned warehouse IDs once and reuse below.
        if (! $is_all_warehouses) {
            $warehouse_ids = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $helpers = new helpers;
        // Filter fields With Params to retrieve
        $columns = [0 => 'Ref', 1 => 'warehouse_id', 2 => 'date'];
        $param = [0 => 'like', 1 => '=', 2 => '='];
        $data = [];

        // Check If User Has Permission View  All Records
        $Adjustments = Adjustment::with('warehouse')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            });
        if (! $is_all_warehouses) {
            $Adjustments->whereIn('warehouse_id', $warehouse_ids);
        }

        // Multiple Filter
        $Filtred = $helpers->filter($Adjustments, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });
        $totalRows = $Filtred->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $Adjustments = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($Adjustments as $Adjustment) {
            $item['id'] = $Adjustment->id;
            $item['date'] = $Adjustment['date'].' '.$Adjustment['time'];
            $item['Ref'] = $Adjustment->Ref;
            $item['warehouse_name'] = $Adjustment['warehouse']->name;
            $item['items'] = $Adjustment->items;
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

        return response()->json([
            'adjustments' => $data,
            'totalRows' => $totalRows,
            'warehouses' => $warehouses,
        ]);

    }

    // ------------ Store New Adjustement -----------\\

    public function store(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'create', Adjustment::class);

        $this->validateAdjustment($request);
        WarehouseAccess::authorize($request->user('api'), $request->warehouse_id);

        \DB::transaction(function () use ($request) {
            $order = new Adjustment;
            $order->date = $request->date;
            $order->time = now()->toTimeString();
            $order->Ref = $this->getNumberOrder();
            $order->warehouse_id = $request->warehouse_id;
            $order->notes = $request->notes;
            $order->items = count($request['details']);
            $order->user_id = Auth::user()->id;
            $order->save();

            $data = $request['details'];
            $persistedDetails = [];
            foreach ($data as $key => $value) {
                $persistedDetails[$key] = AdjustmentDetail::create([
                    'adjustment_id' => $order->id,
                    'quantity' => $value['quantity'],
                    'product_id' => $value['product_id'],
                    'product_variant_id' => $value['product_variant_id'] ?? null,
                    'type' => $value['type'],
                ]);
            }

            // Stock through StockService (locked, ledger); a "sub" line that
            // would leave the branch below zero is refused.
            $stock = new StockBatch('adjustment', $order->id);
            $this->addAdjustmentStock($stock, (int) $order->warehouse_id, $persistedDetails, +1);
            $stock->apply(['reason' => 'create']);
            \App\Services\AuditLog::record('adjustment.create', $order, ['after' => ['notes' => $order->notes, 'lines' => array_map(fn ($l) => ($l['type'] ?? '').' '.$l['product_id'].':'.($l['product_variant_id'] ?? 0).' × '.$l['quantity'], array_values((array) $data))]]);

            // Pharmacy: apply per-batch movements alongside the warehouse-stock changes
            // we just made above so the per-batch ledger stays in sync.
            $batchService = app(BatchService::class);
            if ($batchService->isSupported()) {
                $batchService->applyForAdjustmentWithAutoFallback(
                    $order,
                    array_values($data),
                    $persistedDetails
                );
            }
        }, 10);

        return response()->json(['success' => true]);
    }

    /**
     * Lines: a product (a colour/size product needs its variant), a quantity
     * above zero and a type "add" or "sub".
     */
    private function validateAdjustment(Request $request): void
    {
        $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'details' => ['required', 'array', 'min:1'],
            'details.*.product_id' => ['required', 'integer'],
            'details.*.quantity' => ['required', 'numeric', 'gt:0'],
            'details.*.type' => ['required', 'in:add,sub'],
            'details.*.product_variant_id' => [function ($attribute, $value, $fail) use ($request) {
                $index = (int) explode('.', $attribute)[1];
                $productId = $request->input("details.{$index}.product_id");
                if (! $value && Product::whereKey($productId)->value('type') === 'is_variant') {
                    $fail('Choose the colour/size of the product.');
                }
            }],
        ], [
            'warehouse_id.required' => 'Warehouse is required',
        ]);
    }

    /**
     * Queue the stock effect of adjustment lines ($sign -1 undoes them).
     * "add" raises the item, "sub" lowers it. For a combo, "add" means
     * assembling it: its components go down by their recipe quantity and the
     * combo itself goes up ("sub" the other way round).
     */
    private function addAdjustmentStock(StockBatch $stock, int $warehouseId, iterable $lines, int $sign): void
    {
        foreach ($lines as $line) {
            $qty = (float) $line['quantity'] * ($line['type'] == 'add' ? 1 : -1) * $sign;
            $productId = (int) $line['product_id'];
            $variantId = $line['product_variant_id'] ?? null;
            if (! $variantId && Product::whereKey($productId)->value('type') === 'is_combo') {
                foreach (CombinedProduct::where('product_id', $productId)->get() as $component) {
                    $stock->add($warehouseId, (int) $component->combined_product_id, null, -$qty * (float) $component->quantity);
                }
            }
            $stock->add($warehouseId, $productId, $variantId, $qty);
        }
    }

    /** Warehouse + own-record checks before a stored adjustment is changed. */
    private function authorizeAdjustmentChange(Request $request, Adjustment $adjustment): void
    {
        WarehouseAccess::authorize($request->user('api'), $adjustment->warehouse_id);
        if (! $request->user('api')->hasRecordView()) {
            $this->authorizeForUser($request->user('api'), 'check_record', $adjustment);
        }
    }

    // ------------ function show -----------\\

    public function show($id)
    {
        //

    }

    // --------------- Update Adjustment ----------------------\\

    public function update(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Adjustment::class);

        $this->validateAdjustment($request);
        $this->authorizeAdjustmentChange($request, Adjustment::whereNull('deleted_at')->findOrFail($id));
        WarehouseAccess::authorize($request->user('api'), $request->warehouse_id);

        \DB::transaction(function () use ($request, $id) {
            $current_adjustment = Adjustment::whereNull('deleted_at')->lockForUpdate()->findOrFail($id);
            $oldWarehouseId = (int) $current_adjustment->warehouse_id;

            $old_adjustment_details = AdjustmentDetail::where('adjustment_id', $id)->get();
            $new_adjustment_details = $request['details'];
            $length = count($new_adjustment_details);

            // Get Ids for new Details
            $new_products_id = [];
            foreach ($new_adjustment_details as $new_detail) {
                $new_products_id[] = $new_detail['id'] ?? 0;
            }

            // Pharmacy: reverse old batch movements before re-touching warehouse stock
            // so the per-batch ledger ends up consistent.
            $batchService = app(BatchService::class);
            if ($batchService->isSupported()) {
                $batchService->reverseForAdjustmentDetails($old_adjustment_details);
            }

            $old_products_id = $old_adjustment_details->pluck('id')->all();
            foreach ($old_adjustment_details as $old_detail) {
                if (! in_array($old_detail->id, $new_products_id)) {
                    $old_detail->delete();
                }
            }

            // Update Data with New request
            $newPersistedDetails = [];
            foreach ($new_adjustment_details as $key => $product_detail) {
                $orderDetails['adjustment_id'] = $id;
                $orderDetails['quantity'] = $product_detail['quantity'];
                $orderDetails['product_id'] = $product_detail['product_id'];
                $orderDetails['product_variant_id'] = $product_detail['product_variant_id'] ?? null;
                $orderDetails['type'] = $product_detail['type'];

                if (! in_array($product_detail['id'] ?? 0, $old_products_id)) {
                    $persistedDetail = AdjustmentDetail::Create($orderDetails);
                } else {
                    AdjustmentDetail::where('id', $product_detail['id'])->update($orderDetails);
                    $persistedDetail = AdjustmentDetail::find($product_detail['id']);
                }
                $newPersistedDetails[$key] = $persistedDetail;
            }

            // Stock: undo the stored lines (old warehouse), apply the new ones
            // (new warehouse); netted per item and refused below zero.
            $stock = new StockBatch('adjustment', (int) $id);
            $this->addAdjustmentStock($stock, $oldWarehouseId, $old_adjustment_details, -1);
            $this->addAdjustmentStock($stock, (int) $request['warehouse_id'], $newPersistedDetails, +1);
            $stock->apply(['reason' => 'edit']);

            // Pharmacy: re-apply per-batch movements now that AdjustmentDetail rows exist.
            if ($batchService->isSupported()) {
                $alignedInput = [];
                $alignedPersisted = [];
                foreach ($new_adjustment_details as $key => $product_detail) {
                    if (isset($newPersistedDetails[$key])) {
                        $alignedInput[] = $product_detail;
                        $alignedPersisted[] = $newPersistedDetails[$key];
                    }
                }
                $current_adjustment->warehouse_id = (int) $request['warehouse_id'];
                $batchService->applyForAdjustmentWithAutoFallback(
                    $current_adjustment,
                    $alignedInput,
                    $alignedPersisted
                );
            }

            $current_adjustment->update([
                'warehouse_id' => $request['warehouse_id'],
                'notes' => $request['notes'],
                'date' => $request['date'],
                'items' => $length,
            ]);

        }, 10);

        return response()->json(['success' => true]);
    }

    // ------------ Delete Adjustement -----------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Adjustment::class);

        // The warehouse check used to `return response()->json(.., 403)` from
        // inside the transaction closure, which was ignored.
        $this->authorizeAdjustmentChange($request, Adjustment::whereNull('deleted_at')->findOrFail($id));

        \DB::transaction(function () use ($id) {
            $current_adjustment = Adjustment::whereNull('deleted_at')->lockForUpdate()->findOrFail($id);
            $old_adjustment_details = AdjustmentDetail::where('adjustment_id', $id)->get();

            // Pharmacy: reverse batch movements before warehouse-stock reversal so the
            // per-batch ledger mirrors the warehouse change.
            $batchService = app(BatchService::class);
            if ($batchService->isSupported()) {
                $batchService->reverseForAdjustmentDetails($old_adjustment_details);
            }

            // Undo the lines; removing an "add" whose goods were sold since is
            // refused rather than leaving the branch below zero.
            $stock = new StockBatch('adjustment', (int) $id);
            $this->addAdjustmentStock($stock, (int) $current_adjustment->warehouse_id, $old_adjustment_details, -1);
            $stock->apply(['reason' => 'delete']);
            \App\Services\AuditLog::record('adjustment.delete', $current_adjustment, ['before' => ['lines' => $old_adjustment_details->map(fn ($l) => $l->type.' '.$l->product_id.':'.($l->product_variant_id ?? 0).' × '.(float) $l->quantity)->all()]]);

            $current_adjustment->details()->delete();

            $current_adjustment->update([
                'deleted_at' => Carbon::now(),
            ]);

        }, 10);

        return response()->json(['success' => true], 200);
    }

    // ------------ Reference Number of Adjustement  -----------\\

    public function getNumberOrder()
    {
        // Get prefix from settings, fallback to 'AD' if not set
        $setting = \App\Models\Setting::where('deleted_at', '=', null)->first();
        $prefix = !empty($setting->adjustment_prefix) ? $setting->adjustment_prefix : 'AD';
        
        // Get the last adjustment with a reference that starts with the prefix
        $last = DB::table('adjustments')
            ->where('Ref', 'like', $prefix.'_%')
            ->latest('id')
            ->first();

        if ($last) {
            $item = $last->Ref;
            $nwMsg = explode('_', $item);
            
            // Ensure valid structure before processing
            if (isset($nwMsg[1]) && is_numeric($nwMsg[1])) {
                $inMsg = $nwMsg[1] + 1;
                $code = $nwMsg[0].'_'.str_pad($inMsg, 4, '0', STR_PAD_LEFT);
            } else {
                $code = $prefix.'_0001'; // Fallback if reference is corrupted
            }
        } else {
            $code = $prefix.'_0001';
        }

        return $code;

    }

    // ------ batches_for_adjustment ---------------\\
    //
    // Mirrors SalesController@batches_for_sale but authorizes against the
    // Adjustment policy so adjustment users (without Sales_create) can use
    // the picker.

    public function batches_for_adjustment(Request $request, $product_id, $warehouse_id, $variant_id = null)
    {
        $this->authorizeForUser($request->user('api'), 'create', Adjustment::class);

        $productId = (int) $product_id;
        $warehouseId = (int) $warehouse_id;
        $variantId = ($variant_id !== null && $variant_id !== '' && $variant_id !== 'null' && (int) $variant_id > 0)
            ? (int) $variant_id
            : null;

        $batchService = app(BatchService::class);

        return response()->json([
            'supported' => $batchService->isSupported(),
            'batches' => $batchService->availableBatchesForSale($productId, $variantId, $warehouseId),
        ]);
    }

    // ---------------- Show Form Create Adjustment ---------------\\

    public function create(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Adjustment::class);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json(['warehouses' => $warehouses]);
    }

    // -------------Show Form Edit Adjustment-----------\\

    public function edit(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Adjustment::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $Adjustment_data = Adjustment::with('details.product')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        /**
         * Warehouses restriction
         * Allow if:
         * - user has access to all warehouses (is_all_warehouses = 1)
         * - OR sale warehouse_id is in user's assigned warehouses
        */
        $user_auth = auth()->user();

        if (! $user_auth->is_all_warehouses) {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)
                ->pluck('warehouse_id')
                ->toArray();

            if (empty($Adjustment_data->warehouse_id) || ! in_array($Adjustment_data->warehouse_id, $warehouses_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not allowed to access this sale (warehouse restriction).',
                ], 403);
            }
        }

        $details = [];
        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === Adjustment->id
            $this->authorizeForUser($request->user('api'), 'check_record', $Adjustment_data);
        }

        if ($Adjustment_data->warehouse_id) {
            if (Warehouse::where('id', $Adjustment_data->warehouse_id)
                ->where('deleted_at', '=', null)
                ->first()) {
                $adjustment['warehouse_id'] = $Adjustment_data->warehouse_id;
            } else {
                $adjustment['warehouse_id'] = '';
            }
        } else {
            $adjustment['warehouse_id'] = '';
        }

        $adjustment['notes'] = $Adjustment_data->notes;
        $adjustment['date'] = $Adjustment_data->date;

        $batchesByDetail = app(BatchService::class)->batchesForAdjustmentDetails($Adjustment_data['details']);

        $detail_id = 0;
        foreach ($Adjustment_data['details'] as $detail) {

            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('warehouse_id', $Adjustment_data->warehouse_id)
                    ->first();

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $data['id'] = $detail->id;
                $data['detail_id'] = $detail_id += 1;
                $data['quantity'] = $detail->quantity;
                $data['product_id'] = $detail->product_id;
                $data['product_variant_id'] = $detail->product_variant_id;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];
                $data['current'] = $item_product ? $item_product->qte : 0;
                $data['type'] = $detail->type;
                $data['unit'] = $detail['product']['unit']->ShortName;
                $item_product ? $data['del'] = 0 : $data['del'] = 1;

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)
                    ->where('warehouse_id', $Adjustment_data->warehouse_id)
                    ->where('product_variant_id', '=', null)
                    ->first();

                $data['id'] = $detail->id;
                $data['detail_id'] = $detail_id += 1;
                $data['quantity'] = $detail->quantity;
                $data['product_id'] = $detail->product_id;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
                $data['current'] = $item_product ? $item_product->qte : 0;
                $data['type'] = $detail->type;
                $data['unit'] = $detail['product']['unit']->ShortName;
                $item_product ? $data['del'] = 0 : $data['del'] = 1;
            }

            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);
            $data['batches'] = $batchesByDetail[(int) $detail->id] ?? [];

            $details[] = $data;
        }

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json([
            'details' => $details,
            'adjustment' => $adjustment,
            'warehouses' => $warehouses,
        ]);
    }

    // ---------------- Get Details Adjustment-----------------\\

    public function Adjustment_detail(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', Adjustment::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $Adjustment_data = Adjustment::with('details.product.unit', 'warehouse')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);
        $details = [];
        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === Adjustment->id
            $this->authorizeForUser($request->user('api'), 'check_record', $Adjustment_data);
        }

        $batchesByDetail = app(BatchService::class)->batchesForAdjustmentDetails($Adjustment_data['details']);

        $createdBy = User::where('id', $Adjustment_data->user_id)->value('username');

        $Adjustment['id'] = $Adjustment_data->id;
        $Adjustment['Ref'] = $Adjustment_data->Ref;
        $Adjustment['date'] = $Adjustment_data->date.' '.$Adjustment_data->time;
        $Adjustment['note'] = $Adjustment_data->notes;
        $Adjustment['warehouse'] = $Adjustment_data['warehouse']->name;
        $Adjustment['items'] = (int) ($Adjustment_data->items ?? count($Adjustment_data['details']));
        $Adjustment['created_by'] = $createdBy ?? '';
        $Adjustment['created_at'] = $Adjustment_data->created_at ? $Adjustment_data->created_at->format('Y-m-d H:i:s') : null;

        foreach ($Adjustment_data['details'] as $detail) {
            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)
                    ->first();

                $data['quantity'] = $detail->quantity;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];
                $data['unit'] = $detail['product']['unit']->ShortName;
                $data['type'] = $detail->type;

            } else {

                $data['quantity'] = $detail->quantity;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
                $data['type'] = $detail->type;
                $data['unit'] = $detail['product']['unit']->ShortName;
            }

            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);
            $data['batches'] = $batchesByDetail[(int) $detail->id] ?? [];

            $details[] = $data;
        }

        return response()->json([
            'details' => $details,
            'adjustment' => $Adjustment,
        ]);
    }

    // -------------- adjustment_pdf -----------\\

    public function adjustment_pdf(Request $request, $id)
    {
        $details = [];
        $helpers = new helpers;
        $adjustment_data = Adjustment::with('details.product.unit')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $batchesByDetail = app(BatchService::class)->batchesForAdjustmentDetails($adjustment_data['details']);

        $adjustment['warehouse_name'] = $adjustment_data['warehouse']->name;
        $adjustment['Ref'] = $adjustment_data->Ref;
        $adjustment['date'] = $adjustment_data->date.' '.$adjustment_data->time;

        $detail_id = 0;
        foreach ($adjustment_data['details'] as $detail) {

            $data['detail_id'] = $detail_id += 1;

            $unitCost = (float) ($detail['product']['cost'] ?? 0);
            $unitPrice = (float) ($detail['product']['price'] ?? 0);

            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)
                    ->first();

                $data['quantity'] = $detail->type == 'add' ? '+'.' '.number_format($detail->quantity, 2, '.', '') : '-'.' '.number_format($detail->quantity, 2, '.', '');
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];
                $data['unit'] = $detail['product']['unit']->ShortName;

                if ($productsVariants) {
                    $unitCost = (float) ($productsVariants->cost ?? $unitCost);
                    $unitPrice = (float) ($productsVariants->price ?? $unitPrice);
                }

            } else {

                $data['quantity'] = $detail->type == 'add' ? '+'.' '.number_format($detail->quantity, 2, '.', '') : '-'.' '.number_format($detail->quantity, 2, '.', '');
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
                $data['unit'] = $detail['product']['unit']->ShortName;
            }

            $qty = (float) $detail->quantity;
            $data['purchase_cost'] = $unitCost * $qty;
            $data['sale_price'] = $unitPrice * $qty;

            $data['type'] = $detail->type;
            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);
            $data['batches'] = $batchesByDetail[(int) $detail->id] ?? [];

            $details[] = $data;
        }

        $settings = Setting::where('deleted_at', '=', null)->first();
        $symbol = $helpers->Get_Currency_Code();

        $Html = view('pdf.adjustment_pdf', [
            'symbol' => $symbol,
            'setting' => $settings,
            'adjustment' => $adjustment,
            'details' => $details,
        ])->render();

        $arabic = new Arabic;
        $p = $arabic->arIdentify($Html);

        for ($i = count($p) - 1; $i >= 0; $i -= 2) {
            $utf8ar = $arabic->utf8Glyphs(substr($Html, $p[$i - 1], $p[$i] - $p[$i - 1]));
            $Html = substr_replace($Html, $utf8ar, $p[$i - 1], $p[$i] - $p[$i - 1]);
        }

        $pdf = PDF::loadHTML($Html);

        return $pdf->download('Adjustment.pdf');

    }
}
