<?php

namespace App\Http\Controllers;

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

class ReportController extends BaseController
{
    use CalculatesCogsAndAverageCost;
    use SortsReportRows;
    // ----------- Get Last 5 Sales --------------\\

    public function Get_last_Sales()
    {

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $Sales = Sale::with('details', 'client', 'facture')->where('deleted_at', '=', null)
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            ->orderBy('id', 'desc')
            ->take(5)
            ->get();

        foreach ($Sales as $Sale) {

            $item['Ref'] = $Sale['Ref'];
            $item['statut'] = $Sale['statut'];
            $item['client_name'] = $Sale['client']['name'];
            $item['GrandTotal'] = $Sale['GrandTotal'];
            $item['paid_amount'] = $Sale['paid_amount'];
            $item['due'] = $Sale['GrandTotal'] - $Sale['paid_amount'];
            $item['payment_status'] = $Sale['payment_statut'];

            $data[] = $item;
        }

        return response()->json($data);
    }

    public function Client_Report(request $request)
    {
        return app(Reports\CustomerReportController::class)->Client_Report($request);
    }

    public function Client_Report_detail(request $request, $id)
    {
        return app(Reports\CustomerReportController::class)->Client_Report_detail($request, $id);
    }

    public function Provider_Report_detail(request $request, $id)
    {
        return app(Reports\PurchaseReportController::class)->Provider_Report_detail($request, $id);
    }

    public function Sales_Client(request $request)
    {
        return app(Reports\CustomerReportController::class)->Sales_Client($request);
    }

    public function Payments_Client(request $request)
    {
        return app(Reports\CustomerReportController::class)->Payments_Client($request);
    }

    public function Quotations_Client(request $request)
    {
        return app(Reports\CustomerReportController::class)->Quotations_Client($request);
    }

    public function Returns_Client(request $request)
    {
        return app(Reports\CustomerReportController::class)->Returns_Client($request);
    }

    public function Report_Purchases(Request $request)
    {
        return app(Reports\PurchaseReportController::class)->Report_Purchases($request);
    }

    // ------------- Show Report SALES -----------\\

  public function Report_Sales(Request $request)
{
    $this->authorizeForUser($request->user('api'), 'Reports_sales', Sale::class);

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
        5 => '=',
    ];
    $columns = [
        0 => 'Ref',
        1 => 'statut',
        2 => 'client_id',
        3 => 'payment_statut',
        4 => 'warehouse_id',
        5 => 'warehouse_id',
    ];

    $data = [];

    // Optional time filter (same as seller_report)
    $start_time = $request->start_time;
    $end_time = $request->end_time;
    if (! empty($start_time) && strlen($start_time) === 5) {
        $start_time .= ':00';
    }
    if (! empty($end_time) && strlen($end_time) === 5) {
        $end_time .= ':59';
    }

    $startDateTime = null;
    $endDateTime = null;
    if ($request->filled('from')) {
        $startDateTime = $request->from . ' ' . (! empty($start_time) ? $start_time : '00:00:00');
    }
    if ($request->filled('to')) {
        $endDateTime = $request->to . ' ' . (! empty($end_time) ? $end_time : '23:59:59');
    }

