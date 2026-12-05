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
 * Sales reports: last sales, sales report, warranty / guarantee, return ratio,
 * top products, sales by category / brand, draft invoices, discount and tax summaries.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class SalesReportController extends BaseController
{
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
}
