<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\PaymentSaleReturns;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Services\BatchService;
use App\Services\SaleReturnRules;
use App\Services\SaleStock;
use App\Services\SerialNumberService;
use App\utils\helpers;
use ArPHP\I18N\Arabic;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PDF;

class SalesReturnController extends BaseController
{
    // ------------ GET ALL Sale Return--------------\\

    public function index(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', SaleReturn::class);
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
        $param = [
            0 => 'like',
            1 => 'like',
            2 => '=',
            3 => 'like',
            4 => '=',
            5 => '=',
            6 => '=',
        ];
        $columns = [
            0 => 'Ref',
            1 => 'statut',
            2 => 'client_id',
            3 => 'payment_statut',
            4 => 'warehouse_id',
            5 => 'date',
            6 => 'sale_id',
        ];
        $data = [];

        // Check If User Has Permission View  All Records
        $SaleReturn = SaleReturn::with('sale', 'facture', 'client', 'warehouse')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            });

        if (! $is_all_warehouses) {
            $SaleReturn->whereIn('warehouse_id', $warehouse_ids);
        }

        // Multiple Filter
        $Filtred = $helpers->filter($SaleReturn, $columns, $param, $request)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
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
        $SaleReturn = $Filtred->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($SaleReturn as $Sale_Return) {

            $item['id'] = $Sale_Return->id;
            $item['date'] = $Sale_Return['date'].' '.$Sale_Return['time'];
            $item['Ref'] = $Sale_Return->Ref;
            $item['discount'] = $Sale_Return->discount;
            $item['shipping'] = $Sale_Return->shipping;
            $item['statut'] = $Sale_Return->statut;
            $item['qte_retturn'] = $Sale_Return->qte_retour;
            $item['warehouse_name'] = $Sale_Return['warehouse']->name;
            $item['sale_ref'] = $Sale_Return['sale'] ? $Sale_Return['sale']->Ref : '---';
            $item['sale_id'] = $Sale_Return['sale'] ? $Sale_Return['sale']->id : null;
            $item['client_id'] = $Sale_Return['client']->id;
            $item['client_name'] = $Sale_Return['client']->name;
            $item['client_email'] = $Sale_Return['client']->email;
            $item['client_tele'] = $Sale_Return['client']->phone;
            $item['client_code'] = $Sale_Return['client']->code;
            $item['client_adr'] = $Sale_Return['client']->adresse;
            $item['GrandTotal'] = number_format($Sale_Return['GrandTotal'], helpers::price_decimals(), '.', '');
            $item['paid_amount'] = number_format($Sale_Return['paid_amount'], helpers::price_decimals(), '.', '');
            $item['due'] = number_format($item['GrandTotal'] - $item['paid_amount'], helpers::price_decimals(), '.', '');
            $item['payment_status'] = $Sale_Return['payment_statut'];

            $data[] = $item;
        }

        $customers = client::where('deleted_at', '=', null)->get(['id', 'name']);
        $sales = Sale::where('deleted_at', '=', null)->get(['id', 'Ref']);
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id', 'account_name']);
        $payment_methods = PaymentMethod::whereNull('deleted_at')->get(['id', 'name']);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sale_Return' => $data,
            'customers' => $customers,
            'warehouses' => $warehouses,
            'sales' => $sales,
            'accounts' => $accounts,
            'payment_methods' => $payment_methods,
        ]);

    }

    // ------------ Store new Sale Return --------------\\

    public function store(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', SaleReturn::class);

        request()->validate([
            'client_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'statut' => 'required',
            'sale_id' => 'nullable|integer',
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|integer',
            'details.*.quantity' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0',
            'shipping' => 'nullable|numeric|min:0',
        ]);
        $lines = array_values(array_filter((array) $request->details, fn ($line) => (float) ($line['quantity'] ?? 0) > 0));
        if ($lines === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['details' => app()->getLocale() === 'en'
                ? 'Enter a return quantity for at least one item.' : 'أدخل كمية مرتجع لصنف واحد على الأقل.']);
        }

        $order = \DB::transaction(function () use ($request, $lines) {
            // The sale row is locked so two returns of the same sale are checked
            // one after the other against what is still returnable.
            $sale = $request->filled('sale_id')
                ? Sale::whereKey((int) $request->sale_id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail()
                : null;
            $calc = app(SaleReturnRules::class)->compute($sale, $lines, $request->only(['discount', 'tax_rate', 'shipping']));

            $order = new SaleReturn;

            $order->date = $request->date;
            $order->time = now()->toTimeString();
            $order->Ref = $this->getNumberOrder();
            $order->client_id = $sale ? $sale->client_id : $request->client_id;
            $order->sale_id = $sale?->id;
            $order->warehouse_id = $sale ? $sale->warehouse_id : $request->warehouse_id;
            $order->tax_rate = $request->tax_rate;
            $order->TaxNet = $calc['TaxNet'];
            $order->discount = $request->discount;
            $order->shipping = $request->shipping;
            $order->GrandTotal = $calc['GrandTotal'];
            $order->statut = $request->statut;
            $order->payment_statut = 'unpaid';
            $order->notes = $request->notes;
            $order->user_id = Auth::user()->id;

            $order->save();

            // Loyalty: take back the points earned on the returned pieces.
            if ($sale && $calc['points'] > 0 && $request->statut == 'received') {
                $client = Client::whereKey($order->client_id)->lockForUpdate()->first();
                $take = $client ? min($calc['points'], max((float) $client->points, 0)) : 0;
                if ($take > 0) {
                    $client->decrement('points', $take);
                    $order->forceFill(['points_reversed' => $take])->save();
                }
            }

            $data = $lines;
            $persistedDetails = [];
            foreach ($data as $key => $value) {
                // Multi-Pack Selling: a selected pack multiplies the base-unit
                // restock. Defaults to 1 so non-pack returns are unchanged.
                $packMultiplier = isset($value['pack_multiplier']) && (float) $value['pack_multiplier'] > 0
                    ? (float) $value['pack_multiplier'] : 1;

                $persistedDetails[$key] = SaleReturnDetails::create([
                    'sale_return_id' => $order->id,
                    'quantity' => $value['quantity'],
                    'price' => $value['Unit_price'],
                    'sale_unit_id' => $value['sale_unit_id'],
                    'TaxNet' => $value['tax_percent'],
                    'tax_method' => $value['tax_method'],
                    'discount' => $value['discount'],
                    'discount_method' => $value['discount_Method'],
                    'product_id' => $value['product_id'],
                    'product_variant_id' => SaleStock::variantId($value['product_variant_id'] ?? null),
                    'total' => $calc['lines'][$key],
                    'imei_number' => $value['imei_number'] ?? null,
                    'product_pack_id' => isset($value['product_pack_id']) && $value['product_pack_id'] ? (int) $value['product_pack_id'] : null,
                    'pack_multiplier' => $packMultiplier,
                    'pack_name' => $value['pack_name'] ?? null,
                ]);

            }

            if ($order->statut == 'received') {
                app(SaleStock::class)->move((int) $order->warehouse_id, $data, 1, 'sale_return', $order->id);
            }

            // Pharmacy: credit batches when the return is received (mirror sale flow inversely).
            if ($order->statut == 'received') {
                $batchService = app(BatchService::class);
                if ($batchService->isSupported()) {
                    $batchService->applyForSaleReturnWithAutoFallback(
                        $order,
                        array_values($data),
                        $persistedDetails
                    );
                }
            }

            // Serial / IMEI: return selected serials back to available stock.
            if ($order->statut == 'received') {
                $serialService = app(SerialNumberService::class);
                if ($serialService->isSupported()) {
                    $serialService->applyForSaleReturn($order, $data, $persistedDetails);
                }
            }

            return $order;
        }, 10);

        // id + server total: the POS refunds exactly this amount.
        return response()->json(['success' => true, 'id' => $order->id, 'GrandTotal' => (float) $order->GrandTotal]);
    }

    // ------------ Update Return Sale--------------\\

    public function update(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', SaleReturn::class);
        app(\App\Services\CashRegisterService::class)->assertReturnMutable((int) $id);

        request()->validate([
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|integer',
            'details.*.quantity' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0',
            'shipping' => 'nullable|numeric|min:0',
        ]);

        \DB::transaction(function () use ($request, $id) {
            $user = Auth::user();
            // New way: Check user's record_view field (user-level boolean)
            // Backward compatibility: If record_view is null, fall back to role permission check
            $view_records = $user->hasRecordView();
            $current_SaleReturn = SaleReturn::findOrFail($id);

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

                if (empty($current_SaleReturn->warehouse_id) || ! in_array($current_SaleReturn->warehouse_id, $warehouses_id)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not allowed to access this sale (warehouse restriction).',
                    ], 403);
                }
            }

            // Check If User Has Permission view All Records
            if (! $view_records) {
                // Check If User->id === SaleReturn->id
                $this->authorizeForUser($request->user('api'), 'check_record', $current_SaleReturn);
            }
            $old_return_details = SaleReturnDetails::where('sale_return_id', $id)->get();
            $new_return_details = array_values((array) $request['details']);

            // Quantities and amounts against the original sale (locked), not counting this return.
            $sale = $current_SaleReturn->sale_id
                ? Sale::whereKey($current_SaleReturn->sale_id)->lockForUpdate()->first()
                : null;
            $calc = app(SaleReturnRules::class)->compute($sale, $new_return_details, $request->only(['discount', 'tax_rate', 'shipping']), (int) $id);

            // Loyalty: give back what this return took, then take the new amount.
            $client = Client::whereKey($current_SaleReturn->client_id)->lockForUpdate()->first();
            if ($client && (float) $current_SaleReturn->points_reversed > 0) {
                $client->increment('points', (float) $current_SaleReturn->points_reversed);
                $client->refresh();
            }
            $pointsTaken = 0.0;
            if ($client && $calc['points'] > 0 && $request['statut'] == 'received') {
                $pointsTaken = min($calc['points'], max((float) $client->points, 0));
                if ($pointsTaken > 0) {
                    $client->decrement('points', $pointsTaken);
                }
            }
            $current_SaleReturn->forceFill(['points_reversed' => $pointsTaken]);
            $length = count($new_return_details);

            // Get Ids details
            $new_products_id = [];
            foreach ($new_return_details as $new_detail) {
                $new_products_id[] = $new_detail['id'];
            }

            // Pharmacy: reverse old batch credits (subtract qty back from product_batches)
            // before we touch warehouse stock so the per-batch ledger stays consistent.
            $batchService = app(BatchService::class);
            if ($batchService->isSupported() && $current_SaleReturn->statut == 'received') {
                $batchService->reverseForSaleReturnDetails($old_return_details);
            }

            // Take the old (received) quantities back out before restocking the new ones.
            // The returned pieces may have been sold again since: allow going negative.
            if ($current_SaleReturn->statut == 'received') {
                app(SaleStock::class)->move((int) $current_SaleReturn->warehouse_id, $old_return_details, -1, 'sale_return', (int) $id, ['allow_negative' => true]);
            }

            $old_products_id = [];
            foreach ($old_return_details as $value) {
                $old_products_id[] = $value->id;
                if (! in_array($value->id, $new_products_id)) {
                    $value->delete();
                }
            }

            // Update Data with New request
            $newPersistedDetails = [];
            $stockLines = [];
            foreach ($new_return_details as $key => $product_detail) {

                $get_type_product = Product::where('id', $product_detail['product_id'])->first()->type;

                if ($product_detail['no_unit'] !== 0 || $get_type_product == 'is_service') {

                    $unit_prod = Unit::where('id', $product_detail['sale_unit_id'])->first();

                    // Multi-Pack Selling: apply the pack multiplier to the restock
                    $newPackMultiplier = isset($product_detail['pack_multiplier']) && (float) $product_detail['pack_multiplier'] > 0
                        ? (float) $product_detail['pack_multiplier'] : 1;

                    $stockLines[] = $product_detail;

                    $orderDetails['sale_return_id'] = $id;
                    $orderDetails['sale_unit_id'] = $product_detail['sale_unit_id'];
                    $orderDetails['quantity'] = $product_detail['quantity'];
                    $orderDetails['price'] = $product_detail['Unit_price'];
                    $orderDetails['TaxNet'] = $product_detail['tax_percent'];
                    $orderDetails['tax_method'] = $product_detail['tax_method'];
                    $orderDetails['discount'] = $product_detail['discount'];
                    $orderDetails['discount_method'] = $product_detail['discount_Method'];
                    $orderDetails['product_id'] = $product_detail['product_id'];
                    $orderDetails['product_variant_id'] = SaleStock::variantId($product_detail['product_variant_id'] ?? null);
                    $orderDetails['total'] = $calc['lines'][$key];
                    $orderDetails['imei_number'] = $product_detail['imei_number'] ?? null;
                    $orderDetails['product_pack_id'] = isset($product_detail['product_pack_id']) && $product_detail['product_pack_id'] ? (int) $product_detail['product_pack_id'] : null;
                    $orderDetails['pack_multiplier'] = $newPackMultiplier;
                    $orderDetails['pack_name'] = $product_detail['pack_name'] ?? null;

                    if (! in_array($product_detail['id'], $old_products_id)) {
                        $persistedDetail = SaleReturnDetails::Create($orderDetails);
                    } else {
                        SaleReturnDetails::where('id', $product_detail['id'])->update($orderDetails);
                        $persistedDetail = SaleReturnDetails::find($product_detail['id']);
                    }
                    $newPersistedDetails[$key] = $persistedDetail;
                }

            }

            if ($request['statut'] == 'received') {
                app(SaleStock::class)->move((int) $request->warehouse_id, $stockLines, 1, 'sale_return', (int) $id);
            }

            // Pharmacy: re-apply batch credits now that SaleReturnDetails rows exist.
            // Pair input rows with persisted details lockstep; rows skipped above (no_unit==0
            // and not a service) leave gaps that would otherwise misalign indices when
            // BatchService re-keys via collect()->values().
            if ($batchService->isSupported() && $request['statut'] == 'received') {
                $alignedInput = [];
                $alignedPersisted = [];
                foreach ($new_return_details as $key => $product_detail) {
                    if (isset($newPersistedDetails[$key])) {
                        $alignedInput[] = $product_detail;
                        $alignedPersisted[] = $newPersistedDetails[$key];
                    }
                }
                $current_SaleReturn->warehouse_id = (int) $request->warehouse_id;
                $batchService->applyForSaleReturnWithAutoFallback(
                    $current_SaleReturn,
                    $alignedInput,
                    $alignedPersisted
                );
            }

            $due = $calc['GrandTotal'] - (float) $current_SaleReturn->paid_amount;
            if ($due <= 0.0) {
                $payment_statut = 'paid';
            } elseif ((float) $current_SaleReturn->paid_amount > 0) {
                $payment_statut = 'partial';
            } else {
                $payment_statut = 'unpaid';
            }

            $current_SaleReturn->update([
                'date' => $request['date'],
                'notes' => $request['notes'],
                'statut' => $request['statut'],
                'tax_rate' => $request['tax_rate'],
                'TaxNet' => $calc['TaxNet'],
                'discount' => $request['discount'],
                'shipping' => $request['shipping'],
                'GrandTotal' => $calc['GrandTotal'],
                'payment_statut' => $payment_statut,
            ]);

        }, 10);

        return response()->json(['success' => true]);
    }

    // ------------ Delete Sale Return--------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', SaleReturn::class);
        app(\App\Services\CashRegisterService::class)->assertReturnMutable((int) $id);

        \DB::transaction(function () use ($id, $request) {
            $user = Auth::user();
            // New way: Check user's record_view field (user-level boolean)
            // Backward compatibility: If record_view is null, fall back to role permission check
            $view_records = $user->hasRecordView();
            $current_SaleReturn = SaleReturn::findOrFail($id);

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

                if (empty($current_SaleReturn->warehouse_id) || ! in_array($current_SaleReturn->warehouse_id, $warehouses_id)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not allowed to access this sale (warehouse restriction).',
                    ], 403);
                }
            }

            $old_return_details = SaleReturnDetails::where('sale_return_id', $id)->get();

            // Check If User Has Permission view All Records
            if (! $view_records) {
                // Check If User->id === current_SaleReturn->id
                $this->authorizeForUser($request->user('api'), 'check_record', $current_SaleReturn);
            }

            // Pharmacy: subtract back the batch credits before deleting the return so the
            // per-batch ledger mirrors the warehouse stock subtract that follows.
            $batchService = app(BatchService::class);
            if ($batchService->isSupported() && $current_SaleReturn->statut == 'received') {
                $batchService->reverseForSaleReturnDetails($old_return_details);
            }

            // Serial / IMEI: re-mark returned serials as sold (undo the return).
            if ($current_SaleReturn->statut == 'received') {
                $serialService = app(SerialNumberService::class);
                if ($serialService->isSupported()) {
                    $serialService->reverseForSaleReturn($current_SaleReturn);
                }
            }

            if ($current_SaleReturn->statut == 'received') {
                app(SaleStock::class)->move((int) $current_SaleReturn->warehouse_id, $old_return_details, -1, 'sale_return', (int) $id, ['allow_negative' => true]);
            }
            $this->restoreReversedPoints($current_SaleReturn);

            $current_SaleReturn->details()->delete();
            $current_SaleReturn->update([
                'deleted_at' => Carbon::now(),
            ]);

            // get all payments
            $payments = PaymentSaleReturns::where('sale_return_id', $id)->get();

            foreach ($payments as $payment) {

                $account = Account::find($payment->account_id);

                if ($account) {
                    $account->update([
                        'balance' => $account->balance + $payment->montant,
                    ]);
                }

            }

            PaymentSaleReturns::where('sale_return_id', $id)->update([
                'deleted_at' => Carbon::now(),
            ]);

        }, 10);

        return response()->json(['success' => true]);
    }

    // -------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', SaleReturn::class);

        \DB::transaction(function () use ($request) {
            $user = Auth::user();
            // New way: Check user's record_view field (user-level boolean)
            // Backward compatibility: If record_view is null, fall back to role permission check
            $view_records = $user->hasRecordView();
            $selectedIds = $request->selectedIds;
            foreach ($selectedIds as $SaleReturn_id) {
                app(\App\Services\CashRegisterService::class)->assertReturnMutable((int) $SaleReturn_id);

                $current_SaleReturn = SaleReturn::findOrFail($SaleReturn_id);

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

                    if (empty($current_SaleReturn->warehouse_id) || ! in_array($current_SaleReturn->warehouse_id, $warehouses_id)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'You are not allowed to access this sale (warehouse restriction).',
                        ], 403);
                    }
                }

                $old_return_details = SaleReturnDetails::where('sale_return_id', $SaleReturn_id)->get();
                // Check If User Has Permission view All Records
                if (! $view_records) {
                    // Check If User->id === current_SaleReturn->id
                    $this->authorizeForUser($request->user('api'), 'check_record', $current_SaleReturn);
                }

                // Pharmacy: subtract back the batch credits before deleting so the per-batch
                // ledger mirrors the warehouse stock subtract that follows.
                $batchService = app(BatchService::class);
                if ($batchService->isSupported() && $current_SaleReturn->statut == 'received') {
                    $batchService->reverseForSaleReturnDetails($old_return_details);
                }

                if ($current_SaleReturn->statut == 'received') {
                    app(SaleStock::class)->move((int) $current_SaleReturn->warehouse_id, $old_return_details, -1, 'sale_return', (int) $SaleReturn_id, ['allow_negative' => true]);
                }
                $this->restoreReversedPoints($current_SaleReturn);

                $current_SaleReturn->details()->delete();
                $current_SaleReturn->update([
                    'deleted_at' => Carbon::now(),
                ]);

                // get all payments
                $payments = PaymentSaleReturns::where('sale_return_id', $SaleReturn_id)->get();

                foreach ($payments as $payment) {

                    $account = Account::find($payment->account_id);

                    if ($account) {
                        $account->update([
                            'balance' => $account->balance + $payment->montant,
                        ]);
                    }

                }
                PaymentSaleReturns::where('sale_return_id', $SaleReturn_id)->update([
                    'deleted_at' => Carbon::now(),
                ]);
            }

        }, 10);

        return response()->json(['success' => true]);
    }

    /** Deleting a return gives the customer back the loyalty points it took. */
    private function restoreReversedPoints(SaleReturn $return): void
    {
        $points = (float) ($return->points_reversed ?? 0);
        if ($points > 0 && ($client = Client::whereKey($return->client_id)->lockForUpdate()->first())) {
            $client->increment('points', $points);
        }
    }

    // ------------- GET Payments Sale Return-----------\\

    public function Payment_Returns(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', PaymentSaleReturns::class);

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $SaleReturn = SaleReturn::findOrFail($id);

        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === SaleReturn->id
            $this->authorizeForUser($request->user('api'), 'check_record', $SaleReturn);
        }

        $payments = PaymentSaleReturns::with('SaleReturn', 'payment_method')
            ->where('sale_return_id', $id)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })->orderBy('id', 'DESC')->get();

        $due = $SaleReturn->GrandTotal - $SaleReturn->paid_amount;

        return response()->json(['payments' => $payments, 'due' => $due]);
    }

    // ------------ Reference Order Of Sale Return --------------\\

    public function getNumberOrder()
    {
        // Get prefix from settings, fallback to 'RT' if not set
        $setting = \App\Models\Setting::where('deleted_at', '=', null)->first();
        $prefix = !empty($setting->sale_return_prefix) ? $setting->sale_return_prefix : 'RT';
        
        // Get the last sale return with a reference that starts with the prefix
        $last = DB::table('sale_returns')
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

    // ---------------- Get Details Sale Return  -----------------\\

    public function show(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'view', SaleReturn::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $Sale_Return = SaleReturn::with('sale', 'details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $details = [];

        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === SaleReturn->id
            $this->authorizeForUser($request->user('api'), 'check_record', $Sale_Return);
        }

        // The detail page builds its PDF / delete calls from this, so the payload
        // has to identify the record it describes.
        $return_details['id'] = $Sale_Return->id;
        $return_details['Ref'] = $Sale_Return->Ref;
        $return_details['sale_id'] = $Sale_Return->sale_id ? $Sale_Return['sale']->id : null;
        $return_details['sale_ref'] = $Sale_Return['sale'] ? $Sale_Return['sale']->Ref : '---';
        $return_details['date'] = $Sale_Return->date.' '.$Sale_Return->time;
        $return_details['note'] = $Sale_Return->notes;
        $return_details['statut'] = $Sale_Return->statut;
        $return_details['discount'] = $Sale_Return->discount;
        $return_details['shipping'] = $Sale_Return->shipping;
        $return_details['tax_rate'] = $Sale_Return->tax_rate;
        $return_details['TaxNet'] = $Sale_Return->TaxNet;
        $return_details['client_name'] = $Sale_Return['client']->name;
        $return_details['client_phone'] = $Sale_Return['client']->phone;
        $return_details['client_adr'] = $Sale_Return['client']->adresse;
        $return_details['client_email'] = $Sale_Return['client']->email;
        $return_details['client_tax'] = $Sale_Return['client']->tax_number;
        $return_details['warehouse'] = $Sale_Return['warehouse']->name;
        $return_details['GrandTotal'] = number_format($Sale_Return->GrandTotal, helpers::price_decimals(), '.', '');
        $return_details['paid_amount'] = number_format($Sale_Return->paid_amount, helpers::price_decimals(), '.', '');
        $return_details['due'] = number_format($return_details['GrandTotal'] - $return_details['paid_amount'], helpers::price_decimals(), '.', '');
        $return_details['payment_status'] = $Sale_Return->payment_statut;

        $batchesByDetail = app(BatchService::class)->batchesForSaleReturnDetails($Sale_Return['details']);

        foreach ($Sale_Return['details'] as $detail) {

            // Lines with quantity 0 were not actually returned — hide them.
            if ((float) $detail->quantity <= 0) {
                continue;
            }

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;

            }

            if ($detail->product_variant_id) {

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];

            } else {
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
            }

            $data['quantity'] = $detail->quantity;
            $data['total'] = $detail->total;
            $data['price'] = $detail->price;
            $data['unit_sale'] = $unit ? $unit->ShortName : '';

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['discount'] = $detail->discount;

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
            }

            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);
            $data['batches'] = $batchesByDetail[(int) $detail->id] ?? [];

            $details[] = $data;

        }

        $company = Setting::where('deleted_at', '=', null)->first();

        return response()->json([
            'details' => $details,
            'sale_Return' => $return_details,
            'company' => $company,
        ]);
    }

    // ---------------- Show Elements Sale Return ---------------\\

    public function create(Request $request)
    {

        //

    }

    // ---------------- edit ---------------\\

    public function edit(Request $request, $id)
    {

        //

    }

    // --------------- POS: search sales to start a return ---------------\\
    // Gated on the sale-return permission so a cashier can look up an
    // original sale from the POS without needing the full "view sales"
    // permission. Returns a small payload sufficient for the picker.
    public function pos_search_sales(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', SaleReturn::class);

        $user = Auth::user();
        $view_records = $user->hasRecordView();
        $is_all_warehouses = $user->is_all_warehouses;

        $search = $request->input('search', '');
        $limit = (int) $request->input('limit', 10);
        if ($limit <= 0 || $limit > 50) {
            $limit = 10;
        }

        $query = Sale::with('client', 'warehouse')
            ->where('deleted_at', '=', null)
            ->where(function ($q) use ($view_records, $user) {
                if (! $view_records) {
                    $q->where('user_id', '=', $user->id);
                }
            });

        if (! $is_all_warehouses) {
            $warehouse_ids = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
            $query->whereIn('warehouse_id', $warehouse_ids);
        }

        if ($search !== '' && $search !== null) {
            $query->where(function ($q) use ($search) {
                $q->where('Ref', 'LIKE', "%{$search}%")
                    ->orWhere('GrandTotal', $search)
                    ->orWhereHas('client', function ($c) use ($search) {
                        $c->where('name', 'LIKE', "%{$search}%");
                    });
            });
        }

        $sales = $query->orderBy('id', 'desc')->limit($limit)->get();

        $data = [];
        foreach ($sales as $sale) {
            $has_return = SaleReturn::where('sale_id', $sale->id)
                ->where('deleted_at', '=', null)->exists();

            $data[] = [
                'id' => $sale->id,
                'Ref' => $sale->Ref,
                'date' => $sale->date,
                'client_id' => $sale->client ? $sale->client->id : null,
                'client_name' => $sale->client ? $sale->client->name : '',
                'warehouse_name' => $sale->warehouse ? $sale->warehouse->name : '',
                'GrandTotal' => number_format($sale->GrandTotal, helpers::price_decimals(), '.', ''),
                'sale_has_return' => $has_return ? 'yes' : 'no',
            ];
        }

        return response()->json(['sales' => $data]);
    }

    public function create_sell_return(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'create', SaleReturn::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $SaleReturn = Sale::with('details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $details = [];

        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === SaleReturn->id
            $this->authorizeForUser($request->user('api'), 'check_record', $SaleReturn);
        }

        $Return_detail['client_id'] = $SaleReturn->client_id;
        $Return_detail['warehouse_id'] = $SaleReturn->warehouse_id;
        $Return_detail['sale_id'] = $SaleReturn->id;
        $Return_detail['sale_ref'] = $SaleReturn->Ref;
        $Return_detail['tax_rate'] = 0;
        $Return_detail['TaxNet'] = 0;
        $Return_detail['discount'] = 0;
        $Return_detail['shipping'] = 0;
        $Return_detail['statut'] = 'received';
        $Return_detail['notes'] = '';

        // Offer only what is still returnable (sold − other returns).
        $remaining = app(SaleReturnRules::class)->remainingByDetail($SaleReturn);

        $detail_id = 0;
        foreach ($SaleReturn['details'] as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
                $data['no_unit'] = 1;
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                $unit = $product_unit_sale_id && $product_unit_sale_id['unitSale']
                    ? Unit::where('id', $product_unit_sale_id['unitSale']->id)->first()
                    : null;

                $data['no_unit'] = $unit ? 1 : 0;
            }

            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('deleted_at', '=', null)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->first();

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = $detail->product_variant_id;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->where('deleted_at', '=', null)->where('product_variant_id', '=', null)
                    ->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];

            }

            $data['id'] = $detail->id;
            $data['detail_id'] = $detail_id += 1;
            $data['product_type'] = $detail['product']['type'];
            $data['quantity'] = 0;
            $data['sale_quantity'] = $remaining[$detail->id] ?? $detail->quantity;
            $data['product_id'] = $detail->product_id;
            $data['unitSale'] = $unit ? $unit->ShortName : '';
            $data['sale_unit_id'] = $unit ? $unit->id : '';
            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['tax_percent'] = $detail->TaxNet;
            $data['tax_method'] = $detail->tax_method;
            $data['discount'] = $detail->discount;
            $data['discount_Method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {

                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            }

            $details[] = $data;
        }

        return response()->json([
            'details' => $details,
            'sale_return' => $Return_detail,
        ]);

    }

    // ------------- Sale Return PDF-----------\\

    public function Return_pdf(Request $request, $id)
    {

        $details = [];
        $helpers = new helpers;
        $Sale_Return = SaleReturn::with('sale', 'details.product.unitSale')
            ->where('deleted_at', '=', null)
            ->findOrFail($id);

        $batchesByDetail = app(BatchService::class)->batchesForSaleReturnDetails($Sale_Return['details']);

        $return_details['client_name'] = $Sale_Return['client']->name;
        $return_details['client_phone'] = $Sale_Return['client']->phone;
        $return_details['client_adr'] = $Sale_Return['client']->adresse;
        $return_details['client_email'] = $Sale_Return['client']->email;
        $return_details['client_tax'] = $Sale_Return['client']->tax_number;
        $return_details['TaxNet'] = number_format($Sale_Return->TaxNet, helpers::price_decimals(), '.', '');
        $return_details['discount'] = number_format($Sale_Return->discount, helpers::price_decimals(), '.', '');
        $return_details['shipping'] = number_format($Sale_Return->shipping, helpers::price_decimals(), '.', '');
        $return_details['statut'] = $Sale_Return->statut;
        $return_details['sale_ref'] = $Sale_Return['sale'] ? $Sale_Return['sale']->Ref : '---';
        $return_details['Ref'] = $Sale_Return->Ref;
        $return_details['date'] = $Sale_Return->date.' '.$Sale_Return->time;
        $return_details['GrandTotal'] = number_format($Sale_Return->GrandTotal, helpers::price_decimals(), '.', '');
        $return_details['paid_amount'] = number_format($Sale_Return->paid_amount, helpers::price_decimals(), '.', '');
        $return_details['due'] = number_format($return_details['GrandTotal'] - $return_details['paid_amount'], helpers::price_decimals(), '.', '');
        $return_details['payment_status'] = $Sale_Return->payment_statut;

        $detail_id = 0;
        foreach ($Sale_Return['details'] as $detail) {
            // Lines with quantity 0 were not actually returned — keep them off the PDF.
            if ((float) $detail->quantity <= 0) {
                continue;
            }

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;

            }

            if ($detail->product_variant_id) {
                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)
                    ->first();
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];
            } else {
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];
            }
            $data['detail_id'] = $detail_id += 1;
            $data['quantity'] = number_format($detail->quantity, helpers::price_decimals(), '.', '');
            $data['total'] = number_format($detail->total, helpers::price_decimals(), '.', '');
            $data['unitSale'] = $unit ? $unit->ShortName : '';
            $data['price'] = number_format($detail->price, helpers::price_decimals(), '.', '');

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = number_format($detail->discount, helpers::price_decimals(), '.', '');
            } else {
                $data['DiscountNet'] = number_format($detail->price * $detail->discount / 100, helpers::price_decimals(), '.', '');
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = number_format($detail->price, helpers::price_decimals(), '.', '');
            $data['discount'] = $detail->discount;
            number_format($detail->discount, helpers::price_decimals(), '.', '');

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = number_format($tax_price, helpers::price_decimals(), '.', '');
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = number_format($detail->price - $data['Net_price'] - $data['DiscountNet'], helpers::price_decimals(), '.', '');
            }

            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);
            $data['batches'] = $batchesByDetail[(int) $detail->id] ?? [];

            $details[] = $data;
        }

        $settings = Setting::where('deleted_at', '=', null)->first();
        $symbol = $helpers->Get_Currency_Code();

        $Html = view('pdf.Sales_Return_pdf', [
            'symbol' => $symbol,
            'setting' => $settings,
            'return_sale' => $return_details,
            'details' => $details,
        ])->render();

        $arabic = new Arabic;
        $p = $arabic->arIdentify($Html);

        for ($i = count($p) - 1; $i >= 0; $i -= 2) {
            $utf8ar = $arabic->utf8Glyphs(substr($Html, $p[$i - 1], $p[$i] - $p[$i - 1]));
            $Html = substr_replace($Html, $utf8ar, $p[$i - 1], $p[$i] - $p[$i - 1]);
        }

        $pdf = PDF::loadHTML($Html);

        return $pdf->download('Sales_Return.pdf');
    }

    // ------------- Show Form Edit Sale Return-----------\\

    public function edit_sell_return(Request $request, $id, $sale_id)
    {

        $this->authorizeForUser($request->user('api'), 'update', SaleReturn::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $SaleReturn = SaleReturn::with('sale', 'details.product.unitSale')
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

            if (empty($SaleReturn->warehouse_id) || ! in_array($SaleReturn->warehouse_id, $warehouses_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not allowed to access this sale (warehouse restriction).',
                ], 403);
            }
        }


        $details = [];
        // Check If User Has Permission view All Records
        if (! $view_records) {
            // Check If User->id === SaleReturn->id
            $this->authorizeForUser($request->user('api'), 'check_record', $SaleReturn);
        }

        $Return_detail['client_id'] = $SaleReturn->client_id;
        $Return_detail['warehouse_id'] = $SaleReturn->warehouse_id;
        $Return_detail['sale_id'] = $SaleReturn->sale_id ? $SaleReturn['sale']->id : null;
        $Return_detail['sale_ref'] = $SaleReturn['sale'] ? $SaleReturn['sale']->Ref : '---';
        $Return_detail['date'] = $SaleReturn->date;
        $Return_detail['tax_rate'] = $SaleReturn->tax_rate;
        $Return_detail['TaxNet'] = $SaleReturn->TaxNet;
        $Return_detail['discount'] = $SaleReturn->discount;
        $Return_detail['shipping'] = $SaleReturn->shipping;
        $Return_detail['notes'] = $SaleReturn->notes;
        $Return_detail['statut'] = $SaleReturn->statut;

        $remaining = $SaleReturn['sale'] ? app(SaleReturnRules::class)->remainingByDetail($SaleReturn['sale'], (int) $SaleReturn->id) : [];

        $detail_id = 0;
        foreach ($SaleReturn['details'] as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
                $data['no_unit'] = 1;
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                $unit = $product_unit_sale_id && $product_unit_sale_id['unitSale']
                    ? Unit::where('id', $product_unit_sale_id['unitSale']->id)->first()
                    : null;

                $data['no_unit'] = $unit ? 1 : 0;
            }

            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('deleted_at', '=', null)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->first();

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = $detail->product_variant_id;

                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('warehouse_id', $SaleReturn->warehouse_id)
                    ->where('deleted_at', '=', null)->where('product_variant_id', '=', null)
                    ->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];

            }

            $data['id'] = $detail->id;
            $data['detail_id'] = $detail_id += 1;

            $sell_detail = SaleDetail::where('sale_id', $sale_id)
                ->where('product_id', $detail->product_id)
                ->where('product_variant_id', $detail->product_variant_id)
                ->first();

            $data['sale_quantity'] = $sell_detail ? ($remaining[$sell_detail->id] ?? $sell_detail->quantity) : $detail->quantity;
            $data['product_type'] = $detail['product']['type'];
            $data['quantity'] = $detail->quantity;
            $data['product_id'] = $detail->product_id;
            $data['unitSale'] = $unit ? $unit->ShortName : '';
            $data['sale_unit_id'] = $unit ? $unit->id : '';
            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['is_batch_tracked'] = (bool) ($detail['product']['is_batch_tracked'] ?? false);

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['tax_percent'] = $detail->TaxNet;
            $data['tax_method'] = $detail->tax_method;
            $data['discount'] = $detail->discount;
            $data['discount_Method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {

                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                $data['subtotal'] = ($data['Net_price'] * $data['quantity']) + ($tax_price * $data['quantity']);
            }

            $details[] = $data;
        }

        return response()->json([
            'details' => $details,
            'sale_return' => $Return_detail,
        ]);
    }
}