    $Sales = Sale::select('sales.*')
        ->with('facture.payment_method', 'client', 'warehouse', 'user')
        ->join('clients', 'sales.client_id', '=', 'clients.id')
        ->whereNull('sales.deleted_at')
        // ✅ warehouse restriction
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
        });

    // Date range is OPTIONAL: the legacy page always sent from/to, the new SPA
    // may send none (all time) or only one bound. BETWEEN NULL AND NULL matches
    // nothing, so only filter with the bounds actually provided.
    if ($startDateTime && $endDateTime) {
        $Sales->whereBetween(
            DB::raw("CONCAT(sales.date, ' ', COALESCE(sales.time, '12:00:00'))"),
            [$startDateTime, $endDateTime]
        );
    } elseif ($startDateTime) {
        $Sales->where('sales.date', '>=', $request->from);
    } elseif ($endDateTime) {
        $Sales->where('sales.date', '<=', $request->to);
    }

    //  Check If User Has Permission Show All Records
    // (kept your existing helper usage)
    $Sales = $helpers->Show_Records($Sales);

    // Multiple Filter
    $Filtred = $helpers->filter($Sales, $columns, $param, $request)
        // Search With Multiple Param
        ->where(function ($query) use ($request) {
            return $query->when($request->filled('search'), function ($query) use ($request) {
                return $query->where('Ref', 'LIKE', "%{$request->search}%")
                    ->orWhere('statut', 'LIKE', "%{$request->search}%")
                    ->orWhere('GrandTotal', $request->search)
                    ->orWhere('payment_statut', 'like', "%{$request->search}%")
                    ->orWhere('shipping_status', 'like', "%{$request->search}%")
                    ->orWhere(function ($query) use ($request) {
                        return $query->whereHas('client', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    })
                    ->orWhere(function ($query) use ($request) {
                        return $query->whereHas('user', function ($q) use ($request) {
                            $q->where('username', 'LIKE', "%{$request->search}%");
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
    $sumGrandTotal = (clone $Filtred)->sum('sales.GrandTotal');
    $sumPaid = (clone $Filtred)->sum('sales.paid_amount');
    $summary = [
        'count' => $totalRows,
        'total' => $sumGrandTotal,
        'paid' => $sumPaid,
        'due' => $sumGrandTotal - $sumPaid,
    ];

    // Daily trend over the whole filtered set. Work on the BASE query builder
    // (joins + wheres, no model hydration/eager loads) with the select reset,
    // so the aggregate doesn't collide with `sales.*`.
    $tsQuery = (clone $Filtred)->getQuery();
    $tsQuery->columns = null;
    $timeseries = $tsQuery
        ->selectRaw('sales.date as d, ROUND(SUM(sales.GrandTotal), 2) as amount, ROUND(SUM(sales.paid_amount), 2) as paid')
        ->groupBy('sales.date')
        ->orderBy('sales.date')
        ->get();

    // Paid / partial / unpaid mix (count + amounts) for the breakdown donut.
    $pbQuery = (clone $Filtred)->getQuery();
    $pbQuery->columns = null;
    $payment_breakdown = $pbQuery
        ->selectRaw('sales.payment_statut as status, COUNT(*) as count, ROUND(SUM(sales.GrandTotal), 2) as amount')
        ->groupBy('sales.payment_statut')
        ->get();

    // `due` is not a column (GrandTotal - paid_amount); order by the expression.
    $Sales = $Filtred->offset($offSet)
        ->limit($perPage)
        ->when($order === 'due', function ($q) use ($dir) {
            $q->orderByRaw('(sales.GrandTotal - sales.paid_amount) ' . ($dir ?: 'desc'));
        }, function ($q) use ($order, $dir) {
            $q->orderBy('sales.' . ($order ?: 'id'), $dir ?: 'desc');
        })
        ->get();

    foreach ($Sales as $Sale) {

        $item['id'] = $Sale['id'];
        $item['date'] = $Sale['date'];
        $item['time'] = $Sale['time'] ?? null;
        $item['Ref'] = $Sale['Ref'];
        $item['statut'] = $Sale['statut'];
        $item['discount'] = $Sale['discount'];
        $item['shipping'] = $Sale['shipping'];
        $item['warehouse_name'] = $Sale['warehouse']['name'];
        $item['client_name'] = $Sale['client']['name'];
        $item['client_email'] = $Sale['client']['email'];
        $item['client_tele'] = $Sale['client']['phone'];
        $item['client_code'] = $Sale['client']['code'];
        $item['client_adr'] = $Sale['client']['adresse'];
        $item['GrandTotal'] = $Sale['GrandTotal'];
        $item['paid_amount'] = $Sale['paid_amount'];
        $item['due'] = $Sale['GrandTotal'] - $Sale['paid_amount'];
        $item['payment_status'] = $Sale['payment_statut'];
        $item['payment_methods'] = $Sale['facture']
            ->map(function ($payment) {
                return optional($payment->payment_method)->name;
            })
            ->filter()
            ->unique()
            ->implode(', ');
        $item['user_name'] = optional($Sale['user'])->username ?? '---';

        $data[] = $item;
    }

    $customers = client::whereNull('deleted_at')->get(['id', 'name']);
    $sellers = User::whereNull('deleted_at')->get(['id', 'username']);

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
        'sales' => $data,
        'summary' => $summary,
        'timeseries' => $timeseries,
        'payment_breakdown' => $payment_breakdown,
        'sellers' => $sellers,
        'customers' => $customers,
        'warehouses' => $warehouses,
    ]);
}


    /**
     * Warranty / Guarantee Report: sold items with warranty_date and guarantee_date.
     * Filters: date range (sale date), customer, warehouse, product, status (Active / Expiring Soon / Expired).
     */
    public function warrantyGuaranteeReport(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'report_warranty', Sale::class);

        $perPage = $request->limit ?? 10;
        $pageStart = (int) \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField ?? 'sale_date';
        $dir = in_array(strtolower($request->SortType ?? 'desc'), ['asc', 'desc'], true) ? $request->SortType : 'desc';
        $allowedSort = ['sale_date', 'Ref', 'product_name', 'quantity', 'client_name', 'warehouse_name', 'warranty_date', 'guarantee_date', 'days_remaining', 'status'];
        if (! in_array($order, $allowedSort, true)) {
            $order = 'sale_date';
        }

        $helpers = new helpers;
        $today = Carbon::today();
        // Normalize date filter to Y-m-d (avoid timezone/invalid input issues)
        $from = $request->filled('from')
            ? Carbon::parse($request->from)->toDateString()
            : $today->copy()->subDays(30)->toDateString();
        $to = $request->filled('to')
            ? Carbon::parse($request->to)->toDateString()
            : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        $baseQuery = SaleDetail::query()
            ->whereHas('sale', function ($q) use ($request, $helpers, $from, $to) {
                $q->whereNull('sales.deleted_at')
                    ->whereBetween('sales.date', [$from, $to]);
                $helpers->Show_Records($q);
            });

        if ($request->filled('client_id')) {
            $baseQuery->whereHas('sale', fn ($q) => $q->where('sales.client_id', $request->client_id));
        }
        if ($request->filled('warehouse_id')) {
            $baseQuery->whereHas('sale', fn ($q) => $q->where('sales.warehouse_id', $request->warehouse_id));
        }
        if ($request->filled('product_id')) {
            $baseQuery->where('sale_details.product_id', $request->product_id);
        }
        if ($request->filled('search')) {
            $term = '%'.$request->search.'%';
            $baseQuery->where(function ($q) use ($term) {
                $q->whereHas('sale', fn ($sq) => $sq->where('Ref', 'like', $term)->orWhereHas('client', fn ($cq) => $cq->where('name', 'like', $term)))
                    ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', $term));
            });
        }

        // Summary + expiry timeline over the WHOLE filtered set (status is
        // PHP-computed, so scan just the two coverage-date columns; the status
        // rules here mirror the row loop below exactly).
        $covRows = (clone $baseQuery)->get(['sale_details.warranty_date', 'sale_details.guarantee_date']);
        $summary = [
            'total' => $covRows->count(),
            'active' => 0,
            'expiring_soon' => 0,
            'expired' => 0,
            'no_coverage' => 0,
        ];
        $expiryBuckets = [];
        foreach ($covRows as $covRow) {
            $wd = $covRow->warranty_date ? Carbon::parse($covRow->warranty_date) : null;
            $gd = $covRow->guarantee_date ? Carbon::parse($covRow->guarantee_date) : null;
            $future = array_values(array_filter([$wd, $gd], fn ($d) => $d && $d->gte($today)));
            $past = array_values(array_filter([$wd, $gd], fn ($d) => $d && $d->lt($today)));
            if ($future !== []) {
                $days = (int) min(array_map(fn ($d) => $today->diffInDays($d), $future));
                $expiryDate = min($future);
                $key = $days <= 30 ? 'expiring_soon' : 'active';
            } elseif ($past !== []) {
                $expiryDate = max($past);
                $key = 'expired';
            } else {
                $expiryDate = null;
                $key = 'no_coverage';
            }
            $summary[$key]++;
            if ($expiryDate) {
                $month = $expiryDate->format('Y-m');
                $expiryBuckets[$month] = ($expiryBuckets[$month] ?? 0) + 1;
            }
        }
        ksort($expiryBuckets);
        $expiry_timeline = [];
        foreach ($expiryBuckets as $month => $count) {
            $expiry_timeline[] = ['m' => $month, 'count' => $count];
        }

        $sortFieldMap = [
            'sale_date' => 'sales.date',
            'Ref' => 'sales.Ref',
            'product_name' => 'products.name',
            'quantity' => 'sale_details.quantity',
            'client_name' => 'clients.name',
            'warehouse_name' => 'warehouses.name',
            'warranty_date' => 'sale_details.warranty_date',
            'guarantee_date' => 'sale_details.guarantee_date',
        ];
        $orderColumn = $sortFieldMap[$order] ?? 'sales.date';
        if (in_array($order, ['days_remaining', 'status'], true)) {
            $orderColumn = 'sale_details.warranty_date';
        }

        // When status filter is set we must compute status in PHP, so fetch all matching rows then filter and paginate in memory
        $fetchLimit = $request->filled('status') ? 100000 : (int) $perPage;
        $fetchOffset = $request->filled('status') ? 0 : $offSet;

        $getQuery = (clone $baseQuery)->join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->join('products', 'sale_details.product_id', '=', 'products.id')
            ->join('clients', 'sales.client_id', '=', 'clients.id')
            ->join('warehouses', 'sales.warehouse_id', '=', 'warehouses.id')
            ->select([
                'sale_details.id',
                'sale_details.sale_id',
                'sale_details.product_id',
                'sale_details.quantity',
                'sale_details.warranty_date',
                'sale_details.guarantee_date',
                'sale_details.date as detail_date',
                'sales.date as sale_date',
                'sales.Ref',
                'products.name as product_name',
                'clients.name as client_name',
                'warehouses.name as warehouse_name',
            ])
            ->orderBy($orderColumn, $dir)
            ->offset($fetchOffset)
            ->limit($fetchLimit);
        $items = $getQuery->get();

        $data = [];
        $expiringDays = 30;
        $allFiltered = [];
        foreach ($items as $row) {
            $warrantyDate = $row->warranty_date ? Carbon::parse($row->warranty_date) : null;
            $guaranteeDate = $row->guarantee_date ? Carbon::parse($row->guarantee_date) : null;
            $futureDates = array_filter([
                $warrantyDate && $warrantyDate->gte($today) ? $today->diffInDays($warrantyDate) : null,
                $guaranteeDate && $guaranteeDate->gte($today) ? $today->diffInDays($guaranteeDate) : null,
            ], fn ($d) => $d !== null);
            $daysRemaining = $futureDates !== [] ? (int) min($futureDates) : (($warrantyDate && $warrantyDate->lt($today)) || ($guaranteeDate && $guaranteeDate->lt($today)) ? 0 : null);
            if ($daysRemaining === null && $warrantyDate && $guaranteeDate && $warrantyDate->lt($today) && $guaranteeDate->lt($today)) {
                $daysRemaining = 0;
            }
            $status = 'active';
            if ($daysRemaining === null) {
                $status = (! $warrantyDate && ! $guaranteeDate) ? 'no_coverage' : 'active';
            } elseif ($daysRemaining <= 0) {
                $status = 'expired';
            } elseif ($daysRemaining <= $expiringDays) {
                $status = 'expiring_soon';
            }

            if ($request->filled('status')) {
                $want = $request->status;
                if ($want !== $status) {
                    continue;
                }
            }

            $item = [
                'id' => $row->id,
                'sale_id' => $row->sale_id,
                'Ref' => $row->Ref,
                'sale_date' => $row->sale_date,
                'product_name' => $row->product_name,
                'quantity' => (float) $row->quantity,
                'client_name' => $row->client_name,
                'warehouse_name' => $row->warehouse_name,
                'warranty_date' => $row->warranty_date,
                'guarantee_date' => $row->guarantee_date,
                'days_remaining' => $daysRemaining,
                'status' => $status,
            ];
            $allFiltered[] = $item;
        }

        if ($request->filled('status')) {
            $totalRows = count($allFiltered);
            $data = array_slice($allFiltered, $offSet, (int) $perPage);
        } else {
            $totalRows = $baseQuery->count();
            $data = $allFiltered;
        }

        if ($perPage === '-1' || $perPage < 1) {
            $perPage = max(1, $totalRows);
        }

        $customers = Client::where('deleted_at', null)->get(['id', 'name']);
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', null)->get(['id', 'name']);
        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }
        $products = Product::where('deleted_at', null)->get(['id', 'name']);

        return response()->json([
            'totalRows' => $totalRows,
            'rows' => $data,
            'summary' => $summary,
            'expiry_timeline' => $expiry_timeline,
            'customers' => $customers,
            'warehouses' => $warehouses,
            'products' => $products,
        ]);
    }

    public function Providers_Report(request $request)
    {
        return app(Reports\PurchaseReportController::class)->Providers_Report($request);
    }

    public function Purchases_Provider(request $request)
    {
        return app(Reports\PurchaseReportController::class)->Purchases_Provider($request);
    }

    public function Payments_Provider(request $request)
    {
        return app(Reports\PurchaseReportController::class)->Payments_Provider($request);
    }

    public function Returns_Provider(request $request)
    {
        return app(Reports\PurchaseReportController::class)->Returns_Provider($request);
    }

    public function ToProviders(Request $request)
    {
        return app(Reports\PurchaseReportController::class)->ToProviders($request);
    }

    public function Warehouse_Report(Request $request)
    {
        return app(Reports\WarehouseReportController::class)->Warehouse_Report($request);
    }

    public function Internal_Location_Report(Request $request)
    {
        return app(Reports\WarehouseReportController::class)->Internal_Location_Report($request);
    }

    public function Sales_Warehouse(request $request)
    {
        return app(Reports\WarehouseReportController::class)->Sales_Warehouse($request);
    }

    public function Purchases_Warehouse(request $request)
    {
        return app(Reports\WarehouseReportController::class)->Purchases_Warehouse($request);
    }

    public function Quotations_Warehouse(request $request)
    {
        return app(Reports\WarehouseReportController::class)->Quotations_Warehouse($request);
    }

    public function Returns_Sale_Warehouse(request $request)
    {
        return app(Reports\WarehouseReportController::class)->Returns_Sale_Warehouse($request);
    }

    public function Returns_Purchase_Warehouse(Request $request)
    {
        return app(Reports\WarehouseReportController::class)->Returns_Purchase_Warehouse($request);
    }

    public function Expenses_Warehouse(Request $request)
    {
        return app(Reports\WarehouseReportController::class)->Expenses_Warehouse($request);
    }

    public function Warhouse_Count_Stock(Request $request)
    {
        return app(Reports\WarehouseReportController::class)->Warhouse_Count_Stock($request);
    }

    public function count_quantity_alert(request $request)
    {
        return app(Reports\WarehouseReportController::class)->count_quantity_alert($request);
    }

    // -----------------Profit And Loss ---------------------------\\

    public function ProfitAndLoss(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Reports_profit', Client::class);

        $start = Carbon::parse($request->from)->toDateString();
        $end = Carbon::parse($request->to)->toDateString();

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
        if ($warehouseId && ! in_array($warehouseId, array_map('intval', $warehouseIds), true)) {
            $warehouseId = 0; // not one of the user's warehouses
        }

        // Helper closures
        $applyWarehouse = fn ($q) => $warehouseId
            ? $q->where('warehouse_id', $warehouseId)
            : $q->whereIn('warehouse_id', $warehouseIds);

        // -------------------- Profit (single definition, see ProfitService) --------------------
        // Warehouse-scoped, not per-seller: a P&L that drops other cashiers' sales
        // while subtracting the whole branch's expenses would be misleading.
        $profit = app(\App\Services\ProfitService::class)->summary($start, $end, $warehouseId ?: null, array_map('intval', $warehouseIds));

        // -------------------- Aggregates --------------------

        // Sales
        $salesAgg = Sale::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum, COUNT(*) AS nmbr,
                COALESCE(SUM(TaxNet),0) AS tax, COALESCE(SUM(discount),0) AS discount, COALESCE(SUM(shipping),0) AS shipping')
            ->first();

        // Purchases (received)
        $purchAgg = Purchase::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum, COUNT(*) AS nmbr,
                COALESCE(SUM(TaxNet),0) AS tax, COALESCE(SUM(discount),0) AS discount, COALESCE(SUM(shipping),0) AS shipping')
            ->first();

        // Sales returns (received)
        $saleRetAgg = SaleReturn::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum, COUNT(*) AS nmbr')
            ->first();

        // Purchase returns (completed)
        $purchRetAgg = PurchaseReturn::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum, COUNT(*) AS nmbr')
            ->first();

        // Payment sales (JOIN for warehouse filter)
        $paySales = PaymentSale::join('sales as s', 's.id', '=', 'payment_sales.sale_id')
            ->whereNull('payment_sales.deleted_at')
            ->whereBetween('payment_sales.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('s.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(payment_sales.montant),0) AS sum')
            ->value('sum');

        // Payment sale returns
        $paySaleRet = PaymentSaleReturns::join('sale_returns as sr', 'sr.id', '=', 'payment_sale_returns.sale_return_id')
            ->whereNull('payment_sale_returns.deleted_at')
            ->whereBetween('payment_sale_returns.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('sr.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('sr.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(payment_sale_returns.montant),0) AS sum')
            ->value('sum');

        // Payment purchase returns
        $payPurchRet = PaymentPurchaseReturns::join('purchase_returns as pr', 'pr.id', '=', 'payment_purchase_returns.purchase_return_id')
            ->whereNull('payment_purchase_returns.deleted_at')
            ->whereBetween('payment_purchase_returns.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('pr.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('pr.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(payment_purchase_returns.montant),0) AS sum')
            ->value('sum');

        // Payment purchases
        $payPurch = PaymentPurchase::join('purchases as p', 'p.id', '=', 'payment_purchases.purchase_id')
            ->whereNull('payment_purchases.deleted_at')
            ->whereBetween('payment_purchases.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('p.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('p.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(payment_purchases.montant),0) AS sum')
            ->value('sum');

        // Expenses
        $expenses = Expense::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(amount),0) AS sum')
            ->value('sum');

        // Opening-balance settlements: debt collection, not revenue — they feed the
        // cash figures only, never profit. No warehouse on these tables, so they are
        // included regardless of the warehouse filter (company-level cash movements).
        $payClientOpening = (float) PaymentOpeningBalance::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])
            ->sum('montant');

        $payProviderOpening = (float) ProviderPaymentOpeningBalance::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])
            ->sum('montant');

        // -------------------- Service / repair jobs --------------------
        // Repair work does not pass through sales; ProfitService adds its revenue
        // and parts cost to profit.
        $service = [
            'revenue' => $profit['service_revenue'], 'parts_cost' => $profit['service_parts_cost'],
            'profit' => round($profit['service_revenue'] - $profit['service_parts_cost'], 2), 'count' => $profit['service_count'],
        ];

        // Cash actually collected on service jobs, so PaiementsNet reconciles with the
        // service revenue now feeding profit.
        $payService = ServiceJobPayment::join('service_jobs as sj', 'sj.id', '=', 'service_job_payments.service_job_id')
            ->whereNull('service_job_payments.deleted_at')
            ->whereNull('sj.deleted_at')
            ->whereBetween('service_job_payments.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('sj.warehouse_id', $warehouseId),
                fn ($q) => $q->where(fn ($w) => $w->whereIn('sj.warehouse_id', $warehouseIds)->orWhereNull('sj.warehouse_id')))
            ->selectRaw('COALESCE(SUM(service_job_payments.montant),0) AS sum')
            ->value('sum');

        // -------------------- Expense breakdown by category --------------------
        $expensesByCategory = Expense::leftJoin('expense_categories', 'expenses.expense_category_id', '=', 'expense_categories.id')
            ->whereNull('expenses.deleted_at')
            ->whereBetween('expenses.date', [$start, $end])
            ->when($warehouseId, fn ($q) => $q->where('expenses.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('expenses.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(expense_categories.name, "---") AS name, COALESCE(SUM(expenses.amount),0) AS amount')
            ->groupBy('name')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'amount' => (float) $r->amount]);

        // -------------------- Daily timeseries (sales / purchases / returns / expenses) ----
        $byDate = [];
        $addSeries = function ($rows, string $key) use (&$byDate) {
            foreach ($rows as $r) {
                $d = (string) $r->d;
                if (! isset($byDate[$d])) {
                    $byDate[$d] = ['date' => $d, 'sales' => 0.0, 'purchases' => 0.0, 'returns' => 0.0, 'expenses' => 0.0];
                }
                $byDate[$d][$key] += (float) $r->t;
            }
        };

        $addSeries(Sale::whereNull('deleted_at')->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])->where($applyWarehouse)
            ->selectRaw('DATE(date) AS d, COALESCE(SUM(GrandTotal),0) AS t')->groupBy('d')->get(), 'sales');

        $addSeries(Purchase::whereNull('deleted_at')->where('statut', 'received')
            ->whereBetween('date', [$start, $end])->where($applyWarehouse)
            ->selectRaw('DATE(date) AS d, COALESCE(SUM(GrandTotal),0) AS t')->groupBy('d')->get(), 'purchases');

        $addSeries(SaleReturn::whereNull('deleted_at')->where('statut', 'received')
            ->whereBetween('date', [$start, $end])->where($applyWarehouse)
            ->selectRaw('DATE(date) AS d, COALESCE(SUM(GrandTotal),0) AS t')->groupBy('d')->get(), 'returns');

        $addSeries(Expense::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])->where($applyWarehouse)
            ->selectRaw('DATE(date) AS d, COALESCE(SUM(amount),0) AS t')->groupBy('d')->get(), 'expenses');

        ksort($byDate);
        $timeseries = array_values($byDate);

        // -------------------- Compose response (numeric; format in UI) --------------------
        $salesSum = (float) $salesAgg->sum;
        $purchSum = (float) $purchAgg->sum;
        $saleRetSum = (float) $saleRetAgg->sum;
        $purchRetSum = (float) $purchRetAgg->sum;

        $data = [
            'sales_sum' => $salesSum,
            'sales_count' => (int) $salesAgg->nmbr,
            'sales_tax_sum' => (float) $salesAgg->tax,
            'sales_discount_sum' => (float) $salesAgg->discount,
            'sales_shipping_sum' => (float) $salesAgg->shipping,
            'purchases_sum' => (float) $purchSum,
            'purchases_count' => (int) $purchAgg->nmbr,
            'purchases_tax_sum' => (float) $purchAgg->tax,
            'purchases_discount_sum' => (float) $purchAgg->discount,
            'purchases_shipping_sum' => (float) $purchAgg->shipping,
            'returns_sales_sum' => (float) $saleRetSum,
            'returns_sales_count' => (int) $saleRetAgg->nmbr,
            'returns_purchases_sum' => (float) $purchRetSum,
            'returns_purchases_count' => (int) $purchRetAgg->nmbr,

            'paiement_sales' => (float) $paySales,
            'PaymentSaleReturns' => (float) $paySaleRet,
            'PaymentPurchaseReturns' => (float) $payPurchRet,
            'paiement_purchases' => (float) $payPurch,
            'paiement_client_opening' => $payClientOpening,
            'paiement_provider_opening' => $payProviderOpening,
            'expenses_sum' => (float) $expenses,

            // Canonical profit figures (ProfitService). The KPI cards, the income
            // statement and the exports all read these.
            'sales_net' => $profit['sales_net'],
            'returns_sales_net' => $profit['returns_net'],
            'net_revenue' => $profit['net_revenue'],
            'cogs_sold_fifo' => $profit['cogs_sold_fifo'],
            'cogs_sold_avg' => $profit['cogs_sold_avg'],
            'cogs_returned' => $profit['cogs_returned'],
            'gross_profit_fifo' => $profit['gross_profit_fifo'],
            'gross_profit_avg' => $profit['gross_profit_avg'],

            // Net COGS: cost of sold qty minus cost of returned qty.
            'product_cost_fifo' => $profit['cogs_fifo'],
            'averagecost' => $profit['cogs_avg'],

            'service_revenue_sum' => (float) $service['revenue'],
            'service_parts_cost' => (float) $service['parts_cost'],
            'service_profit' => (float) $service['profit'],
            'service_jobs_count' => (int) $service['count'],
            'paiement_service_jobs' => (float) $payService,

            'profit_fifo' => $profit['net_profit_fifo'],
            'profit_average_cost' => $profit['net_profit_avg'],

            'payment_received' => (float) ($paySales + $payPurchRet + $payService + $payClientOpening),
            'payment_sent' => (float) ($payPurch + $paySaleRet + $expenses + $payProviderOpening),
            'paiement_net' => (float) (($paySales + $payPurchRet + $payService + $payClientOpening) - ($payPurch + $paySaleRet + $expenses + $payProviderOpening)),

            'total_revenue' => $profit['net_revenue'],

            'expenses_by_category' => $expensesByCategory,
        ];

        return response()->json([
            'data' => $data,
            'warehouses' => $warehouses,
            'timeseries' => $timeseries,
        ]);
    }



        // ----------------- Analytics Summary Report -----------------------\\

    public function analyticsSummary(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Reports_profit', Client::class);

        // Date range (default to last 30 days if not provided)
        $start = $request->filled('from') 
            ? Carbon::parse($request->from)->toDateString() 
            : Carbon::now()->subDays(29)->toDateString();
        $end = $request->filled('to') 
            ? Carbon::parse($request->to)->toDateString() 
            : Carbon::now()->toDateString();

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

        // Helper closures
        $applyWarehouse = fn ($q) => $warehouseId
            ? $q->where('warehouse_id', $warehouseId)
            : $q->whereIn('warehouse_id', $warehouseIds);
        
        // Helper for transfers (uses from_warehouse_id and to_warehouse_id)
        $applyTransferWarehouse = fn ($q) => $warehouseId
            ? $q->where(function ($query) use ($warehouseId) {
                $query->where('from_warehouse_id', $warehouseId)
                      ->orWhere('to_warehouse_id', $warehouseId);
            })
            : $q->where(function ($query) use ($warehouseIds) {
                $query->whereIn('from_warehouse_id', $warehouseIds)
                      ->orWhereIn('to_warehouse_id', $warehouseIds);
            });

        // -------------------- Current Stock (live, as of "now") --------------------
        $today = Carbon::now()->toDateString();

        $currentStockPurchase = (float) DB::table('product_warehouse as pw')
            ->leftJoin('products as p', 'pw.product_id', '=', 'p.id')
            ->leftJoin('product_variants as pv', function ($join) {
                $join->on('pw.product_variant_id', '=', 'pv.id')
                    ->whereNotNull('pw.product_variant_id');
            })
            ->whereNull('pw.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('p.type', '!=', 'is_service')
            ->when($warehouseId, fn ($q) => $q->where('pw.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('pw.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * pw.qte), 0) as total')
            ->value('total');

        $currentStockSale = (float) DB::table('product_warehouse as pw')
            ->leftJoin('products as p', 'pw.product_id', '=', 'p.id')
            ->leftJoin('product_variants as pv', function ($join) {
                $join->on('pw.product_variant_id', '=', 'pv.id')
                    ->whereNotNull('pw.product_variant_id');
            })
            ->whereNull('pw.deleted_at')
            ->whereNull('p.deleted_at')
            ->where('p.type', '!=', 'is_service')
            ->when($warehouseId, fn ($q) => $q->where('pw.warehouse_id', $warehouseId),
                fn ($q) => $q->whereIn('pw.warehouse_id', $warehouseIds))
            ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * pw.qte), 0) as total')
            ->value('total');

        // Helper: net stock-value change during [$rangeStart, $rangeEnd].
        // Sign convention: inflows (purchases, sale returns, adjustment "add", transfer-in)
        // are positive; outflows (sales, purchase returns, adjustment "sub", transfer-out)
        // are negative. Caller subtracts this from end-of-range stock to rewind to start-of-range.
        $stockDeltaForRange = function ($rangeStart, $rangeEnd) use ($warehouseId, $warehouseIds) {
            if (!$rangeStart || !$rangeEnd || strcmp($rangeStart, $rangeEnd) > 0) {
                return ['cost' => 0.0, 'price' => 0.0, 'adjustment_abs_cost' => 0.0];
            }

            $purchaseCost = (float) DB::table('purchase_details as pd')
                ->join('purchases as p', 'pd.purchase_id', '=', 'p.id')
                ->leftJoin('products as pr', 'pd.product_id', '=', 'pr.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('pd.product_variant_id', '=', 'pv.id')->whereNotNull('pd.product_variant_id');
                })
                ->whereNull('p.deleted_at')
                ->where('p.statut', 'received')
                ->whereBetween('p.date', [$rangeStart, $rangeEnd])
                ->where('pr.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('p.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('p.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, pr.cost, 0) * pd.quantity), 0) as total')
                ->value('total');

            $purchasePrice = (float) DB::table('purchase_details as pd')
                ->join('purchases as p', 'pd.purchase_id', '=', 'p.id')
                ->leftJoin('products as pr', 'pd.product_id', '=', 'pr.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('pd.product_variant_id', '=', 'pv.id')->whereNotNull('pd.product_variant_id');
                })
                ->whereNull('p.deleted_at')
                ->where('p.statut', 'received')
                ->whereBetween('p.date', [$rangeStart, $rangeEnd])
                ->where('pr.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('p.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('p.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, pr.price, 0) * pd.quantity), 0) as total')
                ->value('total');

            $saleCost = (float) DB::table('sale_details as sd')
                ->join('sales as s', 'sd.sale_id', '=', 's.id')
                ->leftJoin('products as pr', 'sd.product_id', '=', 'pr.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('sd.product_variant_id', '=', 'pv.id')->whereNotNull('sd.product_variant_id');
                })
                ->whereNull('s.deleted_at')
                ->where('s.statut', 'completed')
                ->whereBetween('s.date', [$rangeStart, $rangeEnd])
                ->where('pr.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('s.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, pr.cost, 0) * sd.quantity), 0) as total')
                ->value('total');

            $salePrice = (float) DB::table('sale_details as sd')
                ->join('sales as s', 'sd.sale_id', '=', 's.id')
                ->leftJoin('products as pr', 'sd.product_id', '=', 'pr.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('sd.product_variant_id', '=', 'pv.id')->whereNotNull('sd.product_variant_id');
                })
                ->whereNull('s.deleted_at')
                ->where('s.statut', 'completed')
                ->whereBetween('s.date', [$rangeStart, $rangeEnd])
                ->where('pr.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('s.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, pr.price, 0) * sd.quantity), 0) as total')
                ->value('total');

            $purchaseReturnCost = (float) DB::table('purchase_return_details as prd')
                ->join('purchase_returns as pr', 'prd.purchase_return_id', '=', 'pr.id')
                ->leftJoin('products as p', 'prd.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('prd.product_variant_id', '=', 'pv.id')->whereNotNull('prd.product_variant_id');
                })
                ->whereNull('pr.deleted_at')
                ->where('pr.statut', 'completed')
                ->whereBetween('pr.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('pr.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('pr.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * prd.quantity), 0) as total')
                ->value('total');

            $purchaseReturnPrice = (float) DB::table('purchase_return_details as prd')
                ->join('purchase_returns as pr', 'prd.purchase_return_id', '=', 'pr.id')
                ->leftJoin('products as p', 'prd.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('prd.product_variant_id', '=', 'pv.id')->whereNotNull('prd.product_variant_id');
                })
                ->whereNull('pr.deleted_at')
                ->where('pr.statut', 'completed')
                ->whereBetween('pr.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('pr.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('pr.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * prd.quantity), 0) as total')
                ->value('total');

            $saleReturnCost = (float) DB::table('sale_return_details as srd')
                ->join('sale_returns as sr', 'srd.sale_return_id', '=', 'sr.id')
                ->leftJoin('products as p', 'srd.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('srd.product_variant_id', '=', 'pv.id')->whereNotNull('srd.product_variant_id');
                })
                ->whereNull('sr.deleted_at')
                ->where('sr.statut', 'received')
                ->whereBetween('sr.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('sr.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('sr.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * srd.quantity), 0) as total')
                ->value('total');

            $saleReturnPrice = (float) DB::table('sale_return_details as srd')
                ->join('sale_returns as sr', 'srd.sale_return_id', '=', 'sr.id')
                ->leftJoin('products as p', 'srd.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('srd.product_variant_id', '=', 'pv.id')->whereNotNull('srd.product_variant_id');
                })
                ->whereNull('sr.deleted_at')
                ->where('sr.statut', 'received')
                ->whereBetween('sr.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('sr.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('sr.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * srd.quantity), 0) as total')
                ->value('total');

            $adjustmentNetCost = (float) DB::table('adjustment_details as ad')
                ->join('adjustments as a', 'ad.adjustment_id', '=', 'a.id')
                ->leftJoin('products as p', 'ad.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('ad.product_variant_id', '=', 'pv.id')->whereNotNull('ad.product_variant_id');
                })
                ->whereNull('a.deleted_at')
                ->whereBetween('a.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('a.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('a.warehouse_id', $warehouseIds))
                ->selectRaw("COALESCE(SUM(
                    CASE
                        WHEN ad.type = 'add' THEN COALESCE(pv.cost, p.cost, 0) * ad.quantity
                        WHEN ad.type = 'sub' THEN -COALESCE(pv.cost, p.cost, 0) * ad.quantity
                        ELSE 0
                    END
                ), 0) as total")
                ->value('total');

            $adjustmentNetPrice = (float) DB::table('adjustment_details as ad')
                ->join('adjustments as a', 'ad.adjustment_id', '=', 'a.id')
                ->leftJoin('products as p', 'ad.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('ad.product_variant_id', '=', 'pv.id')->whereNotNull('ad.product_variant_id');
                })
                ->whereNull('a.deleted_at')
                ->whereBetween('a.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('a.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('a.warehouse_id', $warehouseIds))
                ->selectRaw("COALESCE(SUM(
                    CASE
                        WHEN ad.type = 'add' THEN COALESCE(pv.price, p.price, 0) * ad.quantity
                        WHEN ad.type = 'sub' THEN -COALESCE(pv.price, p.price, 0) * ad.quantity
                        ELSE 0
                    END
                ), 0) as total")
                ->value('total');

            // Sum of absolute per-row values — for the "Total Stock Adjustment" display
            $adjustmentAbsCost = (float) DB::table('adjustment_details as ad')
                ->join('adjustments as a', 'ad.adjustment_id', '=', 'a.id')
                ->leftJoin('products as p', 'ad.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('ad.product_variant_id', '=', 'pv.id')->whereNotNull('ad.product_variant_id');
                })
                ->whereNull('a.deleted_at')
                ->whereBetween('a.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('a.warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('a.warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(ABS(COALESCE(pv.cost, p.cost, 0) * ad.quantity)), 0) as total')
                ->value('total');

            $transferOutCost = (float) DB::table('transfer_details as td')
                ->join('transfers as t', 'td.transfer_id', '=', 't.id')
                ->leftJoin('products as p', 'td.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('td.product_variant_id', '=', 'pv.id')->whereNotNull('td.product_variant_id');
                })
                ->whereNull('t.deleted_at')
                ->where('t.statut', 'completed')
                ->whereBetween('t.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('t.from_warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('t.from_warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * td.quantity), 0) as total')
                ->value('total');

            $transferOutPrice = (float) DB::table('transfer_details as td')
                ->join('transfers as t', 'td.transfer_id', '=', 't.id')
                ->leftJoin('products as p', 'td.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('td.product_variant_id', '=', 'pv.id')->whereNotNull('td.product_variant_id');
                })
                ->whereNull('t.deleted_at')
                ->where('t.statut', 'completed')
                ->whereBetween('t.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('t.from_warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('t.from_warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * td.quantity), 0) as total')
                ->value('total');

            $transferInCost = (float) DB::table('transfer_details as td')
                ->join('transfers as t', 'td.transfer_id', '=', 't.id')
                ->leftJoin('products as p', 'td.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('td.product_variant_id', '=', 'pv.id')->whereNotNull('td.product_variant_id');
                })
                ->whereNull('t.deleted_at')
                ->where('t.statut', 'completed')
                ->whereBetween('t.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('t.to_warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('t.to_warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.cost, p.cost, 0) * td.quantity), 0) as total')
                ->value('total');

            $transferInPrice = (float) DB::table('transfer_details as td')
                ->join('transfers as t', 'td.transfer_id', '=', 't.id')
                ->leftJoin('products as p', 'td.product_id', '=', 'p.id')
                ->leftJoin('product_variants as pv', function ($join) {
                    $join->on('td.product_variant_id', '=', 'pv.id')->whereNotNull('td.product_variant_id');
                })
                ->whereNull('t.deleted_at')
                ->where('t.statut', 'completed')
                ->whereBetween('t.date', [$rangeStart, $rangeEnd])
                ->where('p.type', '!=', 'is_service')
                ->when($warehouseId, fn ($q) => $q->where('t.to_warehouse_id', $warehouseId),
                    fn ($q) => $q->whereIn('t.to_warehouse_id', $warehouseIds))
                ->selectRaw('COALESCE(SUM(COALESCE(pv.price, p.price, 0) * td.quantity), 0) as total')
                ->value('total');

            $costDelta = $purchaseCost - $saleCost - $purchaseReturnCost + $saleReturnCost
                + $adjustmentNetCost + $transferInCost - $transferOutCost;
            $priceDelta = $purchasePrice - $salePrice - $purchaseReturnPrice + $saleReturnPrice
                + $adjustmentNetPrice + $transferInPrice - $transferOutPrice;

            return [
                'cost' => $costDelta,
                'price' => $priceDelta,
                'adjustment_abs_cost' => $adjustmentAbsCost,
            ];
        };

        // -------------------- Closing Stock (as of $end) --------------------
        // Rewind transactions that happened AFTER $end to get the stock state at $end.
        $dayAfterEnd = Carbon::parse($end)->addDay()->toDateString();
        $postEndDelta = (strcmp($dayAfterEnd, $today) <= 0)
            ? $stockDeltaForRange($dayAfterEnd, $today)
            : ['cost' => 0.0, 'price' => 0.0, 'adjustment_abs_cost' => 0.0];

        $closingStockPurchase = $currentStockPurchase - $postEndDelta['cost'];
        $closingStockSale = $currentStockSale - $postEndDelta['price'];

        // -------------------- Opening Stock (as of $start) --------------------
        // Rewind the period's transactions from the closing state.
        $periodDelta = $stockDeltaForRange($start, $end);
        $openingStockPurchase = $closingStockPurchase - $periodDelta['cost'];
        $openingStockSale = $closingStockSale - $periodDelta['price'];

        // -------------------- Purchases --------------------
        // Total Purchase (Excl. tax, Discount) - Using TaxNet and discount
        $purchaseBase = Purchase::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse);

        $totalPurchaseExclTax = (float) (clone $purchaseBase)
            ->selectRaw('COALESCE(SUM(GrandTotal - COALESCE(TaxNet, 0) - COALESCE(discount, 0)), 0) as total')
            ->value('total');

        // Total purchase shipping charge
        $totalPurchaseShippingCharge = (float) (clone $purchaseBase)
            ->selectRaw('COALESCE(SUM(COALESCE(shipping, 0)), 0) as total')
            ->value('total');

        // Total Purchase discount
        $totalPurchaseDiscount = (float) (clone $purchaseBase)
            ->selectRaw('COALESCE(SUM(COALESCE(discount, 0)), 0) as total')
            ->value('total');

        // -------------------- Sales --------------------
        // Total Sales (Excl. tax, Discount) - Using TaxNet and discount
        $saleBase = Sale::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse);

        $totalSalesExclTax = (float) (clone $saleBase)
            ->selectRaw('COALESCE(SUM(GrandTotal - COALESCE(TaxNet, 0) - COALESCE(discount, 0) - COALESCE(discount_from_points, 0)), 0) as total')
            ->value('total');

        // Total sell shipping charge
        $totalSellShippingCharge = (float) (clone $saleBase)
            ->selectRaw('COALESCE(SUM(COALESCE(shipping, 0)), 0) as total')
            ->value('total');

        // Total Sell discount (includes discount_from_points for customer rewards)
        $totalSellDiscount = (float) (clone $saleBase)
            ->selectRaw('COALESCE(SUM(COALESCE(discount, 0)), 0) as total')
            ->value('total');

        // Total customer reward (discount_from_points)
        $totalCustomerReward = (float) (clone $saleBase)
            ->selectRaw('COALESCE(SUM(COALESCE(discount_from_points, 0)), 0) as total')
            ->value('total');

        // -------------------- Returns --------------------
        // Total Sell Return
        $totalSellReturn = (float) SaleReturn::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal), 0) as total')
            ->value('total');

        // Total Purchase Return
        $totalPurchaseReturn = (float) PurchaseReturn::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal), 0) as total')
            ->value('total');

        // -------------------- Adjustments & Expenses --------------------
        // Sum of absolute per-row adjustment values — reflects total activity volume,
        // not the net of adds and subs (which can cancel out and hide real movement).
        $totalStockAdjustment = $periodDelta['adjustment_abs_cost'];

        // Total Expense
        $totalExpense = (float) Expense::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->value('total');

        // Total transfer shipping charge
        $totalTransferShippingCharge = (float) Transfer::whereNull('deleted_at')
            ->whereBetween('date', [$start, $end])
            ->where($applyTransferWarehouse)
            ->selectRaw('COALESCE(SUM(COALESCE(shipping, 0)), 0) as total')
            ->value('total');

        // -------------------- Compose response --------------------
        return response()->json([
            'opening_stock_purchase_price' => (float) $openingStockPurchase,
            'opening_stock_sale_price' => (float) $openingStockSale,
            'total_purchase_excl_tax' => $totalPurchaseExclTax,
            'total_stock_adjustment' => $totalStockAdjustment,
            'total_expense' => $totalExpense,
            'total_purchase_shipping_charge' => $totalPurchaseShippingCharge,
            'total_transfer_shipping_charge' => $totalTransferShippingCharge,
            'total_sell_discount' => $totalSellDiscount,
            'total_customer_reward' => $totalCustomerReward,
            'total_sell_return' => $totalSellReturn,
            'closing_stock_purchase_price' => (float) $closingStockPurchase,
            'closing_stock_sale_price' => (float) $closingStockSale,
            'total_sales_excl_tax' => $totalSalesExclTax,
            'total_sell_shipping_charge' => $totalSellShippingCharge,
            'total_purchase_return' => $totalPurchaseReturn,
            'total_purchase_discount' => $totalPurchaseDiscount,
            'warehouses' => $warehouses,
        ]);
    }
    

    // ----------------- Return Ratio Report -----------------------\\

    public function return_ratio_report(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'return_ratio_report', Client::class);

        $start = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : '2000-01-01';
        $end = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : Carbon::now()->toDateString();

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

        $applyWarehouse = fn ($q) => $warehouseId
            ? $q->where('warehouse_id', $warehouseId)
            : $q->whereIn('warehouse_id', $warehouseIds);

        // Totals
        $salesSum = (float) Sale::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum')
            ->value('sum');

        $saleRetSum = (float) SaleReturn::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum')
            ->value('sum');

        $purchSum = (float) Purchase::whereNull('deleted_at')
            ->where('statut', 'received')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum')
            ->value('sum');

        $purchRetSum = (float) PurchaseReturn::whereNull('deleted_at')
            ->where('statut', 'completed')
            ->whereBetween('date', [$start, $end])
            ->where($applyWarehouse)
            ->selectRaw('COALESCE(SUM(GrandTotal),0) AS sum')
            ->value('sum');

        $salesRatio = $salesSum > 0 ? round(($saleRetSum / $salesSum) * 100, 2) : 0.0;
        $purchRatio = $purchSum > 0 ? round(($purchRetSum / $purchSum) * 100, 2) : 0.0;

        return response()->json([
            'data' => [
                'sales_sum' => $salesSum,
                'returns_sales_sum' => $saleRetSum,
                'sales_return_ratio_pct' => $salesRatio,

                'purchases_sum' => $purchSum,
                'returns_purchases_sum' => $purchRetSum,
                'purchase_return_ratio_pct' => $purchRatio,
            ],
            'warehouses' => $warehouses,
        ]);
    }

    // -------------------- report_top_products -------------\\

    public function report_top_products(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Top_products', Product::class);

        $Role = Auth::user()->roles()->first();
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        // Default range: last 30 days (a null whereBetween matched nothing).
        $today = Carbon::today();
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : $today->copy()->subDays(29)->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        // "Top by" metric: amount (revenue) | qty (units) | orders (lines).
        $metricMap = ['amount' => 'total', 'qty' => 'total_qty', 'orders' => 'total_sales'];
        $metric = $metricMap[$request->order_by] ?? 'total';

        $base = fn () => SaleDetail::join('sales', 'sale_details.sale_id', '=', 'sales.id')
            ->join('products', 'sale_details.product_id', '=', 'products.id')
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('sales.user_id', '=', Auth::user()->id);
                }
            })
            ->whereNull('sales.deleted_at')
            ->whereBetween('sale_details.date', [$from, $to]);

        $products_data = $base()
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('products.name', 'LIKE', "%{$request->search}%")
                        ->orWhere('products.code', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                DB::raw('products.name as name'),
                DB::raw('products.code as code'),
                DB::raw('count(*) as total_sales'),
                DB::raw('COALESCE(SUM(sale_details.quantity),0) as total_qty'),
                DB::raw('sum(total) as total'),
            )
            ->groupBy('products.name');

        // Count the GROUPS (count() on a grouped builder returns the first
        // group's row count, not the number of groups).
        $totalRows = DB::table(DB::raw("({$products_data->toSql()}) as sub"))
            ->mergeBindings($products_data->getQuery())
            ->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $products = $products_data->offset($offSet)
            ->limit($perPage)
            ->orderBy($metric, 'desc')
            ->get();

        // ---- Whole-set stats + top-10 chart for the summary/visual.
        // `lines` is a reserved word in MySQL 8 — hence line_count.
        $tot = $base()
            ->selectRaw('COUNT(*) as line_count, COALESCE(SUM(sale_details.quantity),0) as qty, COALESCE(SUM(total),0) as revenue')
            ->first();
        $stats = [
            'products' => (int) $totalRows,
            'qty' => round((float) ($tot->qty ?? 0), 2),
            'revenue' => round((float) ($tot->revenue ?? 0), 2),
            'orders' => (int) ($tot->line_count ?? 0),
        ];

        $chart = $base()
            ->select(
                DB::raw('products.name as name'),
                DB::raw('count(*) as total_sales'),
                DB::raw('COALESCE(SUM(sale_details.quantity),0) as total_qty'),
                DB::raw('sum(total) as total'),
            )
            ->groupBy('products.name')
            ->orderBy($metric, 'desc')
            ->limit(10)
            ->get();

        return response()->json([
            'products' => $products,
            'totalRows' => $totalRows,
            'stats' => $stats,
            'chart' => $chart,
        ]);

    }

    public function report_top_customers(request $request)
    {
        return app(Reports\CustomerReportController::class)->report_top_customers($request);
    }

    public function users_Report(request $request)
    {
        return app(Reports\UserReportController::class)->users_Report($request);
    }

    public function get_sales_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_sales_by_user($request);
    }

    public function get_quotations_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_quotations_by_user($request);
    }

    public function get_purchases_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_purchases_by_user($request);
    }

    public function get_sales_return_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_sales_return_by_user($request);
    }

    public function get_purchase_return_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_purchase_return_by_user($request);
    }

    public function get_transfer_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_transfer_by_user($request);
    }

    public function get_adjustment_by_user(request $request)
    {
        return app(Reports\UserReportController::class)->get_adjustment_by_user($request);
    }

    public function stock_Report(request $request)
    {
        return app(Reports\StockReportController::class)->stock_Report($request);
    }

    public function get_sales_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_sales_by_product($request);
    }

    public function get_quotations_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_quotations_by_product($request);
    }

    public function get_purchases_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_purchases_by_product($request);
    }

    public function get_purchase_return_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_purchase_return_by_product($request);
    }

    public function negative_stock_report(Request $request)
    {
        return app(Reports\StockReportController::class)->negative_stock_report($request);
    }

    public function get_sales_return_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_sales_return_by_product($request);
    }

    public function get_transfer_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_transfer_by_product($request);
    }

    public function get_adjustment_by_product(Request $request)
    {
        return app(Reports\ProductReportController::class)->get_adjustment_by_product($request);
    }

    public function download_report_client_pdf(Request $request, $id)
    {
        return app(Reports\CustomerReportController::class)->download_report_client_pdf($request, $id);
    }

    public function download_report_provider_pdf(Request $request, $id)
    {
        return app(Reports\PurchaseReportController::class)->download_report_provider_pdf($request, $id);
    }

    public function product_report(request $request)
    {
        return app(Reports\ProductReportController::class)->product_report($request);
    }

    public function sale_products_details(Request $request)
    {
        return app(Reports\ProductReportController::class)->sale_products_details($request);
    }

    public function product_sales_report(Request $request)
    {
        return app(Reports\ProductReportController::class)->product_sales_report($request);
    }

    public function product_purchases_report(Request $request)
    {
        return app(Reports\ProductReportController::class)->product_purchases_report($request);
    }

    public function inventory_valuation_summary(Request $request)
    {
        return app(Reports\StockReportController::class)->inventory_valuation_summary($request);
    }

    public function stock_inventory_valuation(Request $request)
    {
        return app(Reports\StockReportController::class)->stock_inventory_valuation($request);
    }

    public function get_average_cost_by_product($product_id, $product_variant_id, $warehouse_id)
    {
        return app(Reports\ProductReportController::class)->get_average_cost_by_product($product_id, $product_variant_id, $warehouse_id);
    }

    // ----------------- expenses_report -----------------------\\

    public function expenses_report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'expenses_report', Expense::class);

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
        $data = [];

        $helpers = new helpers;

        // get warehouses assigned to user
        $user_auth = auth()->user();

        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);
            $array_warehouses_id = Warehouse::where('deleted_at', '=', null)->pluck('id')->toArray();
        } else {
            $array_warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $array_warehouses_id)->get(['id', 'name']);
        }

        if (empty($request->warehouse_id) || $request->warehouse_id === 0) {
            $warehouse_id = 0;
        } else {
            $warehouse_id = $request->warehouse_id;
        }

        $expenses_data = Expense::join('expense_categories', 'expenses.expense_category_id', '=', 'expense_categories.id')
            ->where('expenses.deleted_at', '=', null)
            ->where(function ($query) use ($warehouse_id, $array_warehouses_id) {
                if ($warehouse_id !== 0) {
                    return $query->where('expenses.warehouse_id', $warehouse_id);
                } else {
                    return $query->whereIn('expenses.warehouse_id', $array_warehouses_id);

                }
            })
            ->whereBetween('expenses.date', [$from, $to])

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('expense_category', function ($q) use ($request) {
                            $q->where('name', 'LIKE', "%{$request->search}%");
                        });
                    });
                });
            })
            ->select(
                DB::raw('expense_categories.name as category_name'),
                DB::raw('COUNT(*) as expenses_count'),
                DB::raw('SUM(expenses.amount) as total_expenses')
            )
            ->groupBy('expense_categories.name');

        // Get the total number of grouped rows correctly
        $totalRows = DB::table(DB::raw("({$expenses_data->toSql()}) as sub"))
            ->mergeBindings($expenses_data->getQuery())
            ->count();

        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $expenses = $expenses_data
            ->offset($offSet)
            ->limit($perPage)
            ->orderBy('total_expenses', 'desc') // Order by total amount
            ->get();

        foreach ($expenses as $expense) {

            $item['category_name'] = $expense->category_name;
            $item['expenses_count'] = (int) $expense->expenses_count;
            $item['total_expenses'] = $expense->total_expenses;

            $data[] = $item;
        }

        // ---- KPIs + daily trend over the SAME filters (whole set, no paging).
        $scope = function ($q) use ($warehouse_id, $array_warehouses_id, $from, $to) {
            return $q->whereNull('expenses.deleted_at')
                ->where(function ($query) use ($warehouse_id, $array_warehouses_id) {
                    if ($warehouse_id !== 0) {
                        $query->where('expenses.warehouse_id', $warehouse_id);
                    } else {
                        $query->whereIn('expenses.warehouse_id', $array_warehouses_id);
                    }
                })
                ->whereBetween('expenses.date', [$from, $to]);
        };

        $tot = $scope(DB::table('expenses'))
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount),0) as total')
            ->first();

        $days = max(1, Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1);
        $kpis = [
            'total' => round((float) $tot->total, 2),
            'count' => (int) $tot->cnt,
            'categories' => (int) $totalRows,
            'avg_per_day' => round($tot->total / $days, 2),
        ];

        $timeseries = $scope(DB::table('expenses'))
            ->groupBy('expenses.date')
            ->orderBy('expenses.date')
            ->selectRaw('expenses.date as d, COALESCE(SUM(amount),0) as amount')
            ->limit(180)
            ->get();

        return response()->json([
            'reports' => $data,
            'totalRows' => $totalRows,
            'kpis' => $kpis,
            'timeseries' => $timeseries,
            'warehouses' => $warehouses,
        ]);

    }

    // ----------------- deposits_report -----------------------\\

    public function deposits_report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'deposits_report', Deposit::class);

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
        $data = [];

        $helpers = new helpers;

        $deposits_data = Deposit::join('deposit_categories', 'deposits.deposit_category_id', '=', 'deposit_categories.id')
            ->where('deposits.deleted_at', '=', null)
            ->whereBetween('deposits.date', [$from, $to])

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where(function ($query) use ($request) {
                        return $query->whereHas('deposit_categories', function ($q) use ($request) {
                            $q->where('title', 'LIKE', "%{$request->search}%");
                        });
                    });
                });
            })
            ->select(
                DB::raw('deposits.id as id'),
                DB::raw('deposit_categories.title as category_name'),
                DB::raw('COUNT(*) as deposits_count'),
                DB::raw('sum(deposits.amount) as total_deposits'),
            )
            ->groupBy('deposit_categories.title');

        // Count the GROUPS (count() on a grouped builder returns the first
        // group's row count, not the number of groups).
        $totalRows = DB::table(DB::raw("({$deposits_data->toSql()}) as sub"))
            ->mergeBindings($deposits_data->getQuery())
            ->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $deposits = $deposits_data->offset($offSet)
            ->limit($perPage)
            ->orderBy('total_deposits', 'desc')
            ->get();

        foreach ($deposits as $deposit) {

            $item['id'] = $deposit->id;
            $item['category_name'] = $deposit->category_name;
            $item['deposits_count'] = (int) $deposit->deposits_count;
            $item['total_deposits'] = $deposit->total_deposits;

            $data[] = $item;
        }

        // ---- KPIs + daily trend over the SAME filters (whole set, no paging).
        $tot = DB::table('deposits')
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount),0) as total')
            ->first();

        $days = max(1, Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1);
        $kpis = [
            'total' => round((float) $tot->total, 2),
            'count' => (int) $tot->cnt,
            'categories' => (int) $totalRows,
            'avg_per_day' => round($tot->total / $days, 2),
        ];

        $timeseries = DB::table('deposits')
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->groupBy('date')
            ->orderBy('date')
            ->selectRaw('date as d, COALESCE(SUM(amount),0) as amount')
            ->limit(180)
            ->get();

        return response()->json([
            'reports' => $data,
            'totalRows' => $totalRows,
            'kpis' => $kpis,
            'timeseries' => $timeseries,
        ]);

    }

    public function report_transactions(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'report_transactions', PaymentSale::class);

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

        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;

        $helpers = new helpers;
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();

        // ✅ Warehouse restriction
        $is_all_warehouses = $user->is_all_warehouses;

        $warehouse_ids = [];
        if (! $is_all_warehouses) {
            $warehouse_ids = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }


        $allPayments = collect();

        $onlyClientFilter = $request->filled('client_id') && ! $request->filled('provider_id');
        $onlyProviderFilter = $request->filled('provider_id') && ! $request->filled('client_id');

        // Load Payment Sales if provider_id is not exclusively set
        if (! $onlyProviderFilter) {
            $paymentSales = PaymentSale::with(['sale.client', 'account', 'payment_method', 'user'])
                ->whereNull('deleted_at')
                ->whereBetween('date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                 // ✅ Restrict by warehouses through Sale
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('sale', fn ($s) => $s->whereIn('warehouse_id', $warehouse_ids));
                })
                ->when($request->filled('client_id'), function ($q) use ($request) {
                    $q->whereHas('sale.client', fn ($q2) => $q2->where('id', $request->client_id));
                })
                ->when($request->filled('sale_id'), fn ($q) => $q->where('sale_id', $request->sale_id))
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('sale', fn ($q2) => $q2->where('Ref', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('sale.client', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $salesMapped = $paymentSales->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(sale)'.' '.optional($payment->sale)->Ref,
                    'sale_id' => optional($payment->sale)->id,
                    'client_name' => optional($payment->sale->client)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'sale',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($salesMapped);

            // Client opening balance payments (counted on the sales/inflow side)
            $clientOpeningPayments = PaymentOpeningBalance::with(['client', 'account', 'payment_method', 'user'])
                ->whereNull('deleted_at')
                ->whereBetween('date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->client_id))
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('client', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $clientOpeningMapped = $clientOpeningPayments->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(opening balance) ' . optional($payment->client)->name,
                    'sale_id' => null,
                    'client_name' => optional($payment->client)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'opening_balance_client',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($clientOpeningMapped);

            // Sale-return refunds (cash paid out to customer)
            $paymentSaleReturns = PaymentSaleReturns::with(['SaleReturn.client', 'account', 'payment_method', 'user'])
                ->whereNull('payment_sale_returns.deleted_at')
                ->whereBetween('payment_sale_returns.date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('SaleReturn', fn ($s) => $s->whereIn('warehouse_id', $warehouse_ids));
                })
                ->when($request->filled('client_id'), function ($q) use ($request) {
                    $q->whereHas('SaleReturn.client', fn ($q2) => $q2->where('id', $request->client_id));
                })
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('payment_sale_returns.Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('payment_sale_returns.date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('SaleReturn', fn ($q2) => $q2->where('Ref', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('SaleReturn.client', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $saleReturnsMapped = $paymentSaleReturns->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(sale return) ' . optional($payment->SaleReturn)->Ref,
                    'sale_id' => null,
                    'client_name' => optional(optional($payment->SaleReturn)->client)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'sale_return',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($saleReturnsMapped);
        }

        // Load Payment Purchases if client_id is not exclusively set
        if (! $onlyClientFilter) {
            $paymentPurchases = PaymentPurchase::with(['purchase.provider', 'account', 'payment_method', 'user'])
                ->whereNull('deleted_at')
                ->whereBetween('date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                 // ✅ Restrict by warehouses through Purchase (requires purchases.warehouse_id)
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('purchase', fn ($p) => $p->whereIn('warehouse_id', $warehouse_ids));
                })
                ->when($request->filled('provider_id'), function ($q) use ($request) {
                    $q->whereHas('purchase.provider', fn ($q2) => $q2->where('id', $request->provider_id));
                })
                ->when($request->filled('purchase_id'), fn ($q) => $q->where('purchase_id', $request->purchase_id))
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('purchase', fn ($q2) => $q2->where('Ref', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('purchase.provider', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $purchaseMapped = $paymentPurchases->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(purchase)'.' '.optional($payment->purchase)->Ref,
                    'purchase_id' => optional($payment->purchase)->id,
                    'client_name' => optional($payment->purchase->provider)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'purchase',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($purchaseMapped);

            // Provider opening balance payments (counted on the purchases/outflow side)
            $providerOpeningPayments = ProviderPaymentOpeningBalance::with(['provider', 'account', 'payment_method', 'user'])
                ->whereNull('deleted_at')
                ->whereBetween('date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                ->when($request->filled('provider_id'), fn ($q) => $q->where('provider_id', $request->provider_id))
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('provider', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $providerOpeningMapped = $providerOpeningPayments->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(opening balance) ' . optional($payment->provider)->name,
                    'purchase_id' => null,
                    'client_name' => optional($payment->provider)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'opening_balance_provider',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($providerOpeningMapped);

            // Purchase-return refunds (cash received back from supplier)
            $paymentPurchaseReturns = PaymentPurchaseReturns::with(['PurchaseReturn.provider', 'account', 'payment_method', 'user'])
                ->whereNull('payment_purchase_returns.deleted_at')
                ->whereBetween('payment_purchase_returns.date', [$from, $to])
                ->when(! $view_records, fn ($q) => $q->where('user_id', Auth::id()))
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('PurchaseReturn', fn ($p) => $p->whereIn('warehouse_id', $warehouse_ids));
                })
                ->when($request->filled('provider_id'), function ($q) use ($request) {
                    $q->whereHas('PurchaseReturn.provider', fn ($q2) => $q2->where('id', $request->provider_id));
                })
                ->when($request->filled('payment_method_id'), fn ($q) => $q->where('payment_method_id', $request->payment_method_id))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where(function ($query) use ($request) {
                        $query->where('payment_purchase_returns.Ref', 'LIKE', "%{$request->search}%")
                            ->orWhere('payment_purchase_returns.date', 'LIKE', "%{$request->search}%")
                            ->orWhereHas('PurchaseReturn', fn ($q2) => $q2->where('Ref', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('payment_method', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"))
                            ->orWhereHas('PurchaseReturn.provider', fn ($q2) => $q2->where('name', 'LIKE', "%{$request->search}%"));
                    });
                });

            $purchaseReturnsMapped = $paymentPurchaseReturns->get()->map(function ($payment) {
                return [
                    'date' => $payment->date,
                    'Ref' => $payment->Ref,
                    'Ref_Sale' => '(purchase return) ' . optional($payment->PurchaseReturn)->Ref,
                    'purchase_id' => null,
                    'client_name' => optional(optional($payment->PurchaseReturn)->provider)->name,
                    'payment_method' => optional($payment->payment_method)->name,
                    'montant' => $payment->montant,
                    'account_name' => optional($payment->account)->account_name ?? '---',
                    'user_name' => optional($payment->user)->username ?? '---',
                    'type' => 'purchase_return',
                    'created_at' => $payment->created_at,
                ];
            });

            $allPayments = $allPayments->merge($purchaseReturnsMapped);
        }

        $totalRows = $allPayments->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $sortedPayments = $allPayments->sortByDesc('created_at')
            ->slice($offSet, $perPage)
            ->values();

        $clients = Client::whereNull('deleted_at')->get(['id', 'name']);
        $suppliers = Provider::whereNull('deleted_at')->get(['id', 'name']);
        $salesQuery = Sale::whereNull('deleted_at');
        if (! $is_all_warehouses) {
            $salesQuery->whereIn('warehouse_id', $warehouse_ids);
        }
        $sales = $salesQuery->get(['id', 'Ref']);

        $purchasesQuery = Purchase::whereNull('deleted_at');
        if (! $is_all_warehouses) {
            $purchasesQuery->whereIn('warehouse_id', $warehouse_ids); // requires purchases.warehouse_id
        }
        $purchases = $purchasesQuery->get(['id', 'Ref']);
        $payment_methods = PaymentMethod::whereNull('deleted_at')->get(['id', 'name']);

        // Summary Totals By Payment Method
       $paymentSummary = PaymentMethod::whereNull('deleted_at')->get()->map(function ($method) use ($from, $to, $is_all_warehouses, $warehouse_ids) {
            $purchaseTotal = PaymentPurchase::whereNull('deleted_at')->where('payment_method_id', $method->id)
                ->whereBetween('date', [$from, $to])
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('purchase', fn ($p) => $p->whereIn('warehouse_id', $warehouse_ids));
                })
                ->sum('montant');

            $providerOpeningTotal = ProviderPaymentOpeningBalance::whereNull('deleted_at')
                ->where('payment_method_id', $method->id)
                ->whereBetween('date', [$from, $to])
                ->sum('montant');

            $saleTotal = PaymentSale::whereNull('deleted_at')->where('payment_method_id', $method->id)
                ->whereBetween('date', [$from, $to])
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('sale', fn ($s) => $s->whereIn('warehouse_id', $warehouse_ids));
                })
                ->sum('montant');

            $clientOpeningTotal = PaymentOpeningBalance::whereNull('deleted_at')
                ->where('payment_method_id', $method->id)
                ->whereBetween('date', [$from, $to])
                ->sum('montant');

            $saleReturnTotal = PaymentSaleReturns::whereNull('payment_sale_returns.deleted_at')
                ->where('payment_method_id', $method->id)
                ->whereBetween('payment_sale_returns.date', [$from, $to])
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('SaleReturn', fn ($s) => $s->whereIn('warehouse_id', $warehouse_ids));
                })
                ->sum('montant');

            $purchaseReturnTotal = PaymentPurchaseReturns::whereNull('payment_purchase_returns.deleted_at')
                ->where('payment_method_id', $method->id)
                ->whereBetween('payment_purchase_returns.date', [$from, $to])
                ->when(! $is_all_warehouses, function ($q) use ($warehouse_ids) {
                    $q->whereHas('PurchaseReturn', fn ($p) => $p->whereIn('warehouse_id', $warehouse_ids));
                })
                ->sum('montant');

            $expenseTotal = Expense::whereNull('deleted_at')->where('payment_method_id', $method->id)
                ->whereBetween('date', [$from, $to])
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $warehouse_ids))
                ->sum('amount');

            return [
                'payment_method' => $method->name,
                'purchase_total' => (float) ($purchaseTotal + $providerOpeningTotal),
                'sale_total' => (float) ($saleTotal + $clientOpeningTotal),
                'sale_return_total' => (float) $saleReturnTotal,
                'purchase_return_total' => (float) $purchaseReturnTotal,
                'expense_total' => (float) $expenseTotal,
            ];
        });

        return response()->json([
            'totalRows' => $totalRows,
            'payments' => $sortedPayments,
            'sales' => $sales,
            'clients' => $clients,
            'payment_methods' => $payment_methods,
            'suppliers' => $suppliers,
            'purchases' => $purchases,
            'payment_summary' => $paymentSummary,
        ]);
    }

    // ----------------- Cash Flow Report -----------------------\\

    public function cash_flow_report(Request $request)
    {
        // Reuse an existing report permission to avoid DB/permission changes
        $this->authorizeForUser($request->user('api'), 'cash_flow_report', PaymentSale::class);

        $from = $request->from;
        $to   = $request->to;

        $groupBy = $request->group_by === 'method' ? 'method' : 'account';

        // Requested filters
        $warehouseId     = $request->warehouse_id ? (int) $request->warehouse_id : null;
        $accountId       = $request->account_id ? (int) $request->account_id : null;
        $paymentMethodId = $request->payment_method_id ? (int) $request->payment_method_id : null;

        // Respect user visibility for own records if enabled
        $user = Auth::user();
        $viewRecords = $user->hasRecordView();

        // ✅ Warehouse restriction by user assignment
        $is_all_warehouses = $user->is_all_warehouses;

        $warehouse_ids = [];
        if (! $is_all_warehouses) {
            $warehouse_ids = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }

        // ✅ If request warehouse_id is not allowed, force to allowed list (or null)
        if (! $is_all_warehouses && $warehouseId && ! in_array($warehouseId, $warehouse_ids, true)) {
            $warehouseId = null; // safest: ignore invalid warehouse filter
        }

        // Helpers for group label
        $groupLabel = function (string $prefix, ?string $name): string {
            return $name ?? $prefix.' ---';
        };

        // ---------- Build inflow/outflow grouped data ----------
        $groupTotals = [];

        $addAmount = function (string $groupName, string $type, float $amount) use (&$groupTotals) {
            if (! isset($groupTotals[$groupName])) {
                $groupTotals[$groupName] = ['inflow' => 0.0, 'outflow' => 0.0];
            }
            $groupTotals[$groupName][$type] += (float) $amount;
        };

        /**
         * =========================
         * INFLOW: Payment Sales
         * =========================
         */
        if ($groupBy === 'method') {
            $q = PaymentSale::query()
                ->leftJoin('sales', 'payment_sales.sale_id', '=', 'sales.id')
                ->leftJoin('payment_methods', 'payment_sales.payment_method_id', '=', 'payment_methods.id')
                ->whereNull('payment_sales.deleted_at')
                ->whereBetween('payment_sales.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('payment_sales.user_id', Auth::id()))
                ->when($paymentMethodId, fn ($q) => $q->where('payment_sales.payment_method_id', $paymentMethodId))
                // ✅ restrict by user warehouses (sale.warehouse_id)
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('sales.warehouse_id', $warehouse_ids))
                // ✅ optional requested warehouse filter (already validated above)
                ->when($warehouseId, fn ($q) => $q->where('sales.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(payment_methods.name, "---") as g'),
                    DB::raw('SUM(payment_sales.montant) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'inflow', (float) $row->total);
            }
        } else {
            $q = PaymentSale::query()
                ->leftJoin('sales', 'payment_sales.sale_id', '=', 'sales.id')
                ->leftJoin('accounts', 'payment_sales.account_id', '=', 'accounts.id')
                ->whereNull('payment_sales.deleted_at')
                ->whereBetween('payment_sales.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('payment_sales.user_id', Auth::id()))
                ->when($accountId, fn ($q) => $q->where('payment_sales.account_id', $accountId))
                // ✅ restrict by user warehouses (sale.warehouse_id)
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('sales.warehouse_id', $warehouse_ids))
                // ✅ optional requested warehouse filter
                ->when($warehouseId, fn ($q) => $q->where('sales.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(payment_sales.montant) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'inflow', (float) $row->total);
            }
        }

        /**
         * =========================
         * INFLOW: Client opening-balance payments
         * =========================
         * No warehouse on this table — company-level cash, always included.
         */
        if ($groupBy === 'method') {
            $q = PaymentOpeningBalance::query()
                ->leftJoin('payment_methods', 'client_opening_balance_payments.payment_method_id', '=', 'payment_methods.id')
                ->whereNull('client_opening_balance_payments.deleted_at')
                ->whereBetween('client_opening_balance_payments.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('client_opening_balance_payments.user_id', Auth::id()))
                ->when($paymentMethodId, fn ($q) => $q->where('client_opening_balance_payments.payment_method_id', $paymentMethodId))
                ->select(
                    DB::raw('COALESCE(payment_methods.name, "---") as g'),
                    DB::raw('SUM(client_opening_balance_payments.montant) as total')
                )
                ->groupBy('g')
                ->get();
        } else {
            $q = PaymentOpeningBalance::query()
                ->leftJoin('accounts', 'client_opening_balance_payments.account_id', '=', 'accounts.id')
                ->whereNull('client_opening_balance_payments.deleted_at')
                ->whereBetween('client_opening_balance_payments.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('client_opening_balance_payments.user_id', Auth::id()))
                ->when($accountId, fn ($q) => $q->where('client_opening_balance_payments.account_id', $accountId))
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(client_opening_balance_payments.montant) as total')
                )
                ->groupBy('g')
                ->get();
        }

        foreach ($q as $row) {
            $addAmount($groupLabel('', $row->g), 'inflow', (float) $row->total);
        }

        /**
         * =========================
         * INFLOW: Deposits
         * =========================
         * If you have deposits.warehouse_id, you can restrict it.
         * If you don't, deposits cannot be warehouse-scoped accurately.
         */
        if ($groupBy === 'account') {
            $q = Deposit::query()
                ->leftJoin('accounts', 'deposits.account_id', '=', 'accounts.id')
                ->whereNull('deposits.deleted_at')
                ->whereBetween('deposits.date', [$from, $to])
                ->when($accountId, fn ($q) => $q->where('deposits.account_id', $accountId))
                // ✅ restrict by user warehouses if deposits has warehouse_id
                ->when(
                    Schema::hasColumn('deposits', 'warehouse_id') && ! $is_all_warehouses,
                    fn ($q) => $q->whereIn('deposits.warehouse_id', $warehouse_ids)
                )
                ->when(
                    Schema::hasColumn('deposits', 'warehouse_id') && $warehouseId,
                    fn ($q) => $q->where('deposits.warehouse_id', $warehouseId)
                )
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(deposits.amount) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'inflow', (float) $row->total);
            }
        } else {
            // When grouping by method, deposits have no payment method; show under a synthetic group
            $depositQuery = Deposit::query()
                ->whereNull('deleted_at')
                ->whereBetween('date', [$from, $to])
                ->when(
                    Schema::hasColumn('deposits', 'warehouse_id') && ! $is_all_warehouses,
                    fn ($q) => $q->whereIn('warehouse_id', $warehouse_ids)
                )
                ->when(
                    Schema::hasColumn('deposits', 'warehouse_id') && $warehouseId,
                    fn ($q) => $q->where('warehouse_id', $warehouseId)
                );

            $depositTotal = $depositQuery->sum('amount');

            if ($depositTotal) {
                $addAmount('Deposit', 'inflow', (float) $depositTotal);
            }
        }

        /**
         * =========================
         * OUTFLOW: Payment Purchases
         * =========================
         * Assumes purchases.warehouse_id exists.
         */
        if ($groupBy === 'method') {
            $q = PaymentPurchase::query()
                ->leftJoin('purchases', 'payment_purchases.purchase_id', '=', 'purchases.id')
                ->leftJoin('payment_methods', 'payment_purchases.payment_method_id', '=', 'payment_methods.id')
                ->whereNull('payment_purchases.deleted_at')
                ->whereBetween('payment_purchases.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('payment_purchases.user_id', Auth::id()))
                ->when($paymentMethodId, fn ($q) => $q->where('payment_purchases.payment_method_id', $paymentMethodId))
                // ✅ restrict by user warehouses (purchase.warehouse_id)
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('purchases.warehouse_id', $warehouse_ids))
                ->when($warehouseId, fn ($q) => $q->where('purchases.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(payment_methods.name, "---") as g'),
                    DB::raw('SUM(payment_purchases.montant) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'outflow', (float) $row->total);
            }
        } else {
            $q = PaymentPurchase::query()
                ->leftJoin('purchases', 'payment_purchases.purchase_id', '=', 'purchases.id')
                ->leftJoin('accounts', 'payment_purchases.account_id', '=', 'accounts.id')
                ->whereNull('payment_purchases.deleted_at')
                ->whereBetween('payment_purchases.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('payment_purchases.user_id', Auth::id()))
                ->when($accountId, fn ($q) => $q->where('payment_purchases.account_id', $accountId))
                // ✅ restrict by user warehouses (purchase.warehouse_id)
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('purchases.warehouse_id', $warehouse_ids))
                ->when($warehouseId, fn ($q) => $q->where('purchases.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(payment_purchases.montant) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'outflow', (float) $row->total);
            }
        }

        /**
         * =========================
         * OUTFLOW: Provider opening-balance payments
         * =========================
         * No warehouse on this table — company-level cash, always included.
         */
        if ($groupBy === 'method') {
            $q = ProviderPaymentOpeningBalance::query()
                ->leftJoin('payment_methods', 'provider_opening_balance_payments.payment_method_id', '=', 'payment_methods.id')
                ->whereNull('provider_opening_balance_payments.deleted_at')
                ->whereBetween('provider_opening_balance_payments.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('provider_opening_balance_payments.user_id', Auth::id()))
                ->when($paymentMethodId, fn ($q) => $q->where('provider_opening_balance_payments.payment_method_id', $paymentMethodId))
                ->select(
                    DB::raw('COALESCE(payment_methods.name, "---") as g'),
                    DB::raw('SUM(provider_opening_balance_payments.montant) as total')
                )
                ->groupBy('g')
                ->get();
        } else {
            $q = ProviderPaymentOpeningBalance::query()
                ->leftJoin('accounts', 'provider_opening_balance_payments.account_id', '=', 'accounts.id')
                ->whereNull('provider_opening_balance_payments.deleted_at')
                ->whereBetween('provider_opening_balance_payments.date', [$from, $to])
                ->when(! $viewRecords, fn ($q) => $q->where('provider_opening_balance_payments.user_id', Auth::id()))
                ->when($accountId, fn ($q) => $q->where('provider_opening_balance_payments.account_id', $accountId))
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(provider_opening_balance_payments.montant) as total')
                )
                ->groupBy('g')
                ->get();
        }

        foreach ($q as $row) {
            $addAmount($groupLabel('', $row->g), 'outflow', (float) $row->total);
        }

        /**
         * =========================
         * OUTFLOW: Expenses
         * =========================
         * Assumes expenses.warehouse_id exists.
         */
        if ($groupBy === 'method') {
            $q = Expense::query()
                ->leftJoin('payment_methods', 'expenses.payment_method_id', '=', 'payment_methods.id')
                ->whereNull('expenses.deleted_at')
                ->whereBetween('expenses.date', [$from, $to])
                ->when($paymentMethodId, fn ($q) => $q->where('expenses.payment_method_id', $paymentMethodId))
                // ✅ restrict by user warehouses
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('expenses.warehouse_id', $warehouse_ids))
                ->when($warehouseId, fn ($q) => $q->where('expenses.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(payment_methods.name, "---") as g'),
                    DB::raw('SUM(expenses.amount) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'outflow', (float) $row->total);
            }
        } else {
            $q = Expense::query()
                ->leftJoin('accounts', 'expenses.account_id', '=', 'accounts.id')
                ->whereNull('expenses.deleted_at')
                ->whereBetween('expenses.date', [$from, $to])
                ->when($accountId, fn ($q) => $q->where('expenses.account_id', $accountId))
                // ✅ restrict by user warehouses
                ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('expenses.warehouse_id', $warehouse_ids))
                ->when($warehouseId, fn ($q) => $q->where('expenses.warehouse_id', $warehouseId))
                ->select(
                    DB::raw('COALESCE(accounts.account_name, "---") as g'),
                    DB::raw('SUM(expenses.amount) as total')
                )
                ->groupBy('g')
                ->get();

            foreach ($q as $row) {
                $addAmount($groupLabel('', $row->g), 'outflow', (float) $row->total);
            }
        }

        // ---------- Build table rows and totals ----------
        $rows = [];
        $totalInflow = 0.0;
        $totalOutflow = 0.0;

        ksort($groupTotals);

        foreach ($groupTotals as $name => $io) {
            $net = (float) $io['inflow'] - (float) $io['outflow'];
            $rows[] = [
                'group'   => $name,
                'inflow'  => round((float) $io['inflow'], 2),
                'outflow' => round((float) $io['outflow'], 2),
                'net'     => round($net, 2),
            ];
            $totalInflow  += (float) $io['inflow'];
            $totalOutflow += (float) $io['outflow'];
        }

        /**
         * =========================
         * Time series for charts
         * =========================
         */
        $inflowByDate = collect();

        $psByDate = PaymentSale::query()
            ->leftJoin('sales', 'payment_sales.sale_id', '=', 'sales.id')
            ->whereNull('payment_sales.deleted_at')
            ->whereBetween('payment_sales.date', [$from, $to])
            ->when(! $viewRecords, fn ($q) => $q->where('payment_sales.user_id', Auth::id()))
            // ✅ restrict by user warehouses
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('sales.warehouse_id', $warehouse_ids))
            ->when($warehouseId, fn ($q) => $q->where('sales.warehouse_id', $warehouseId))
            ->select(DB::raw('payment_sales.date as d'), DB::raw('SUM(payment_sales.montant) as t'))
            ->groupBy('d')
            ->get();

        foreach ($psByDate as $r) {
            $inflowByDate[$r->d] = ($inflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $cobByDate = PaymentOpeningBalance::query()
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->when(! $viewRecords, fn ($q) => $q->where('user_id', Auth::id()))
            ->select(DB::raw('date as d'), DB::raw('SUM(montant) as t'))
            ->groupBy('d')
            ->get();

        foreach ($cobByDate as $r) {
            $inflowByDate[$r->d] = ($inflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $depByDateQuery = Deposit::query()
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            // ✅ restrict by user warehouses if deposits has warehouse_id
            ->when(
                Schema::hasColumn('deposits', 'warehouse_id') && ! $is_all_warehouses,
                fn ($q) => $q->whereIn('warehouse_id', $warehouse_ids)
            )
            ->when(
                Schema::hasColumn('deposits', 'warehouse_id') && $warehouseId,
                fn ($q) => $q->where('warehouse_id', $warehouseId)
            )
            ->select(DB::raw('date as d'), DB::raw('SUM(amount) as t'))
            ->groupBy('d')
            ->get();

        foreach ($depByDateQuery as $r) {
            $inflowByDate[$r->d] = ($inflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $outflowByDate = collect();

        $ppByDate = PaymentPurchase::query()
            ->leftJoin('purchases', 'payment_purchases.purchase_id', '=', 'purchases.id')
            ->whereNull('payment_purchases.deleted_at')
            ->whereBetween('payment_purchases.date', [$from, $to])
            ->when(! $viewRecords, fn ($q) => $q->where('payment_purchases.user_id', Auth::id()))
            // ✅ restrict by user warehouses
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('purchases.warehouse_id', $warehouse_ids))
            ->when($warehouseId, fn ($q) => $q->where('purchases.warehouse_id', $warehouseId))
            ->select(DB::raw('payment_purchases.date as d'), DB::raw('SUM(payment_purchases.montant) as t'))
            ->groupBy('d')
            ->get();

        foreach ($ppByDate as $r) {
            $outflowByDate[$r->d] = ($outflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $pobByDate = ProviderPaymentOpeningBalance::query()
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->when(! $viewRecords, fn ($q) => $q->where('user_id', Auth::id()))
            ->select(DB::raw('date as d'), DB::raw('SUM(montant) as t'))
            ->groupBy('d')
            ->get();

        foreach ($pobByDate as $r) {
            $outflowByDate[$r->d] = ($outflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $expByDate = Expense::query()
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            // ✅ restrict by user warehouses
            ->when(! $is_all_warehouses, fn ($q) => $q->whereIn('warehouse_id', $warehouse_ids))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->select(DB::raw('date as d'), DB::raw('SUM(amount) as t'))
            ->groupBy('d')
            ->get();

        foreach ($expByDate as $r) {
            $outflowByDate[$r->d] = ($outflowByDate[$r->d] ?? 0) + (float) $r->t;
        }

        $allDates = collect(array_unique(array_merge(
            $inflowByDate->keys()->all(),
            $outflowByDate->keys()->all()
        )))->sort()->values();

        $ts = $allDates->map(function ($d) use ($inflowByDate, $outflowByDate) {
            $in  = (float) ($inflowByDate[$d] ?? 0);
            $out = (float) ($outflowByDate[$d] ?? 0);

            return [
                'd'       => $d,
                'inflow'  => round($in, 2),
                'outflow' => round($out, 2),
                'net'     => round($in - $out, 2),
            ];
        });

        // ---------- Support data for filters ----------
        // ✅ warehouses list restricted to user assigned
        if ($is_all_warehouses) {
            $warehouses = Warehouse::whereNull('deleted_at')->get(['id', 'name']);
        } else {
            $warehouses = Warehouse::whereNull('deleted_at')
                ->whereIn('id', $warehouse_ids)
                ->get(['id', 'name']);
        }

        $payment_methods = PaymentMethod::whereNull('deleted_at')->get(['id', 'name']);
        $accounts = Account::whereNull('deleted_at')->get(['id', 'account_name']);

        return response()->json([
            'rows'          => $rows,
            'total_inflow'  => round($totalInflow, 2),
            'total_outflow' => round($totalOutflow, 2),
            'net_cash_flow' => round($totalInflow - $totalOutflow, 2),
            'group_by'      => $groupBy,
            'timeseries'    => $ts,
            'warehouses'    => $warehouses,
            'payment_methods' => $payment_methods,
            'accounts'      => $accounts,
        ]);
    }

  
    public function sales_by_category_report(Request $request)
{
    $this->authorizeForUser($request->user('api'), 'report_sales_by_category', Sale::class);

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

    $perPage = $request->limit;
    $pageStart = \Request::get('page', 1);
    $offSet = ($pageStart * $perPage) - $perPage;
    $order = $request->SortField ?? 'category_name';
    $dir = $request->SortType ?? 'asc';

    $data = [];

    // ✅ Apply view_records + assigned warehouses restriction (no other behavior changed)
    $user = Auth::user();
    $view_records = $user->hasRecordView();
    $is_all_warehouses = (bool) $user->is_all_warehouses;

    $allowedWarehouseIds = [];
    if (! $is_all_warehouses) {
        $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
            ->pluck('warehouse_id')
            ->toArray();
    }

    $salesQuery = Category::leftJoin('products', 'categories.id', '=', 'products.category_id')
        ->leftJoin('sale_details', 'products.id', '=', 'sale_details.product_id')
        ->leftJoin('sales', 'sale_details.sale_id', '=', 'sales.id')

        // ✅ Restrict by record_view (if user cannot view all records)
        ->when(! $view_records, function ($q) use ($user) {
            $q->where('sales.user_id', $user->id);
        })

        // ✅ Restrict by assigned warehouses (if user is not all warehouses)
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
        })

        // ✅ Keep original behavior: include categories without sales
        ->where(function ($query) use ($from, $to) {
            $query->where(function ($qq) use ($from, $to) {
                $qq->whereNull('sales.deleted_at')
                    ->whereBetween('sales.date', [$from, $to]);
            })
            ->orWhereNull('sales.date'); // categories without sales
        })

        ->when($request->filled('search'), function ($query) use ($request) {
            $query->where('categories.name', 'like', "%{$request->search}%");
        })
        ->select(
            'categories.id as id',
            'categories.name as category_name',
            DB::raw('COALESCE(SUM(sale_details.total), 0) as total_sales'),
            DB::raw('COALESCE(SUM(sale_details.quantity), 0) as items_sold'),
            DB::raw('COUNT(DISTINCT sales.id) as orders'),
            DB::raw('COUNT(DISTINCT CASE WHEN sale_details.id IS NOT NULL THEN products.id END) as products_sold')
        )
        ->groupBy('categories.id', 'categories.name');

    // Full result set (already fetched for the row count) → summary + donut data
    // over ALL categories, not just the page on screen.
    $allRows = $salesQuery->get();
    $totalRows = $allRows->count();

    $withSales = $allRows->filter(function ($r) {
        return $r->total_sales > 0;
    })->sortByDesc('total_sales')->values();
    $top = $withSales->first();
    $summary = [
        'total_sales' => round($allRows->sum('total_sales'), 2),
        'items_sold' => round($allRows->sum('items_sold'), 2),
        'groups_with_sales' => $withSales->count(),
        'groups_total' => $totalRows,
        'top_name' => $top ? $top->category_name : null,
        'top_total' => $top ? round($top->total_sales, 2) : 0,
    ];

    $topGroups = $withSales->take(7)->map(function ($r) {
        return ['name' => $r->category_name, 'value' => round($r->total_sales, 2)];
    })->values()->all();
    $otherSum = $withSales->slice(7)->sum('total_sales');
    if ($otherSum > 0) {
        $topGroups[] = ['name' => 'Other', 'value' => round($otherSum, 2)];
    }

    // Daily trend for the period, same restrictions/search as the table.
    $timeseries = DB::table('sale_details')
        ->join('sales', 'sale_details.sale_id', '=', 'sales.id')
        ->join('products', 'sale_details.product_id', '=', 'products.id')
        ->join('categories', 'products.category_id', '=', 'categories.id')
        ->whereNull('sales.deleted_at')
        ->whereBetween('sales.date', [$from, $to])
        ->when(! $view_records, function ($q) use ($user) {
            $q->where('sales.user_id', $user->id);
        })
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
        })
        ->when($request->filled('search'), function ($q) use ($request) {
            $q->where('categories.name', 'like', "%{$request->search}%");
        })
        ->groupBy('sales.date')
        ->orderBy('sales.date')
        ->selectRaw('sales.date as d, ROUND(SUM(sale_details.total), 2) as amount')
        ->get();

    if ($perPage == '-1') {
        $perPage = $totalRows;
    }

    $sales = $salesQuery
        ->offset($offSet)
        ->limit($perPage)
        ->orderBy($order, $dir)
        ->get();

    foreach ($sales as $sale) {
        $data[] = [
            'id' => $sale->id,
            'category_name' => $sale->category_name,
            'total_sales' => round($sale->total_sales, 2),
            'items_sold' => round($sale->items_sold, 2),
            'orders' => (int) $sale->orders,
            'products_sold' => (int) $sale->products_sold,
        ];
    }

    $helpers = new helpers;
    $currency = $helpers->Get_Currency_Code();

    return response()->json([
        'reports' => $data,
        'totalRows' => $totalRows,
        'summary' => $summary,
        'top_groups' => $topGroups,
        'timeseries' => $timeseries,
        'currency' => $currency,
    ]);
}

  
public function sales_by_brand_report(Request $request)
{
    $this->authorizeForUser($request->user('api'), 'report_sales_by_brand', Sale::class);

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

    $perPage = $request->limit;
    $pageStart = \Request::get('page', 1);
    $offSet = ($pageStart * $perPage) - $perPage;
    $order = $request->SortField ?? 'brand_name';
    $dir = $request->SortType ?? 'asc';

    $data = [];

    // ✅ Apply view_records + assigned warehouses restriction (no other behavior changed)
    $user = Auth::user();
    $view_records = $user->hasRecordView();
    $is_all_warehouses = (bool) $user->is_all_warehouses;

    $allowedWarehouseIds = [];
    if (! $is_all_warehouses) {
        $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
            ->pluck('warehouse_id')
            ->toArray();
    }

    $salesQuery = Brand::leftJoin('products', 'brands.id', '=', 'products.brand_id')
        ->leftJoin('sale_details', 'products.id', '=', 'sale_details.product_id')
        ->leftJoin('sales', 'sale_details.sale_id', '=', 'sales.id')

        // ✅ Restrict by record_view (if user cannot view all records)
        ->when(! $view_records, function ($q) use ($user) {
            $q->where('sales.user_id', $user->id);
        })

        // ✅ Restrict by assigned warehouses (if user is not all warehouses)
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
        })

        // ✅ Keep original behavior: include brands without sales
        ->where(function ($query) use ($from, $to) {
            $query->where(function ($qq) use ($from, $to) {
                $qq->whereNull('sales.deleted_at')
                    ->whereBetween('sales.date', [$from, $to]);
            })
            ->orWhereNull('sales.date'); // brands without sales
        })

        ->when($request->filled('search'), function ($query) use ($request) {
            $query->where('brands.name', 'like', "%{$request->search}%");
        })
        ->select(
            'brands.id as id',
            'brands.name as brand_name',
            DB::raw('COALESCE(SUM(sale_details.total), 0) as total_sales'),
            DB::raw('COALESCE(SUM(sale_details.quantity), 0) as items_sold'),
            DB::raw('COUNT(DISTINCT sales.id) as orders'),
            DB::raw('COUNT(DISTINCT CASE WHEN sale_details.id IS NOT NULL THEN products.id END) as products_sold')
        )
        ->groupBy('brands.id', 'brands.name');

    // Full result set (already fetched for the row count) → summary + donut data
    // over ALL brands, not just the page on screen.
    $allRows = $salesQuery->get();
    $totalRows = $allRows->count();

    $withSales = $allRows->filter(function ($r) {
        return $r->total_sales > 0;
    })->sortByDesc('total_sales')->values();
    $top = $withSales->first();
    $summary = [
        'total_sales' => round($allRows->sum('total_sales'), 2),
        'items_sold' => round($allRows->sum('items_sold'), 2),
        'groups_with_sales' => $withSales->count(),
        'groups_total' => $totalRows,
        'top_name' => $top ? $top->brand_name : null,
        'top_total' => $top ? round($top->total_sales, 2) : 0,
    ];

    $topGroups = $withSales->take(7)->map(function ($r) {
        return ['name' => $r->brand_name, 'value' => round($r->total_sales, 2)];
    })->values()->all();
    $otherSum = $withSales->slice(7)->sum('total_sales');
    if ($otherSum > 0) {
        $topGroups[] = ['name' => 'Other', 'value' => round($otherSum, 2)];
    }

    // Daily trend for the period, same restrictions/search as the table.
    $timeseries = DB::table('sale_details')
        ->join('sales', 'sale_details.sale_id', '=', 'sales.id')
        ->join('products', 'sale_details.product_id', '=', 'products.id')
        ->join('brands', 'products.brand_id', '=', 'brands.id')
        ->whereNull('sales.deleted_at')
        ->whereBetween('sales.date', [$from, $to])
        ->when(! $view_records, function ($q) use ($user) {
            $q->where('sales.user_id', $user->id);
        })
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('sales.warehouse_id', $allowedWarehouseIds);
        })
        ->when($request->filled('search'), function ($q) use ($request) {
            $q->where('brands.name', 'like', "%{$request->search}%");
        })
        ->groupBy('sales.date')
        ->orderBy('sales.date')
        ->selectRaw('sales.date as d, ROUND(SUM(sale_details.total), 2) as amount')
        ->get();

    if ($perPage == '-1') {
        $perPage = $totalRows;
    }

    $sales = $salesQuery
        ->offset($offSet)
        ->limit($perPage)
        ->orderBy($order, $dir)
        ->get();

    foreach ($sales as $sale) {
        $data[] = [
            'id' => $sale->id,
            'brand_name' => $sale->brand_name,
            'total_sales' => round($sale->total_sales, 2),
            'items_sold' => round($sale->items_sold, 2),
            'orders' => (int) $sale->orders,
            'products_sold' => (int) $sale->products_sold,
        ];
    }

    $helpers = new helpers;
    $currency = $helpers->Get_Currency_Code();

    return response()->json([
        'reports' => $data,
        'totalRows' => $totalRows,
        'summary' => $summary,
        'top_groups' => $topGroups,
        'timeseries' => $timeseries,
        'currency' => $currency,
    ]);
}


    public function seller_report(Request $request)
    {
        return app(Reports\UserReportController::class)->seller_report($request);
    }

    public function attendance_summary(Request $request)
    {
        return app(Reports\UserReportController::class)->attendance_summary($request);
    }

    public function inactiveCustomers(Request $request)
    {
        return app(Reports\CustomerReportController::class)->inactiveCustomers($request);
    }

    public function zeroSalesProducts(Request $request)
    {
        return app(Reports\StockReportController::class)->zeroSalesProducts($request);
    }

    public function deadStock(Request $request)
    {
        return app(Reports\StockReportController::class)->deadStock($request);
    }

public function draftInvoices(Request $request)
{
    $this->authorizeForUser($request->user('api'), 'draft_invoices_report', Sale::class);

    // ✅ Restrict by record_view + assigned warehouses (NO other behavior changed)
    $user = Auth::user();
    $view_records = $user->hasRecordView(); // you requested this

    $is_all_warehouses = (bool) $user->is_all_warehouses;
    $allowedWarehouseIds = [];
    if (! $is_all_warehouses) {
        $allowedWarehouseIds = UserWarehouse::where('user_id', $user->id)
            ->pluck('warehouse_id')
            ->toArray();
    }

    // Paging/sort
    $perPage = (int) ($request->limit ?? 10);
    $pageStart = (int) ($request->page ?? 1);
    $offSet = ($pageStart * $perPage) - $perPage;

    $order = $request->get('SortField', 'age_days');
    $dir = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';

    // Date range
    $start = $request->filled('from')
        ? Carbon::parse($request->get('from'))->startOfDay()
        : now()->subDays(29)->startOfDay();

    $end = $request->filled('to')
        ? Carbon::parse($request->get('to'))->endOfDay()
        : now()->endOfDay();

    // Filters
    $warehouseId = $request->integer('warehouse_id') ?: null;
    $search = trim((string) $request->get('search', ''));

    // ✅ If restricted: ignore warehouse filter if not allowed
    if (! $is_all_warehouses && $warehouseId && ! in_array($warehouseId, $allowedWarehouseIds, true)) {
        $warehouseId = null;
    }

    // Date expression (prefer d.date; fallback to created_at)
    $dtExpr  = "COALESCE(CONCAT(d.date,' 00:00:00'), d.created_at)";
    $ageExpr = 'DATEDIFF(CURDATE(), COALESCE(d.date, DATE(d.created_at)))';

    $base = DB::table('draft_sales as d')
        ->leftJoin('clients as c', 'c.id', '=', 'd.client_id')
        ->leftJoin('warehouses as w', 'w.id', '=', 'd.warehouse_id')
        ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
        ->whereNull('d.deleted_at')
        ->whereBetween(DB::raw($dtExpr), [$start, $end])

        // ✅ Restrict by record_view (if user cannot view all records)
        ->when(! $view_records, function ($q) use ($user) {
            $q->where('d.user_id', $user->id);
        })

        // ✅ Restrict by assigned warehouses
        ->when(! $is_all_warehouses, function ($q) use ($allowedWarehouseIds) {
            $q->whereIn('d.warehouse_id', $allowedWarehouseIds);
        })

        // existing warehouse filter (kept)
        ->when($warehouseId, fn ($q) => $q->where('d.warehouse_id', $warehouseId))

        // existing search (kept)
        ->when($search !== '', function ($q) use ($search) {
            $q->where(function ($qq) use ($search) {
                $qq->where('d.Ref', 'LIKE', "%{$search}%")
                    ->orWhere('c.name', 'LIKE', "%{$search}%")
                    ->orWhere('c.code', 'LIKE', "%{$search}%")
                    ->orWhere('w.name', 'LIKE', "%{$search}%")
                    ->orWhere('u.username', 'LIKE', "%{$search}%");
            });
        });

    $totalRows = (clone $base)->count();

    // ---- Whole-set aggregates (pending banner + charts) -------------------
    $summaryRow = (clone $base)->selectRaw("
        COUNT(*) as drafts,
        ROUND(COALESCE(SUM(d.GrandTotal), 0), 2) as value,
        ROUND(COALESCE(AVG({$ageExpr}), 0)) as avg_age,
        COALESCE(MAX({$ageExpr}), 0) as oldest,
        SUM(CASE WHEN {$ageExpr} >= 30 THEN 1 ELSE 0 END) as stale
    ")->first();
    $summary = [
        'drafts' => (int) ($summaryRow->drafts ?? 0),
        'value' => (float) ($summaryRow->value ?? 0),
        'avg_age' => (int) ($summaryRow->avg_age ?? 0),
        'oldest' => (int) ($summaryRow->oldest ?? 0),
        'stale' => (int) ($summaryRow->stale ?? 0),
    ];

    // Value + count per age bucket (how stale is the pending pipeline).
    $bucketRow = (clone $base)->selectRaw("
        ROUND(SUM(CASE WHEN {$ageExpr} <= 7 THEN d.GrandTotal ELSE 0 END), 2) as v7,
        ROUND(SUM(CASE WHEN {$ageExpr} BETWEEN 8 AND 14 THEN d.GrandTotal ELSE 0 END), 2) as v14,
        ROUND(SUM(CASE WHEN {$ageExpr} BETWEEN 15 AND 30 THEN d.GrandTotal ELSE 0 END), 2) as v30,
        ROUND(SUM(CASE WHEN {$ageExpr} BETWEEN 31 AND 90 THEN d.GrandTotal ELSE 0 END), 2) as v90,
        ROUND(SUM(CASE WHEN {$ageExpr} > 90 THEN d.GrandTotal ELSE 0 END), 2) as vmax,
        SUM(CASE WHEN {$ageExpr} <= 7 THEN 1 ELSE 0 END) as c7,
        SUM(CASE WHEN {$ageExpr} BETWEEN 8 AND 14 THEN 1 ELSE 0 END) as c14,
        SUM(CASE WHEN {$ageExpr} BETWEEN 15 AND 30 THEN 1 ELSE 0 END) as c30,
        SUM(CASE WHEN {$ageExpr} BETWEEN 31 AND 90 THEN 1 ELSE 0 END) as c90,
        SUM(CASE WHEN {$ageExpr} > 90 THEN 1 ELSE 0 END) as cmax
    ")->first();
    $age_buckets = [
        ['key' => 'd0_7', 'value' => (float) ($bucketRow->v7 ?? 0), 'count' => (int) ($bucketRow->c7 ?? 0)],
        ['key' => 'd8_14', 'value' => (float) ($bucketRow->v14 ?? 0), 'count' => (int) ($bucketRow->c14 ?? 0)],
        ['key' => 'd15_30', 'value' => (float) ($bucketRow->v30 ?? 0), 'count' => (int) ($bucketRow->c30 ?? 0)],
        ['key' => 'd31_90', 'value' => (float) ($bucketRow->v90 ?? 0), 'count' => (int) ($bucketRow->c90 ?? 0)],
        ['key' => 'gt90', 'value' => (float) ($bucketRow->vmax ?? 0), 'count' => (int) ($bucketRow->cmax ?? 0)],
    ];

    // Who leaves drafts behind.
    $by_user = (clone $base)
        ->selectRaw("COALESCE(u.username, '---') as name, COUNT(*) as count, ROUND(COALESCE(SUM(d.GrandTotal), 0), 2) as value")
        ->groupBy('d.user_id', 'u.username')
        ->orderByDesc('value')
        ->limit(8)
        ->get();
    // ------------------------------------------------------------------------

    $select = [
        'd.id', 'd.Ref', 'd.date', 'd.created_at', 'd.GrandTotal', 'd.TaxNet', 'd.tax_rate', 'd.discount', 'd.shipping',
        'c.name as client_name', 'w.name as warehouse_name', 'u.username as user_name',
        DB::raw("$ageExpr as age_days"),
    ];

    $rowsQ = (clone $base)->select($select);

    $sortableComputed = [
        'age_days' => $ageExpr,
        'client' => 'c.name',
        'warehouse' => 'w.name',
        'user' => 'u.username',
        'created_at' => 'd.created_at',
        'date' => 'd.date',
        'Ref' => 'd.Ref',
        'GrandTotal' => 'd.GrandTotal',
        'TaxNet' => 'd.TaxNet',
        'discount' => 'd.discount',
        'shipping' => 'd.shipping',
    ];

    if (isset($sortableComputed[$order])) {
        $rowsQ->orderByRaw($sortableComputed[$order].' '.($dir === 'asc' ? 'ASC' : 'DESC'));
    } else {
        $rowsQ->orderByRaw($ageExpr.' DESC');
    }

    if ($perPage !== -1) {
        $rowsQ->offset($offSet)->limit($perPage);
    }

    $rows = $rowsQ->get();

    $data = $rows->map(function ($r) {
        $when = $r->date ?: $r->created_at;
        $dateFormatted = $when ? Carbon::parse($when)->format('Y-m-d') : null;

        return [
            'id' => (int) $r->id,
            'Ref' => $r->Ref,
            'date' => $dateFormatted,
            'client' => $r->client_name,
            'warehouse' => $r->warehouse_name,
            'user' => $r->user_name,
            'GrandTotal' => (float) $r->GrandTotal,
            'TaxNet' => (float) $r->TaxNet,
            'tax_rate' => (float) $r->tax_rate,
            'discount' => (float) $r->discount,
            'shipping' => (float) $r->shipping,
            'age_days' => (int) $r->age_days,
            'status' => 'Draft',
        ];
    })->all();

    // ✅ Warehouses dropdown: only assigned warehouses (or all if allowed)
    if ($is_all_warehouses) {
        $warehouses = \App\Models\Warehouse::whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);
    } else {
        $warehouses = \App\Models\Warehouse::whereNull('deleted_at')
            ->whereIn('id', $allowedWarehouseIds)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    return response()->json([
        'report' => $data,
        'totalRows' => $totalRows,
        'summary' => $summary,
        'age_buckets' => $age_buckets,
        'by_user' => $by_user,
        'warehouses' => $warehouses,
    ]);

}



    public function discountSummary(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'discount_summary_report', \App\Models\Sale::class);

        // Date range (default last 30 days)
        $start = $request->filled('from') ? \Carbon\Carbon::parse($request->get('from'))->startOfDay()
                                        : now()->subDays(29)->startOfDay();
        $end = $request->filled('to') ? \Carbon\Carbon::parse($request->get('to'))->endOfDay()
                                        : now()->endOfDay();

        $search = trim((string) $request->get('search', ''));

        // paging/sort
        $perPage = max(1, (int) ($request->get('limit', 10)));
        $page = max(1, (int) ($request->get('page', 1)));
        $offset = ($page - 1) * $perPage;

        $order = $request->get('SortField', 'date_time');
        $dir = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowed = ['sale_id', 'date_time', 'user_name', 'total_discount'];
        if (! in_array($order, $allowed, true)) {
            $order = 'date_time';
        }

        // Date expr (handles optional time)
        $dateExpr = "COALESCE(CONCAT(s.date,' ',IFNULL(s.time,'00:00:00')), s.created_at)";
        $between = [$start->toDateTimeString(), $end->toDateTimeString()];

        // ---- LINE discount value on each detail row ----
        // Handles both numeric (1/2) and string ('percent'/'fixed') methods.
        $lineDiscountExpr = "
        CASE
            WHEN sd.discount IS NULL THEN 0
            WHEN (sd.discount_method IN ('percent','percentage','%') OR sd.discount_method = 1)
            THEN COALESCE(sd.price,0) * COALESCE(sd.quantity,0) * COALESCE(sd.discount,0)/100
            WHEN (sd.discount_method IN ('fixed','amount','value') OR sd.discount_method = 2)
            THEN COALESCE(sd.discount,0) * COALESCE(sd.quantity,0)
            ELSE 0
        END
        ";

        // ---- HEADER discount per sale (manual + points, tracked separately) ----
        // headerManualExpr: monetary value of order-level (header) discount, respecting discount method.
        // For fixed discounts: use s.discount as-is.
        // For percentage discounts: derive the monetary amount from stored fields.
        //
        // Let:
        //  - T  = GrandTotal
        //  - Tx = TaxNet
        //  - Sh = shipping
        //  - Dp = discount_from_points
        //  - P  = discount (percentage, e.g. 10 for 10%)
        //
        // Then subtotal AFTER header discounts but BEFORE tax/shipping is:
        //    S0 = T - Tx - Sh
        //
        // If header discount is percentage P applied on subtotal BEFORE discount+points, with extra points discount Dp:
        //    Let Dm = manual (percentage) discount amount.
        //    Let S  = subtotal BEFORE header discounts = S0 + Dm + Dp
        //
        //    Dm = P/100 * S = P/100 * (S0 + Dm + Dp)
        // => Dm * (1 - P/100) = (P/100) * (S0 + Dp)
        // => Dm = (P/100) * (S0 + Dp) / (1 - P/100)
        //
        // We compute that in SQL when discount method is percentage, else fall back to fixed amount.
        $headerManualExpr = "
        CASE
            WHEN s.discount IS NULL THEN 0
            WHEN (s.discount_Method IN ('1','percent','percentage','%') OR s.discount_Method = 1)
            THEN
                (COALESCE(s.discount,0) / 100.0)
                * (
                    (COALESCE(s.GrandTotal,0) - COALESCE(s.TaxNet,0) - COALESCE(s.shipping,0) + COALESCE(s.discount_from_points,0))
                )
                / NULLIF(1 - (COALESCE(s.discount,0) / 100.0), 0)
            ELSE COALESCE(s.discount,0)
        END
        ";

        // headerPointsExpr: monetary value of points-based discount (always a fixed amount)
        $headerPointsExpr = 'COALESCE(s.discount_from_points,0)';

        // Base: completed sales within date range
        $detailsBase = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->whereNull('s.deleted_at')
            ->where('s.statut', 'completed')
            ->whereBetween(DB::raw($dateExpr), $between);

        if ($search !== '') {
            $detailsBase->where(function ($q) use ($search) {
                $q->where('u.username', 'LIKE', "%{$search}%")
                    ->orWhere('s.id', 'LIKE', "%{$search}%");
            });
        }

        // A. OVERALL TOTAL = sum(line) + sum(header manual) + sum(header points)
        $overallLine = (clone $detailsBase)->selectRaw("COALESCE(SUM($lineDiscountExpr),0) as t")->value('t') ?? 0;

        // Use header-only aggregation to avoid multiplying header by line count
        $headerBase = DB::table('sales as s')
            ->whereNull('s.deleted_at')
            ->where('s.statut', 'completed')
            ->whereBetween(DB::raw($dateExpr), $between);

        if ($search !== '') {
            $headerBase->leftJoin('users as u', 'u.id', '=', 's.user_id')
                ->where(function ($q) use ($search) {
                    $q->where('u.username', 'LIKE', "%{$search}%")
                        ->orWhere('s.id', 'LIKE', "%{$search}%");
                });
        }

        $overallHeaderManual = (clone $headerBase)->selectRaw("COALESCE(SUM($headerManualExpr),0) as t")->value('t') ?? 0;
        $overallHeaderPoints = (clone $headerBase)->selectRaw("COALESCE(SUM($headerPointsExpr),0) as t")->value('t') ?? 0;
        $overallTotal = (float) $overallLine + (float) $overallHeaderManual + (float) $overallHeaderPoints;

        // B. TIMESERIES per day = (sum line per day) + (sum header manual per day) + (sum header points per day)
        $tsLine = (clone $detailsBase)
            ->selectRaw('DATE(s.date) as d')
            ->selectRaw("COALESCE(SUM($lineDiscountExpr),0) as line_total")
            ->groupBy('d')->get()->keyBy('d');

        $tsHeaderManual = (clone $headerBase)
            ->selectRaw('DATE(s.date) as d')
            ->selectRaw("COALESCE(SUM($headerManualExpr),0) as header_manual_total")
            ->groupBy('d')->get()->keyBy('d');

        $tsHeaderPoints = (clone $headerBase)
            ->selectRaw('DATE(s.date) as d')
            ->selectRaw("COALESCE(SUM($headerPointsExpr),0) as header_points_total")
            ->groupBy('d')->get()->keyBy('d');

        // merge days
        $allDays = collect($tsLine->keys())
            ->merge($tsHeaderManual->keys())
            ->merge($tsHeaderPoints->keys())
            ->unique()
            ->sort();
        $timeseries = $allDays->map(function ($d) use ($tsLine, $tsHeaderManual, $tsHeaderPoints) {
            $l = (float) ($tsLine[$d]->line_total ?? 0);
            $hm = (float) ($tsHeaderManual[$d]->header_manual_total ?? 0);
            $hp = (float) ($tsHeaderPoints[$d]->header_points_total ?? 0);

            return (object) ['d' => $d, 'total_discount' => $l + $hm + $hp];
        })->values();

        // C. TABLE rows — one row per sale with BOTH components (no duplication)
        $tableBase = (clone $detailsBase)
            ->groupBy('s.id', 'u.username', 's.date', 's.time', 's.created_at')
            ->selectRaw('s.id as sale_id')
            ->selectRaw("$dateExpr as dt")
            ->selectRaw('COALESCE(u.username,"—") as user_name')
            ->selectRaw("COALESCE(SUM($lineDiscountExpr),0) as line_discount")
            ->selectRaw("MAX($headerManualExpr) as header_manual_discount") // manual header value once per sale
            ->selectRaw("MAX($headerPointsExpr) as header_points_discount") // points header value once per sale
            ->selectRaw("(COALESCE(SUM($lineDiscountExpr),0) + COALESCE(MAX($headerManualExpr),0) + COALESCE(MAX($headerPointsExpr),0)) as total_discount");

        // Count rows safely
        $totalRows = DB::query()->fromSub($tableBase, 'x')->count();

        // Fetch page
        $sortCol = $order === 'date_time' ? 'dt' : $order;
        $rows = $tableBase
            ->orderBy($sortCol, $dir)
            ->offset($offset)->limit($perPage)
            ->get()
            ->map(function ($r) {
                return [
                    'sale_id' => (int) $r->sale_id,
                    'date_time' => \Carbon\Carbon::parse($r->dt)->format('Y-m-d H:i'),
                    'user_name' => $r->user_name,
                    'total_discount' => (float) $r->total_discount,
                    // expose components: line, manual header, points header
                    'line_discount' => (float) $r->line_discount,
                    'header_manual_discount' => (float) $r->header_manual_discount,
                    'header_points_discount' => (float) $r->header_points_discount,
                ];
            });

        return response()->json([
            'report' => $rows,
            'totalRows' => $totalRows,
            'overall_total' => (float) $overallTotal,
            'timeseries' => $timeseries,
        ]);
    }

    public function taxSummary(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'tax_summary_report', \App\Models\Sale::class);

        $start = $request->filled('from') ? \Carbon\Carbon::parse($request->get('from'))->startOfDay()
                                        : now()->subDays(29)->startOfDay();
        $end = $request->filled('to') ? \Carbon\Carbon::parse($request->get('to'))->endOfDay()
                                        : now()->endOfDay();

        $search = trim((string) $request->get('search', ''));
        $perPage = max(1, (int) ($request->get('limit', 10)));
        $page = max(1, (int) ($request->get('page', 1)));
        $offset = ($page - 1) * $perPage;

        $order = $request->get('SortField', 'date_time');
        $dir = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowed = ['sale_id', 'date_time', 'user_name', 'taxable_base', 'tax_collected', 'effective_rate'];
        if (! in_array($order, $allowed, true)) {
            $order = 'date_time';
        }

        $dateExpr = "COALESCE(CONCAT(s.date,' ',IFNULL(s.time,'00:00:00')), s.created_at)";
        $dExpr = 'DATE(COALESCE(s.date, DATE(s.created_at)))';
        $between = [$start->toDateTimeString(), $end->toDateTimeString()];

        // === expressions (paste from block above) ===
        $unitSubtotalExpr = 'COALESCE(sd.price,0)';
        $discountPerUnitExpr = "
        CASE
            WHEN sd.discount IS NULL THEN 0
            WHEN (sd.discount_method IN ('fixed','amount','value') OR sd.discount_method = 2) 
            THEN COALESCE(sd.discount,0)
            ELSE COALESCE(sd.price,0) * COALESCE(sd.discount,0) / 100
        END
        ";
        $unitAfterDiscExpr = "GREATEST( COALESCE(sd.price,0) - ($discountPerUnitExpr), 0 )";
        $rateExpr = 'COALESCE(sd.TaxNet,0) / 100';
        $taxPerUnitExpr = "($unitAfterDiscExpr) * ($rateExpr)";
        $basePerUnitExpr = "
        CASE
            WHEN (sd.tax_method IN ('2','Inclusive')) 
            THEN GREATEST(($unitAfterDiscExpr) - ($taxPerUnitExpr), 0)
            ELSE ($unitAfterDiscExpr)
        END
        ";
        $qtyExpr = 'COALESCE(sd.quantity,0)';
        $taxableBaseExpr = "($basePerUnitExpr) * $qtyExpr";
        $taxAmountExpr = "($taxPerUnitExpr) * $qtyExpr";

        $base = DB::table('sale_details as sd')
            ->join('sales as s', 's.id', '=', 'sd.sale_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->whereNull('s.deleted_at')
            ->where('s.statut', 'completed')
            ->whereBetween(DB::raw($dateExpr), $between);

        if ($search !== '') {
            $base->where(function ($q) use ($search) {
                $q->where('u.username', 'LIKE', "%{$search}%")
                    ->orWhere('s.id', 'LIKE', "%{$search}%");
            });
        }

        // Totals for filtered range
        $totalsRow = (clone $base)
            ->selectRaw("COALESCE(SUM($taxableBaseExpr),0) as base_total")
            ->selectRaw("COALESCE(SUM($taxAmountExpr),0)   as tax_total")
            ->first();

        $totals = [
            'base' => (float) ($totalsRow->base_total ?? 0),
            'tax' => (float) ($totalsRow->tax_total ?? 0),
        ];

        // Timeseries per day
        $timeseries = (clone $base)
            ->selectRaw("$dExpr as d")
            ->selectRaw("COALESCE(SUM($taxableBaseExpr),0) as taxable_base")
            ->selectRaw("COALESCE(SUM($taxAmountExpr),0)   as tax_collected")
            ->groupBy('d')->orderBy('d', 'asc')->get();

        // Table: one row per sale
        $tableBase = (clone $base)
            ->groupBy('s.id', 'u.username', 's.date', 's.time', 's.created_at')
            ->selectRaw('s.id as sale_id')
            ->selectRaw("$dateExpr as dt")
            ->selectRaw('COALESCE(u.username,"—") as user_name')
            ->selectRaw("COALESCE(SUM($taxableBaseExpr),0) as taxable_base")
            ->selectRaw("COALESCE(SUM($taxAmountExpr),0)   as tax_collected")
            ->selectRaw("CASE WHEN SUM($taxableBaseExpr)=0 
                    THEN NULL 
                    ELSE (SUM($taxAmountExpr)/SUM($taxableBaseExpr))*100 
                END as effective_rate");

        $totalRows = DB::query()->fromSub($tableBase, 'x')->count();
        $sortCol = $order === 'date_time' ? 'dt' : $order;

        $rows = $tableBase
            ->orderBy($sortCol, $dir)
            ->offset($offset)->limit($perPage)
            ->get()
            ->map(function ($r) {
                return [
                    'sale_id' => (int) $r->sale_id,
                    'date_time' => \Carbon\Carbon::parse($r->dt)->format('Y-m-d H:i'),
                    'user_name' => $r->user_name,
                    'taxable_base' => (float) $r->taxable_base,
                    'tax_collected' => (float) $r->tax_collected,
                    'effective_rate' => is_null($r->effective_rate) ? null : round((float) $r->effective_rate, 2),
                ];
            });

        return response()->json([
            'report' => $rows,
            'totalRows' => $totalRows,
            'totals' => $totals,
            'timeseries' => $timeseries,
        ]);
    }

    public function customerLoyaltyPoints(Request $request)
    {
        return app(Reports\CustomerReportController::class)->customerLoyaltyPoints($request);
    }

    public function stockAging(Request $request)
    {
        return app(Reports\StockReportController::class)->stockAging($request);
    }

    public function stockAgingFilters(Request $request)
    {
        return app(Reports\StockReportController::class)->stockAgingFilters($request);
    }



    public function stockTransferReport(Request $request)
    {
        return app(Reports\StockReportController::class)->stockTransferReport($request);
    }


    public function stockAdjustmentReport(Request $request)
    {
        return app(Reports\StockReportController::class)->stockAdjustmentReport($request);
    }


    public function topSuppliersReport(Request $request)
    {
        return app(Reports\PurchaseReportController::class)->topSuppliersReport($request);
    }

    public function expiryReport(Request $request)
    {
        return app(Reports\StockReportController::class)->expiryReport($request);
    }


}
