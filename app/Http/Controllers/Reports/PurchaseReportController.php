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
 * Purchase and supplier reports: purchases report, supplier list and detail,
 * per-supplier purchases / payments / returns, the supplier PDF, top suppliers.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class PurchaseReportController extends BaseController
{
    use SortsReportRows;

    // ----------------- Provider Report By ID-----------------------\\

    public function Provider_Report_detail(request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);

        $provider = Provider::where('deleted_at', '=', null)->findOrFail($id);

        $data['total_purchase'] = DB::table('purchases')
            ->where('deleted_at', '=', null)
            ->where('provider_id', $id)
            ->count();

        $data['total_amount'] = DB::table('purchases')
            ->where('deleted_at', '=', null)
            ->where('statut', 'received')
            ->where('provider_id', $id)
            ->sum('GrandTotal');

        $data['total_paid'] = DB::table('purchases')
            ->where('deleted_at', '=', null)
            ->where('statut', 'received')
            ->where('provider_id', $id)
            ->sum('paid_amount');

        $data['due'] = $data['total_amount'] - $data['total_paid'];
        $data['opening_balance'] = $provider->opening_balance ?? 0;
        $data['credit_limit'] = $provider->credit_limit ?? 0;

        return response()->json(['report' => $data]);

    }

    // ------------- Show Report Purchases ----------\\

   public function Report_Purchases(Request $request)
{
    $this->authorizeForUser($request->user('api'), 'ReportPurchases', Purchase::class);

    // Normalize date filter to Y-m-d (avoid timezone/invalid input issues)
    $today = Carbon::today();
    $from = $request->filled('from')
        ? Carbon::parse($request->from)->toDateString()
        : $today->copy()->subDays(29)->toDateString();
    $to = $request->filled('to')
        ? Carbon::parse($request->to)->toDateString()
        : $today->toDateString();
    if ($from > $to) {
        $from = $to;
    }

    // How many items do you want to display.
    $perPage = $request->limit;
    $pageStart = \Request::get('page', 1);
    // Start displaying items from this number;
    $offSet = ($pageStart * $perPage) - $perPage;
    $order = $request->SortField;
    $dir = $request->SortType;
    $helpers = new helpers;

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

    // Filter fields With Params to retrieve
    $param = [
        0 => 'like',
        1 => 'like',
        2 => '=',
        3 => 'like',
        4 => '=',
    ];
    $columns = [
        0 => 'Ref',
        1 => 'statut',
        2 => 'provider_id',
        3 => 'payment_statut',
        4 => 'warehouse_id',
    ];
    $data = [];
    $total = 0;

    $Purchases = Purchase::select('purchases.*')
        ->with('facture', 'provider', 'warehouse', 'user')
        ->join('providers', 'purchases.provider_id', '=', 'providers.id')
        ->whereNull('purchases.deleted_at')
        ->whereBetween('purchases.date', [$from, $to])
        // ✅ warehouse restriction
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('purchases.warehouse_id', $allowedWarehouseIds);
        });

    //  Check If User Has Permission Show All Records
    // (kept your existing helper usage)
    $Purchases = $helpers->Show_Records($Purchases);

    // Multiple Filter
    $Filtred = $helpers->filter($Purchases, $columns, $param, $request)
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

    // Summary over the WHOLE filtered set (not just the page on screen).
    $sumGrandTotal = (clone $Filtred)->sum('purchases.GrandTotal');
    $sumPaid = (clone $Filtred)->sum('purchases.paid_amount');
    $summary = [
        'count' => $totalRows,
        'total' => $sumGrandTotal,
        'paid' => $sumPaid,
        'due' => $sumGrandTotal - $sumPaid,
    ];

    // Daily trend + payment-status mix, on the base query builder (select
    // reset so the aggregates don't collide with `purchases.*`).
    $tsQuery = (clone $Filtred)->getQuery();
    $tsQuery->columns = null;
    $timeseries = $tsQuery
        ->selectRaw('purchases.date as d, ROUND(SUM(purchases.GrandTotal), 2) as amount, ROUND(SUM(purchases.paid_amount), 2) as paid')
        ->groupBy('purchases.date')
        ->orderBy('purchases.date')
        ->get();

    $pbQuery = (clone $Filtred)->getQuery();
    $pbQuery->columns = null;
    $payment_breakdown = $pbQuery
        ->selectRaw('purchases.payment_statut as status, COUNT(*) as count, ROUND(SUM(purchases.GrandTotal), 2) as amount')
        ->groupBy('purchases.payment_statut')
        ->get();

    // `due` is not a column (GrandTotal - paid_amount); order by the expression.
    $Purchases = $Filtred->offset($offSet)
        ->limit($perPage)
        ->when($order === 'due', function ($q) use ($dir) {
            $q->orderByRaw('(purchases.GrandTotal - purchases.paid_amount) ' . ($dir ?: 'desc'));
        }, function ($q) use ($order, $dir) {
            $q->orderBy('purchases.' . ($order ?: 'id'), $dir ?: 'desc');
        })
        ->get();

    foreach ($Purchases as $Purchase) {

        $item['id'] = $Purchase->id;
        $item['date'] = $Purchase->date;
        $item['Ref'] = $Purchase->Ref;
        $item['warehouse_name'] = $Purchase['warehouse']->name;
        $item['discount'] = $Purchase->discount;
        $item['shipping'] = $Purchase->shipping;
        $item['statut'] = $Purchase->statut;
        $item['provider_name'] = $Purchase['provider']->name;
        $item['provider_email'] = $Purchase['provider']->email;
        $item['provider_tele'] = $Purchase['provider']->phone;
        $item['provider_code'] = $Purchase['provider']->code;
        $item['provider_adr'] = $Purchase['provider']->adresse;
        $item['GrandTotal'] = $Purchase['GrandTotal'];
        $item['paid_amount'] = $Purchase['paid_amount'];
        $item['due'] = $Purchase['GrandTotal'] - $Purchase['paid_amount'];
        $item['payment_status'] = $Purchase['payment_statut'];
        $item['user_name'] = optional($Purchase['user'])->username ?? '---';

        $data[] = $item;
    }

    $suppliers = provider::whereNull('deleted_at')->get(['id', 'name']);

    // get warehouses assigned to user (your existing logic, unchanged)
    $user_auth = auth()->user();
    if ($user_auth->is_all_warehouses) {
        $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
    } else {
        $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
        $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $warehouses_id)->get(['id', 'name']);
    }

    return response()->json([
        'totalRows' => $totalRows,
        'purchases' => $data,
        'summary' => $summary,
        'timeseries' => $timeseries,
        'payment_breakdown' => $payment_breakdown,
        'suppliers' => $suppliers,
        'warehouses' => $warehouses,
    ]);
}

    // ----------------- Providers Report -----------------------\\

    public function Providers_Report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];

        // total_purchase / total_amount / total_paid / due are aggregated per
        // provider in PHP below, so they are not real `providers` columns. Order
        // the SQL query by a real column and sort the built rows afterwards.
        $realCols = ['id', 'name', 'code', 'phone'];
        $sqlOrder = in_array($order, $realCols, true) ? $order : 'id';

        $providers = Provider::where('deleted_at', '=', null)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('code', 'LIKE', "%{$request->search}%")
                        ->orWhere('phone', 'LIKE', "%{$request->search}%");
                });
            });

        $totalRows = $providers->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $providers = $providers->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->get();

        foreach ($providers as $provider) {
            $item['total_purchase'] = DB::table('purchases')
                ->where('deleted_at', '=', null)
                ->where('provider_id', $provider->id)
                ->count();

            $item['total_amount'] = DB::table('purchases')
                ->where('deleted_at', '=', null)
                ->where('statut', 'received')
                ->where('provider_id', $provider->id)
                ->sum('GrandTotal');

            $item['total_paid'] = DB::table('purchases')
                ->where('deleted_at', '=', null)
                ->where('statut', 'received')
                ->where('provider_id', $provider->id)
                ->sum('paid_amount');

            $item['due'] = $item['total_amount'] - $item['total_paid'];

            $item['total_amount_return'] = DB::table('purchase_returns')
                ->where('deleted_at', '=', null)
                ->where('provider_id', $provider->id)
                ->sum('GrandTotal');

            $item['total_paid_return'] = DB::table('purchase_returns')
                ->where('deleted_at', '=', null)
                ->where('provider_id', $provider->id)
                ->sum('paid_amount');

            $item['return_Due'] = $item['total_amount_return'] - $item['total_paid_return'];

            $item['id'] = $provider->id;
            $item['name'] = $provider->name;
            $item['phone'] = $provider->phone;
            $item['code'] = $provider->code;

            $data[] = $item;
        }

        // Sort the built page for a computed column (total_purchase, due, …).
        if (!in_array($order, $realCols, true)) {
            $data = $this->sortRowsByKey($data, $order, $dir);
        }

        // ---- Whole-set stats + top-10 chart for the summary/visual.
        $purAgg = DB::table('purchases')
            ->whereNull('deleted_at')
            ->selectRaw("COUNT(*) as cnt,
                         COALESCE(SUM(CASE WHEN statut = 'received' THEN GrandTotal ELSE 0 END),0) as grand,
                         COALESCE(SUM(CASE WHEN statut = 'received' THEN paid_amount ELSE 0 END),0) as paid")
            ->first();
        $stats = [
            'suppliers' => (int) $totalRows,
            'purchases' => (int) ($purAgg->cnt ?? 0),
            'total' => round((float) ($purAgg->grand ?? 0), 2),
            'due' => round((float) (($purAgg->grand ?? 0) - ($purAgg->paid ?? 0)), 2),
        ];

        $chart = DB::table('purchases')
            ->join('providers', 'providers.id', '=', 'purchases.provider_id')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.statut', 'received')
            ->groupBy('purchases.provider_id', 'providers.name')
            ->orderByDesc(DB::raw('SUM(purchases.GrandTotal)'))
            ->limit(10)
            ->selectRaw('providers.name as name, COALESCE(SUM(purchases.GrandTotal),0) as amount')
            ->get();

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'stats' => $stats,
            'chart' => $chart,
        ]);

    }

    // -------------------- Get Purchases By Provider -------------\\

    public function Purchases_Provider(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);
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

        $purchases = Purchase::where('deleted_at', '=', null)
            ->with('provider', 'warehouse')
            ->where('provider_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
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
            $item['Ref'] = $purchase->Ref;
            $item['warehouse_name'] = $purchase['warehouse']->name;
            $item['provider_name'] = $purchase['provider']->name;
            $item['statut'] = $purchase->statut;
            $item['GrandTotal'] = $purchase->GrandTotal;
            $item['paid_amount'] = $purchase->paid_amount;
            $item['due'] = $purchase->GrandTotal - $purchase->paid_amount;
            $item['payment_status'] = $purchase->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'purchases' => $data,
        ]);

    }

    // -------------------- Get Payments By Provider -------------\\

    public function Payments_Provider(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);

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

        $payments = DB::table('payment_purchases')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            ->where('payment_purchases.deleted_at', '=', null)
            ->join('purchases', 'payment_purchases.purchase_id', '=', 'purchases.id')
            ->join('payment_methods', 'payment_purchases.payment_method_id', '=', 'payment_methods.id')
            ->where('purchases.provider_id', $request->id)
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('payment_purchases.Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_purchases.date', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_methods.name', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                'payment_purchases.date', 'payment_purchases.Ref AS Ref', 'purchases.Ref AS purchase_Ref',
                'payment_methods.name as payment_method', 'payment_purchases.montant'
            );

        // Opening-balance settlements belong to the supplier's payment history too.
        $openingPayments = DB::table('provider_opening_balance_payments')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('provider_opening_balance_payments.user_id', '=', Auth::user()->id);
                }
            })
            ->where('provider_opening_balance_payments.deleted_at', '=', null)
            ->leftJoin('payment_methods', 'provider_opening_balance_payments.payment_method_id', '=', 'payment_methods.id')
            ->where('provider_opening_balance_payments.provider_id', $request->id)
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('provider_opening_balance_payments.Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('provider_opening_balance_payments.date', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_methods.name', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                'provider_opening_balance_payments.date', 'provider_opening_balance_payments.Ref AS Ref',
                DB::raw("'(Opening Balance)' AS purchase_Ref"),
                'payment_methods.name as payment_method', 'provider_opening_balance_payments.montant'
            );

        $combined = DB::query()->fromSub($payments->unionAll($openingPayments), 'p');

        $totalRows = $combined->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $payments = $combined->offset($offSet)
            ->limit($perPage)
            ->orderBy('date', 'desc')
            ->get();

        return response()->json([
            'payments' => $payments,
            'totalRows' => $totalRows,
        ]);
    }

    // -------------------- Get Returns By Providers -------------\\

    public function Returns_Provider(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);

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

        $PurchaseReturn = PurchaseReturn::where('deleted_at', '=', null)
            ->with('purchase', 'provider', 'warehouse')
            ->where('provider_id', $request->id)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "$request->search")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('provider', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('purchase', function ($q) use ($request) {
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
            $item['provider_name'] = $Purchase_Return['provider']->name;
            $item['warehouse_name'] = $Purchase_Return['warehouse']->name;
            $item['GrandTotal'] = $Purchase_Return->GrandTotal;
            $item['paid_amount'] = $Purchase_Return->paid_amount;
            $item['due'] = $Purchase_Return->GrandTotal - $Purchase_Return->paid_amount;
            $item['payment_status'] = $Purchase_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'returns_supplier' => $data,
        ]);

    }

    // -------------------- Top 5 Suppliers -------------\\

    public function ToProviders(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);

        $results = DB::table('purchases')->where('purchases.deleted_at', '=', null)
            ->join('providers', 'purchases.provider_id', '=', 'providers.id')
            ->select(DB::raw('providers.name'), DB::raw('count(*) as count'))
            ->groupBy('providers.name')
            ->orderBy('count', 'desc')
            ->take(5)
            ->get();

        $data = [];
        $providers = [];
        foreach ($results as $result) {
            $providers[] = $result->name;
            $data[] = $result->count;
        }
        $data[] = 0;

        return response()->json(['providers' => $providers, 'data' => $data]);
    }

    // ------------- download_report_provider_pdf -----------\\

    public function download_report_provider_pdf(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_suppliers', Provider::class);

        $helpers = new helpers;
        $provider = Provider::where('deleted_at', '=', null)->findOrFail($id);

        $purchases = Purchase::where('deleted_at', '=', null)
            ->where('payment_statut', '!=', 'paid')
            ->where('provider_id', $id)
            ->get();

        $purchases_details = [];

        foreach ($purchases as $purchase) {

            $item_purchase['date'] = $purchase['date'];
            $item_purchase['Ref'] = $purchase['Ref'];
            $item_purchase['GrandTotal'] = number_format($purchase['GrandTotal'], helpers::price_decimals(), '.', '');
            $item_purchase['paid_amount'] = number_format($purchase['paid_amount'], helpers::price_decimals(), '.', '');
            $item_purchase['due'] = number_format($item_purchase['GrandTotal'] - $item_purchase['paid_amount'], helpers::price_decimals(), '.', '');
            $item_purchase['payment_status'] = $purchase['payment_statut'];

            $purchases_details[] = $item_purchase;
        }

        $data['provider_name'] = $provider->name;
        $data['phone'] = $provider->phone;

        $data['total_purchase'] = DB::table('purchases')->where('deleted_at', '=', null)->where('provider_id', $id)->count();

        $data['total_amount'] = DB::table('purchases')
            ->where('deleted_at', '=', null)
            ->where('statut', 'received')
            ->where('provider_id', $id)
            ->sum('GrandTotal');

        $data['total_paid'] = DB::table('purchases')
            ->where('deleted_at', '=', null)
            ->where('statut', 'received')
            ->where('provider_id', $id)
            ->sum('paid_amount');

        $data['due'] = $data['total_amount'] - $data['total_paid'];

        $data['total_amount_return'] = DB::table('purchase_returns')
            ->where('deleted_at', '=', null)
            ->where('provider_id', $id)
            ->sum('GrandTotal');

        $data['total_paid_return'] = DB::table('purchase_returns')
            ->where('deleted_at', '=', null)
            ->where('provider_id', $id)
            ->sum('paid_amount');

        $data['return_Due'] = $data['total_amount_return'] - $data['total_paid_return'];

        $symbol = $helpers->Get_Currency();
        $settings = Setting::where('deleted_at', '=', null)->first();

        $html = view('pdf.report_provider_pdf', [
            'symbol' => $symbol,
            'provider' => $data,
            'purchases' => $purchases_details,
            'setting' => $settings,
        ])->render();

        $arabic = new Arabic;
        $p = $arabic->arIdentify($html);
        for ($i = count($p) - 1; $i >= 0; $i -= 2) {
            $utf8ar = $arabic->utf8Glyphs(substr($html, $p[$i - 1], $p[$i] - $p[$i - 1]));
            $html = substr_replace($html, $utf8ar, $p[$i - 1], $p[$i] - $p[$i - 1]);
        }

        $pdf = \PDF::loadHTML($html, 'UTF-8');

        return $pdf->download('report_provider.pdf');

    }

    public function topSuppliersReport(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Top_Suppliers_Report', Provider::class);

        // Dates (safe, quoted)
        $start = $request->from ? Carbon::parse($request->from.' 00:00:00') : now()->startOfMonth();
        $end = $request->to ? Carbon::parse($request->to.' 23:59:59') : now()->endOfMonth();

        // User warehouse scope
        $user = auth()->user();
        if ($user->is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
            $array_warehouses_id = $warehouses->pluck('id')->all();
        } else {
            $array_warehouses_id = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->all();
            $warehouses = Warehouse::whereNull('deleted_at')->whereIn('id', $array_warehouses_id)->orderBy('name')->get(['id', 'name']);
        }

        // Filters
        $warehouseId = $request->integer('warehouse_id') ?: null;
        $search = trim((string) $request->get('search', ''));

        // Header base (purchases)
        $hdr = DB::table('purchases as h')
            ->whereNull('h.deleted_at')
            ->where('h.statut', 'received')
            ->whereBetween(DB::raw("COALESCE(CONCAT(h.date,' ',IFNULL(h.time,'00:00:00')), h.created_at)"), [$start->toDateTimeString(), $end->toDateTimeString()])
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->when(! $warehouseId, fn ($q) => $q->whereIn('h.warehouse_id', $array_warehouses_id));

        // VALUE by supplier (sum GrandTotal, count orders)
        $valueAgg = (clone $hdr)
            ->groupBy('h.provider_id')
            ->selectRaw('h.provider_id, SUM(h.GrandTotal) as value_sum, COUNT(*) as orders_count');

        // QTY by supplier (sum details quantity)
        $qtyAgg = DB::table('purchase_details as d')
            ->join('purchases as h', 'h.id', '=', 'd.purchase_id')
            ->whereNull('h.deleted_at')
            ->where('h.statut', 'received')
            ->whereBetween(DB::raw("COALESCE(CONCAT(h.date,' ',IFNULL(h.time,'00:00:00')), h.created_at)"), [$start->toDateTimeString(), $end->toDateTimeString()])
            ->when($warehouseId, fn ($q) => $q->where('h.warehouse_id', $warehouseId))
            ->when(! $warehouseId, fn ($q) => $q->whereIn('h.warehouse_id', $array_warehouses_id))
            ->groupBy('h.provider_id')
            ->selectRaw('h.provider_id, COALESCE(SUM(d.quantity),0) as qty_sum');

        // Join + supplier names (assuming table 'providers')
        $base = DB::query()
            ->fromSub($valueAgg, 'v')
            ->leftJoinSub($qtyAgg, 'q', 'q.provider_id', '=', 'v.provider_id')
            ->join('providers as s', 's.id', '=', 'v.provider_id')
            ->selectRaw('s.id as supplier_id, s.name as supplier')
            ->selectRaw('v.orders_count, v.value_sum, COALESCE(q.qty_sum,0) as qty_sum')
            ->selectRaw('CASE WHEN v.orders_count>0 THEN v.value_sum / v.orders_count ELSE 0 END as avg_value')
            ->when($search !== '', fn ($q) => $q->where('s.name', 'LIKE', "%{$search}%"));

        // KPIs
        $kpis = [
            'vendors_count' => (clone $base)->count(),
            'total_purchases' => (clone $hdr)->count(),
            'total_qty' => (float) DB::query()->fromSub($qtyAgg, 'qq')->sum('qty_sum'),
            'total_spend' => (float) DB::query()->fromSub($valueAgg, 'vv')->sum('value_sum'),
        ];

        // Charts: Top 10 by value & qty
        $topByValue = (clone $base)->orderBy('value_sum', 'desc')->limit(10)->get();
        $topByQty = (clone $base)->orderBy('qty_sum','desc')->limit(10)->get();

        // Table (pagination + sorting)
        $perPage = max(1, (int) ($request->get('limit', 10)));
        $page = max(1, (int) ($request->get('page', 1)));
        $offset = ($page - 1) * $perPage;
        $sortField = $request->get('SortField','value_sum');
        $sortType = strtolower($request->get('SortType','desc')) === 'asc' ? 'asc' : 'desc';
        $sortable = ['supplier', 'orders_count', 'qty_sum', 'value_sum', 'avg_value'];

        $tableTotal = (clone $base)->count();

        $rows = (clone $base)
            ->orderBy(in_array($sortField,$sortable,true) ? $sortField : 'value_sum', $sortType)
            ->offset($offset)->limit($perPage)
            ->get()
            ->map(function ($r) {
                return [
                    'supplier_id' => (int) $r->supplier_id,
                    'supplier' => $r->supplier,
                    'orders_count' => (int) $r->orders_count,
                    'qty_sum' => (float) $r->qty_sum,
                    'value_sum' => (float) $r->value_sum,
                    'avg_value' => (float) $r->avg_value,
                ];
            });

        return response()->json([
            'data' => [
                'kpis' => $kpis,
                'topByValue' => $topByValue,
                'topByQty' => $topByQty,
                'rows' => $rows,
                'totalRows' => $tableTotal,
                'range' => ['from' => $start->toDateString(), 'to' => $end->toDateString()],
            ],
            'warehouses' => $warehouses,
        ]);
    }
}
