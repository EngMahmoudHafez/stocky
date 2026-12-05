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
 * Warehouse reports: warehouse overview, internal locations, per-warehouse
 * sales / purchases / quotations / returns / expenses, stock count and alert count.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class WarehouseReportController extends BaseController
{
    // ----------------- Warehouse Report By ID-----------------------\\

    public function Warehouse_Report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);

        $user = auth()->user();

        // ✅ Record visibility
        $ShowRecord = $user->hasRecordView();

        // ✅ Warehouse restriction
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Validate requested warehouse_id
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;

        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $data = [];

        $data['sales'] = Sale::whereNull('deleted_at')
            ->when(! $ShowRecord, fn ($q) => $q->where('user_id', $user->id))
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouseIds))
            ->when($warehouse_id, fn ($q) => $q->where('warehouse_id', $warehouse_id))
            ->count();

        $data['purchases'] = Purchase::whereNull('deleted_at')
            ->when(! $ShowRecord, fn ($q) => $q->where('user_id', $user->id))
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouseIds))
            ->when($warehouse_id, fn ($q) => $q->where('warehouse_id', $warehouse_id))
            ->count();

        $data['ReturnPurchase'] = PurchaseReturn::whereNull('deleted_at')
            ->when(! $ShowRecord, fn ($q) => $q->where('user_id', $user->id))
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouseIds))
            ->when($warehouse_id, fn ($q) => $q->where('warehouse_id', $warehouse_id))
            ->count();

        $data['ReturnSale'] = SaleReturn::whereNull('deleted_at')
            ->when(! $ShowRecord, fn ($q) => $q->where('user_id', $user->id))
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $allowedWarehouseIds))
            ->when($warehouse_id, fn ($q) => $q->where('warehouse_id', $warehouse_id))
            ->count();

        // Warehouses list
        if ($is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $allowedWarehouseIds)
                ->get(['id', 'name']);
        }

        return response()->json([
            'data' => $data,
            'warehouses' => $warehouses,
        ], 200);
    }

    // ----------------- Internal Location Report -----------------------\\
    public function Internal_Location_Report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'internal_location_report', Product::class);

        $perPage = $request->integer('limit', 10);
        $pageStart = (int) ($request->get('page', 1));
        $offSet = ($pageStart * max($perPage, 1)) - max($perPage, 1);

        $sortField = $request->get('SortField', 'name');
        $dir = strtolower($request->get('SortType', 'asc')) === 'desc' ? 'desc' : 'asc';
        $search = $request->get('search', '');

        $user = auth()->user();
        $is_all_warehouses = (bool) $user->is_all_warehouses;

        if ($is_all_warehouses) {
            $allowedWarehouseIds = Warehouse::whereNull('deleted_at')->pluck('id')->toArray();
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $allowedWarehouseIds)->get(['id', 'name']);
        }

        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $sortMap = [
            'warehouse' => 'w.name',
            'code' => 'p.code',
            'name' => 'p.name',
            'location_code' => 'wl.code',
            'location_name' => 'wl.name',
        ];
        $orderBy = $sortMap[$sortField] ?? 'p.name';

        $baseQuery = DB::table('product_warehouse as pw')
            ->join('products as p', 'pw.product_id', '=', 'p.id')
            ->join('warehouses as w', 'pw.warehouse_id', '=', 'w.id')
            ->leftJoin('product_warehouse_locations as pwl', function ($join) {
                $join->on('pwl.product_id', '=', 'pw.product_id')
                    ->on('pwl.warehouse_id', '=', 'pw.warehouse_id');
            })
            ->leftJoin('warehouse_locations as wl', 'pwl.warehouse_location_id', '=', 'wl.id')
            ->whereNull('pw.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereNull('w.deleted_at')
            ->whereNull('pw.product_variant_id')
            ->whereIn('pw.warehouse_id', $allowedWarehouseIds)
            ->when($warehouse_id, fn ($q) => $q->where('pw.warehouse_id', $warehouse_id))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('p.code', 'LIKE', "%{$search}%")
                        ->orWhere('p.name', 'LIKE', "%{$search}%")
                        ->orWhere('wl.code', 'LIKE', "%{$search}%")
                        ->orWhere('wl.name', 'LIKE', "%{$search}%")
                        ->orWhere('w.name', 'LIKE', "%{$search}%");
                });
            });

        // Count distinct product+warehouse pairs
        $totalRows = (int) (clone $baseQuery)
            ->select(DB::raw("COUNT(DISTINCT CONCAT(pw.product_id,'-',pw.warehouse_id)) as aggregate"))
            ->value('aggregate');

        if ((string) $perPage === '-1') {
            $perPage = $totalRows;
            $offSet = 0;
        }

        $rows = (clone $baseQuery)
            ->select([
                'pw.product_id as id',
                'p.code as code',
                'p.name as name',
                'pw.warehouse_id as warehouse_id',
                'w.name as warehouse',
                'wl.code as location_code',
                'wl.name as location_name',
            ])
            ->orderBy($orderBy, $dir)
            ->offset($offSet)
            ->limit($perPage)
            ->get();

        return response()->json([
            'rows' => $rows,
            'totalRows' => $totalRows,
            'warehouses' => $warehouses,
        ]);
    }

    // -------------------- Get Sales By Warehouse -------------\\

    public function Sales_Warehouse(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

         /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter (prevents data leak)
        }

        $sales = Sale::where('deleted_at', '=', null)->with('client', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
        // ✅ user warehouse restriction
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('warehouse_id', $allowedWarehouseIds);
        })
        // ✅ optional explicit warehouse filter (if provided & allowed)
        ->when($warehouse_id, function ($q) use ($warehouse_id) {
            $q->where('warehouse_id', $warehouse_id);
        })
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
                        });
                });
            });

        $totalRows = $sales->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $sales = $sales->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($sales as $sale) {
            $item['id'] = $sale->id;
            $item['date'] = $sale->date;
            $item['Ref'] = $sale->Ref;
            $item['client_name'] = $sale['client']->name;
            $item['warehouse_name'] = $sale['warehouse']->name;
            $item['statut'] = $sale->statut;
            $item['GrandTotal'] = $sale->GrandTotal ?? 0;
            $item['paid_amount'] = $sale->paid_amount ?? 0;
            $item['due'] = ($item['GrandTotal'] ?? 0) - ($item['paid_amount'] ?? 0);
            $item['payment_status'] = $sale->payment_statut;
            $item['shipping_status'] = $sale->shipping_status;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
        ]);

    }

    // -------------------- Get Purchases By Warehouse -------------\\

    public function Purchases_Warehouse(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);

        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        $ShowRecord = $user->hasRecordView();

        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null;
        }

        $purchases = Purchase::where('deleted_at', '=', null)->with('provider', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('warehouse_id', $allowedWarehouseIds);
            })
            ->when($warehouse_id, function ($q) use ($warehouse_id) {
                $q->where('warehouse_id', $warehouse_id);
            })
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $purchases->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $purchases = $purchases->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($purchases as $purchase) {
            $item['id'] = $purchase->id;
            $item['date'] = $purchase->date;
            $item['Ref'] = $purchase->Ref;
            $item['provider_name'] = $purchase['provider']->name;
            $item['warehouse_name'] = $purchase['warehouse']->name;
            $item['statut'] = $purchase->statut;
            $item['GrandTotal'] = $purchase->GrandTotal ?? 0;
            $item['paid_amount'] = $purchase->paid_amount ?? 0;
            $item['due'] = ($item['GrandTotal'] ?? 0) - ($item['paid_amount'] ?? 0);
            $item['payment_status'] = $purchase->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases' => $data,
        ]);
    }

    // -------------------- Get Quotations By Warehouse -------------\\

    public function Quotations_Warehouse(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
        */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter
        }

        $Quotations = Quotation::where('deleted_at', '=', null)
            ->with('client', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
        // ✅ user warehouse restriction
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('warehouse_id', $allowedWarehouseIds);
        })
        // ✅ optional explicit warehouse filter (if provided & allowed)
        ->when($warehouse_id, function ($q) use ($warehouse_id) {
            $q->where('warehouse_id', $warehouse_id);
        })
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });
        $totalRows = $Quotations->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $Quotations = $Quotations->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($Quotations as $Quotation) {
            $item['id'] = $Quotation->id;
            $item['date'] = $Quotation->date;
            $item['Ref'] = $Quotation->Ref;
            $item['warehouse_name'] = $Quotation['warehouse']->name;
            $item['client_name'] = $Quotation['client']->name;
            $item['statut'] = $Quotation->statut;
            $item['GrandTotal'] = $Quotation->GrandTotal;

            $data[] = $item;
        }

        return response()->json([
            'quotations' => $data,
            'totalRows' => $totalRows,
        ]);
    }

    // -------------------- Get Returns Sale By Warehouse -------------\\

    public function Returns_Sale_Warehouse(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        //  Check If User Has Permission Show All Records
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
        */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter (prevents data leak)
        }

        $SaleReturn = SaleReturn::where('deleted_at', '=', null)
            ->with('sale', 'client', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
        // ✅ user warehouse restriction
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('warehouse_id', $allowedWarehouseIds);
        })
        // ✅ optional explicit warehouse filter (if provided & allowed)
        ->when($warehouse_id, function ($q) use ($warehouse_id) {
            $q->where('warehouse_id', $warehouse_id);
        })
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere('payment_statut', 'like', "$request->search")

                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('sale', function ($q) use ($request) {
                                $q->where('Ref', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('client', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $SaleReturn->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $SaleReturn = $SaleReturn->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($SaleReturn as $Sale_Return) {
            $item['id'] = $Sale_Return->id;
            $item['warehouse_name'] = $Sale_Return['warehouse']->name;
            $item['Ref'] = $Sale_Return->Ref;
            $item['statut'] = $Sale_Return->statut;
            $item['client_name'] = $Sale_Return['client']->name;
            $item['sale_ref'] = $Sale_Return['sale'] ? $Sale_Return['sale']->Ref : '---';
            $item['sale_id'] = $Sale_Return['sale'] ? $Sale_Return['sale']->id : null;
            $item['GrandTotal'] = $Sale_Return->GrandTotal ?? 0;
            $item['paid_amount'] = $Sale_Return->paid_amount ?? 0;
            $item['due'] = ($item['GrandTotal'] ?? 0) - ($item['paid_amount'] ?? 0);
            $item['payment_status'] = $Sale_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'returns_sale' => $data,
        ]);
    }

    // -------------------- Get Returns Purchase By Warehouse -------------\\


    public function Returns_Purchase_Warehouse(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        //  Check If User Has Permission Show All Records
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter (prevents data leak)
        }


        $PurchaseReturn = PurchaseReturn::whereNull('deleted_at')
            ->with('purchase', 'provider', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->where('user_id', Auth::id());
                }
            })
            // ✅ user warehouse restriction
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('warehouse_id', $allowedWarehouseIds);
            })
            ->orWhere(function ($query) use ($request) {
                return $query->whereHas('purchase', function ($q) use ($request) {
                    $q->where('Ref', 'LIKE', "%{$request->search}%");
                });
            })
            // ✅ apply again after the OR to keep restriction (prevents OR bypass)
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('warehouse_id', $allowedWarehouseIds);
            })
            ->when($warehouse_id, function ($q) use ($warehouse_id) {
                $q->where('warehouse_id', $warehouse_id);
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('GrandTotal', $request->search)
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $PurchaseReturn->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $PurchaseReturn = $PurchaseReturn->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($PurchaseReturn as $Purchase_Return) {
            $item['id'] = $Purchase_Return->id;
            $item['Ref'] = $Purchase_Return->Ref;
            $item['statut'] = $Purchase_Return->statut;
            $item['purchase_ref'] = $Purchase_Return['purchase'] ? $Purchase_Return['purchase']->Ref : '---';
            $item['purchase_id'] = $Purchase_Return['purchase'] ? $Purchase_Return['purchase']->id : null;
            $item['warehouse_name'] = $Purchase_Return['warehouse']->name;
            $item['provider_name'] = $Purchase_Return['provider']->name;
            $item['GrandTotal'] = $Purchase_Return->GrandTotal ?? 0;
            $item['paid_amount'] = $Purchase_Return->paid_amount ?? 0;
            $item['due'] = ($item['GrandTotal'] ?? 0) - ($item['paid_amount'] ?? 0);
            $item['payment_status'] = $Purchase_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'returns_purchase' => $data,
        ]);
    }

    // -------------------- Get Expenses By Warehouse -------------\\

    public function Expenses_Warehouse(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $data = [];

        //  Check If User Has Permission Show All Records
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        /**
         * ✅ Add restriction by user's assigned warehouses (no other behavior changed)
         */
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // Keep request filter but ensure it's allowed
        $warehouse_id = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;
        if (! $is_all_warehouses && $warehouse_id && ! in_array($warehouse_id, $allowedWarehouseIds, true)) {
            $warehouse_id = null; // ignore invalid warehouse filter (prevents data leak)
        }

        $Expenses = Expense::whereNull('deleted_at')
            ->with('expense_category', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    $query->where('user_id', Auth::id());
                }
            })
            // ✅ user warehouse restriction
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('warehouse_id', $allowedWarehouseIds);
            })
            // ✅ optional explicit warehouse filter (if provided & allowed)
            ->when($warehouse_id, function ($q) use ($warehouse_id) {
                $q->where('warehouse_id', $warehouse_id);
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('date', 'LIKE', "%{$request->search}%")
                        ->orWhere('details', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('expense_category', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });

        $totalRows = $Expenses->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $Expenses = $Expenses->offset($offSet)
            ->limit($perPage)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($Expenses as $Expense) {
            $item['date'] = $Expense->date;
            $item['Ref'] = $Expense->Ref;
            $item['details'] = $Expense->details;
            $item['amount'] = $Expense->amount;
            $item['warehouse_name'] = $Expense['warehouse']->name;
            $item['category_name'] = $Expense['expense_category']->name;
            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'expenses' => $data,
        ]);
    }

    // ----------------- Warhouse Count Stock -----------------------\\

    public function Warhouse_Count_Stock(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'WarehouseStock', Product::class);

        $user = auth()->user();
        $ShowRecord = $user->hasRecordView(); // (not used here, but added as requested)
        $is_all_warehouses = $user->is_all_warehouses;

        $allowedWarehouseIds = [];
        if (! $is_all_warehouses) {
            $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // ✅ Stock Count (restricted by user warehouses)
        $stock_count = product_warehouse::join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->join('warehouses', 'product_warehouse.warehouse_id', '=', 'warehouses.id')
            ->whereNull('product_warehouse.deleted_at')
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('product_warehouse.warehouse_id', $allowedWarehouseIds);
            })
            ->select(
                DB::raw('count(DISTINCT products.id) as value'),
                DB::raw('warehouses.name as name'),
                DB::raw('(IFNULL(SUM(qte),0)) AS value1')
            )
            ->where('qte', '>', 0)
            ->groupBy('warehouses.name')
            ->get();

        // ✅ Stock Value (restricted by user warehouses)
        $stock_value = DB::table('product_warehouse')
            ->leftJoin('products', 'product_warehouse.product_id', '=', 'products.id')
            ->leftJoin('warehouses', 'product_warehouse.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('product_variants', function ($join) {
                $join->on('product_warehouse.product_variant_id', '=', 'product_variants.id')
                    ->whereNotNull('product_warehouse.product_variant_id');
            })
            ->whereNull('product_warehouse.deleted_at')
            ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
                $q->whereIn('product_warehouse.warehouse_id', $allowedWarehouseIds);
            })
            ->select(
                DB::raw('SUM(COALESCE(product_variants.price, products.price) * qte) as price'),
                DB::raw('SUM(COALESCE(product_variants.cost, products.cost) * qte) as cost'),
                'warehouses.name as name'
            )
            ->where('qte', '>', 0)
            ->groupBy('warehouses.name')
            ->get();

        $data = [];
        foreach ($stock_value as $value) {
            $item['name'] = $value->name;
            $item['value'] = $value->price;
            $item['value1'] = $value->cost;
            $data[] = $item;
        }

        // get warehouses assigned to user (your existing logic, unchanged)
        if ($is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $allowedWarehouseIds)
                ->get(['id', 'name']);
        }

        // Build Apex-friendly structures (labels + series arrays)
        $count_labels = $stock_count->pluck('name')->values();
        $count_items = $stock_count->pluck('value')->map(fn ($v) => (float) $v)->values();
        $count_qty = $stock_count->pluck('value1')->map(fn ($v) => (float) $v)->values();

        $value_labels = $stock_value->pluck('name')->values();
        $value_price = $stock_value->pluck('price')->map(fn ($v) => (float) $v)->values();
        $value_cost = $stock_value->pluck('cost')->map(fn ($v) => (float) $v)->values();

        return response()->json([
            // Original fields (backward compatible)
            'stock_count' => $stock_count,
            'stock_value' => $data,
            'warehouses' => $warehouses,
            // Apex helpers
            'count_labels' => $count_labels,
            'count_items' => $count_items,
            'count_qty' => $count_qty,
            'value_labels' => $value_labels,
            'value_price' => $value_price,
            'value_cost' => $value_cost,
            'warehouse_names' => $warehouses->pluck('name')->values(),
        ]);
    }

    // -------------- Count  Product Quantity Alerts ---------------\\

    public function count_quantity_alert(request $request)
    {

        $products_alerts = product_warehouse::join('products', 'product_warehouse.product_id', '=', 'products.id')
            ->whereRaw('qte <= stock_alert')
            ->count();

        return response()->json($products_alerts);
    }
}
