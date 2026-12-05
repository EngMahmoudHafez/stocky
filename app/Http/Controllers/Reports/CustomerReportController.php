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
 * Customer reports: customer list and detail, per-customer sales / payments /
 * quotations / returns, the customer PDF, top and inactive customers, loyalty.
 *
 * Moved verbatim from ReportController, which keeps thin delegating actions so
 * the routes and their names stay unchanged.
 */
class CustomerReportController extends BaseController
{
    use SortsReportRows;

    // ----------------- Customers Report -----------------------\\

    public function Client_Report(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];

        // total_sales / total_amount / total_paid / due are aggregated per client
        // in PHP below, so they are not real `clients` columns. Order the SQL
        // query by a real column and sort the built rows afterwards.
        $realCols = ['id', 'name', 'code', 'phone'];
        $sqlOrder = in_array($order, $realCols, true) ? $order : 'id';

        $clients = Client::where('deleted_at', '=', null)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('code', 'LIKE', "%{$request->search}%")
                        ->orWhere('phone', 'LIKE', "%{$request->search}%");
                });
            });

        $totalRows = $clients->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        // ---- Whole-set aggregates (summary + charts) ----------------------
        // Same rules as the row loop below: completed sales only, due =
        // amount − paid; scoped to the same client search.
        $salesBase = function () use ($request) {
            $q = DB::table('sales')
                ->join('clients as c', 'c.id', '=', 'sales.client_id')
                ->whereNull('sales.deleted_at')
                ->whereNull('c.deleted_at')
                ->where('sales.statut', 'completed');
            if ($request->filled('search')) {
                $s = $request->search;
                $q->where(function ($qq) use ($s) {
                    $qq->where('c.name', 'LIKE', "%{$s}%")
                        ->orWhere('c.code', 'LIKE', "%{$s}%")
                        ->orWhere('c.phone', 'LIKE', "%{$s}%");
                });
            }
            return $q;
        };

        $totalsRow = $salesBase()
            ->selectRaw('ROUND(SUM(sales.GrandTotal), 2) as amount, ROUND(SUM(sales.paid_amount), 2) as paid, COUNT(DISTINCT sales.client_id) as active')
            ->first();

        $debtors = $salesBase()
            ->groupBy('sales.client_id')
            ->havingRaw('SUM(sales.GrandTotal) - SUM(sales.paid_amount) > 0.009')
            ->pluck('sales.client_id')
            ->count();

        $summary = [
            'customers' => (int) $totalRows,
            'active' => (int) ($totalsRow->active ?? 0),
            'amount' => (float) ($totalsRow->amount ?? 0),
            'paid' => (float) ($totalsRow->paid ?? 0),
            'due' => round(((float) ($totalsRow->amount ?? 0)) - ((float) ($totalsRow->paid ?? 0)), 2),
            'debtors' => (int) $debtors,
        ];

        $perClient = $salesBase()
            ->groupBy('sales.client_id', 'c.name')
            ->selectRaw('c.name as name, ROUND(SUM(sales.GrandTotal), 2) as amount, ROUND(SUM(sales.GrandTotal) - SUM(sales.paid_amount), 2) as due');

        // Revenue concentration: top 7 customers + Other.
        $topRows = (clone $perClient)->orderByDesc('amount')->limit(7)->get()
            ->filter(function ($r) {
                return $r->amount > 0;
            })->values();
        $top_customers = $topRows->map(function ($r) {
            return ['name' => $r->name, 'value' => (float) $r->amount];
        })->all();
        $otherAmount = round($summary['amount'] - $topRows->sum('amount'), 2);
        if ($otherAmount > 0) {
            $top_customers[] = ['name' => 'Other', 'value' => $otherAmount];
        }

        $top_debtors = (clone $perClient)
            ->havingRaw('SUM(sales.GrandTotal) - SUM(sales.paid_amount) > 0.009')
            ->orderByDesc('due')
            ->limit(8)
            ->get();
        // --------------------------------------------------------------------

        $clients = $clients->offset($offSet)
            ->limit($perPage)
            ->orderBy($sqlOrder, $dir ?: 'desc')
            ->get();

        // Page totals in two grouped queries instead of five per customer.
        $pageIds = $clients->pluck('id')->all();
        $saleTotals = DB::table('sales')->whereNull('deleted_at')->whereIn('client_id', $pageIds)->groupBy('client_id')
            ->selectRaw("client_id, COUNT(*) AS cnt,
                SUM(CASE WHEN statut = 'completed' THEN GrandTotal ELSE 0 END) AS amount,
                SUM(CASE WHEN statut = 'completed' THEN paid_amount ELSE 0 END) AS paid")
            ->get()->keyBy('client_id');
        $returnTotals = DB::table('sale_returns')->whereNull('deleted_at')->whereIn('client_id', $pageIds)->groupBy('client_id')
            ->selectRaw('client_id, SUM(GrandTotal) AS amount, SUM(paid_amount) AS paid')->get()->keyBy('client_id');

        foreach ($clients as $client) {
            $item['total_sales'] = (int) ($saleTotals[$client->id]->cnt ?? 0);
            $item['total_amount'] = (float) ($saleTotals[$client->id]->amount ?? 0);
            $item['total_paid'] = (float) ($saleTotals[$client->id]->paid ?? 0);

            $item['due'] = $item['total_amount'] - $item['total_paid'];

            $item['total_amount_return'] = (float) ($returnTotals[$client->id]->amount ?? 0);
            $item['total_paid_return'] = (float) ($returnTotals[$client->id]->paid ?? 0);

            $item['return_Due'] = $item['total_amount_return'] - $item['total_paid_return'];

            $item['name'] = $client->name;
            $item['phone'] = $client->phone;
            $item['code'] = $client->code;
            $item['id'] = $client->id;

            $data[] = $item;
        }

        // Sort the built page for a computed column (total_sales, due, …).
        if (!in_array($order, $realCols, true)) {
            $data = $this->sortRowsByKey($data, $order, $dir);
        }

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'summary' => $summary,
            'top_customers' => $top_customers,
            'top_debtors' => $top_debtors,
        ]);

    }

    // ----------------- Customers Report By ID-----------------------\\

    public function Client_Report_detail(request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);

        $client = Client::where('deleted_at', '=', null)->findOrFail($id);

        $data['total_sales'] = DB::table('sales')
            ->where('deleted_at', '=', null)
            ->where('client_id', $id)
            ->count();

        $data['total_amount'] = DB::table('sales')
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->where('client_id', $id)
            ->sum('GrandTotal');

        $data['total_paid'] = DB::table('sales')
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->where('client_id', $client->id)
            ->sum('paid_amount');

        $data['due'] = $data['total_amount'] - $data['total_paid'];

        return response()->json(['report' => $data]);
    }

    // -------------------- Get Sales By Clients -------------\\

    public function Sales_Client(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $sales = Sale::where('deleted_at', '=', null)->with('client', 'warehouse')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            })
            ->where('client_id', $request->id)
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('statut', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_statut', 'like', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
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

        $data = [];
        foreach ($sales as $sale) {
            $item['id'] = $sale->id;
            $item['date'] = $sale->date;
            $item['Ref'] = $sale->Ref;
            $item['warehouse_name'] = $sale['warehouse']->name;
            $item['client_name'] = $sale['client']->name;
            $item['statut'] = $sale->statut;
            $item['GrandTotal'] = $sale->GrandTotal;
            $item['paid_amount'] = $sale->paid_amount;
            $item['due'] = $sale->GrandTotal - $sale->paid_amount;
            $item['payment_status'] = $sale->payment_statut;
            $item['shipping_status'] = $sale->shipping_status;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'sales' => $data,
        ]);

    }

    // -------------------- Get Payments By Clients -------------\\

    public function Payments_Client(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();

        $payments = DB::table('payment_sales')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('payment_sales.user_id', '=', Auth::user()->id);
                }
            })
            ->where('payment_sales.deleted_at', '=', null)
            ->join('sales', 'payment_sales.sale_id', '=', 'sales.id')
            ->join('payment_methods', 'payment_sales.payment_method_id', '=', 'payment_methods.id')
            ->where('sales.client_id', $request->id)
             // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('payment_sales.Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_sales.date', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_methods.name', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                'payment_sales.date', 'payment_sales.Ref AS Ref', 'sales.Ref AS Sale_Ref',
                'payment_methods.name as payment_method', 'payment_sales.montant'
            );

        // Opening-balance receipts belong to the client's payment history too.
        $openingPayments = DB::table('client_opening_balance_payments')
            ->where(function ($query) use ($ShowRecord) {
                if (! $ShowRecord) {
                    return $query->where('client_opening_balance_payments.user_id', '=', Auth::user()->id);
                }
            })
            ->where('client_opening_balance_payments.deleted_at', '=', null)
            ->leftJoin('payment_methods', 'client_opening_balance_payments.payment_method_id', '=', 'payment_methods.id')
            ->where('client_opening_balance_payments.client_id', $request->id)
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('client_opening_balance_payments.Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere('client_opening_balance_payments.date', 'LIKE', "%{$request->search}%")
                        ->orWhere('payment_methods.name', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                'client_opening_balance_payments.date', 'client_opening_balance_payments.Ref AS Ref',
                DB::raw("'(Opening Balance)' AS Sale_Ref"),
                'payment_methods.name as payment_method', 'client_opening_balance_payments.montant'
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

    // -------------------- Get Quotations By Clients -------------\\

    public function Quotations_Client(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $ShowRecord = $user->hasRecordView();
        $data = [];

        $Quotations = Quotation::with('client', 'warehouse')
            ->where('deleted_at', '=', null)
            ->where('client_id', $request->id)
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
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('warehouse', function ($q) use ($request) {
                                $q->where('name', 'LIKE', "%{$request->search}%");
                            });
                        })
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
            $item['statut'] = $Quotation->statut;
            $item['warehouse_name'] = $Quotation['warehouse']->name;
            $item['client_name'] = $Quotation['client']->name;
            $item['GrandTotal'] = $Quotation->GrandTotal;

            $data[] = $item;
        }

        return response()->json([
            'quotations' => $data,
            'totalRows' => $totalRows,
        ]);
    }

    // -------------------- Get Returns By Client -------------\\

    public function Returns_Client(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);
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

        $SaleReturn = SaleReturn::where('deleted_at', '=', null)->with('sale', 'client', 'warehouse')
            ->where('client_id', $request->id)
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
            $item['Ref'] = $Sale_Return->Ref;
            $item['statut'] = $Sale_Return->statut;
            $item['client_name'] = $Sale_Return['client']->name;
            $item['sale_ref'] = $Sale_Return['sale'] ? $Sale_Return['sale']->Ref : '---';
            $item['sale_id'] = $Sale_Return['sale'] ? $Sale_Return['sale']->id : null;
            $item['warehouse_name'] = $Sale_Return['warehouse']->name;
            $item['GrandTotal'] = $Sale_Return->GrandTotal;
            $item['paid_amount'] = $Sale_Return->paid_amount;
            $item['due'] = $Sale_Return->GrandTotal - $Sale_Return->paid_amount;
            $item['payment_status'] = $Sale_Return->payment_statut;

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'returns_customer' => $data,
        ]);
    }

    // -------------------- report_top_customers -------------\\

    public function report_top_customers(request $request)
    {

        $this->authorizeForUser($request->user('api'), 'Top_customers', Client::class);

        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;

        // Date range (default last 30 days — legacy had no date filter at all).
        $today = Carbon::today();
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : $today->copy()->subDays(29)->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : $today->toDateString();
        if ($from > $to) {
            $from = $to;
        }

        // "Top by" metric: amount (revenue) | orders (sales count).
        $metric = ($request->order_by === 'orders') ? 'total_sales' : 'total';

        // Warehouse scope, consistent with the other reports.
        $allowed = null;
        if (! $user->is_all_warehouses) {
            $allowed = UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->toArray();
        }

        $base = fn () => Sale::where('sales.deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('sales.user_id', '=', Auth::user()->id);
                }
            })
            ->when($allowed !== null, fn ($q) => $q->whereIn('sales.warehouse_id', $allowed))
            ->whereBetween('sales.date', [$from, $to])
            ->join('clients', 'sales.client_id', '=', 'clients.id');

        $customers_data = $base()
            ->when($request->filled('search'), function ($q) use ($request) {
                $q->where(function ($qq) use ($request) {
                    $qq->where('clients.name', 'LIKE', "%{$request->search}%")
                        ->orWhere('clients.phone', 'LIKE', "%{$request->search}%")
                        ->orWhere('clients.email', 'LIKE', "%{$request->search}%");
                });
            })
            ->select(
                DB::raw('clients.name as name'),
                DB::raw('clients.phone as phone'),
                DB::raw('clients.email as email'),
                DB::raw('count(*) as total_sales'),
                DB::raw('sum(GrandTotal) as total'),
            )
            ->groupBy('clients.name');

        // Count the GROUPS via a derived table (explicit aliased select above).
        $totalRows = DB::table(DB::raw("({$customers_data->toSql()}) as sub"))
            ->mergeBindings($customers_data->getQuery())
            ->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $customers = $customers_data->offset($offSet)
            ->limit($perPage)
            ->orderBy($metric, 'desc')
            ->get();

        // ---- Whole-set stats + top-10 chart.
        $tot = $base()
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(GrandTotal),0) as revenue')
            ->first();
        $stats = [
            'customers' => (int) $totalRows,
            'orders' => (int) ($tot->orders_count ?? 0),
            'revenue' => round((float) ($tot->revenue ?? 0), 2),
            'avg_per_customer' => $totalRows > 0 ? round(($tot->revenue ?? 0) / $totalRows, 2) : 0,
        ];

        $chart = $base()
            ->select(
                DB::raw('clients.name as name'),
                DB::raw('count(*) as total_sales'),
                DB::raw('sum(GrandTotal) as total'),
            )
            ->groupBy('clients.name')
            ->orderBy($metric, 'desc')
            ->limit(10)
            ->get();

        return response()->json([
            'customers' => $customers,
            'totalRows' => $totalRows,
            'stats' => $stats,
            'chart' => $chart,
        ]);

    }

    // ------------- download_report_client_pdf -----------\\

    public function download_report_client_pdf(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'Reports_customers', Client::class);

        $helpers = new helpers;
        $client = Client::where('deleted_at', '=', null)->findOrFail($id);

        $Sales = Sale::where('deleted_at', '=', null)
            ->where([
                ['payment_statut', '!=', 'paid'],
                ['client_id', $id],
            ])->get();

        $sales_details = [];

        foreach ($Sales as $Sale) {

            $item_sale['date'] = $Sale['date'];
            $item_sale['Ref'] = $Sale['Ref'];
            $item_sale['GrandTotal'] = number_format($Sale['GrandTotal'], helpers::price_decimals(), '.', '');
            $item_sale['paid_amount'] = number_format($Sale['paid_amount'], helpers::price_decimals(), '.', '');
            $item_sale['due'] = number_format($item_sale['GrandTotal'] - $item_sale['paid_amount'], helpers::price_decimals(), '.', '');
            $item_sale['payment_status'] = $Sale['payment_statut'];

            $sales_details[] = $item_sale;
        }

        $data['client_name'] = $client->name;
        $data['phone'] = $client->phone;

        $data['total_sales'] = DB::table('sales')->where('deleted_at', '=', null)->where('client_id', $id)->count();

        $data['total_amount'] = DB::table('sales')
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->where('client_id', $client->id)
            ->sum('GrandTotal');

        $data['total_paid'] = DB::table('sales')
            ->where('deleted_at', '=', null)
            ->where('statut', 'completed')
            ->where('client_id', $client->id)
            ->sum('paid_amount');

        $data['due'] = $data['total_amount'] - $data['total_paid'];

        $data['total_amount_return'] = DB::table('sale_returns')
            ->where('deleted_at', '=', null)
            ->where('client_id', $client->id)
            ->sum('GrandTotal');

        $data['total_paid_return'] = DB::table('sale_returns')
            ->where('deleted_at', '=', null)
            ->where('client_id', $client->id)
            ->sum('paid_amount');

        $data['return_Due'] = $data['total_amount_return'] - $data['total_paid_return'];

        $symbol = $helpers->Get_Currency();
        $settings = Setting::where('deleted_at', '=', null)->first();

        $html = view('pdf.report_client_pdf', [
            'symbol' => $symbol,
            'client' => $data,
            'sales' => $sales_details,
            'setting' => $settings,
        ])->render();

        $arabic = new Arabic;
        $p = $arabic->arIdentify($html);
        for ($i = count($p) - 1; $i >= 0; $i -= 2) {
            $utf8ar = $arabic->utf8Glyphs(substr($html, $p[$i - 1], $p[$i] - $p[$i - 1]));
            $html = substr_replace($html, $utf8ar, $p[$i - 1], $p[$i] - $p[$i - 1]);
        }

        $pdf = \PDF::loadHTML($html, 'UTF-8');

        return $pdf->download('report_client.pdf');

    }

    public function inactiveCustomers(Request $request)
    {
        // Reuse your customers report permission or add a new one
        $this->authorizeForUser($request->user('api'), 'inactive_customers_report', Client::class);
        // OR: $this->authorizeForUser($request->user('api'), 'Reports_inactive_customers', Client::class);

        // ---- Inputs (with sane defaults) ----
        $perPage = (int) ($request->limit ?? 10);
        $pageStart = (int) ($request->page ?? 1);
        $offSet = ($pageStart * $perPage) - $perPage;

        $order = $request->SortField ?: 'name';
        $dir = $request->SortType ?: 'asc';

        // Only allow 30/60/90 (default 30)
        $period = (int) $request->period;
        if (! in_array($period, [30, 60, 90], true)) {
            $period = 30;
        }
        $cutoff = now()->subDays($period); // customers with last sale < cutoff (or null)

        // ---- Subquery: last completed sale per client ----
        // NOTE: you store sale date/time separately; concat to get proper latest datetime.
        $salesAgg = DB::table('sales')
            ->select([
                'client_id',
                DB::raw('MAX(CONCAT(date, " ", IFNULL(time,"00:00:00"))) AS last_sale_dt'),
                DB::raw('COUNT(*) AS sales_count'),
            ])
            ->whereNull('deleted_at')
            ->where('statut', 'completed')
            ->groupBy('client_id');

        // ---- Base query: clients left-joined to last sale ----
        $clientsBase = Client::query()
            ->from('clients')
            ->leftJoinSub($salesAgg, 's', 's.client_id', '=', 'clients.id')
            ->whereNull('clients.deleted_at')
            // global search (name/code/phone)
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->search;
                $q->where(function ($qq) use ($s) {
                    $qq->where('clients.name', 'LIKE', "%{$s}%")
                        ->orWhere('clients.code', 'LIKE', "%{$s}%")
                        ->orWhere('clients.phone', 'LIKE', "%{$s}%");
                });
            })
            // inactivity filter
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('s.last_sale_dt')
                    ->orWhere('s.last_sale_dt', '<', $cutoff->toDateTimeString());
            });

        // ---- Total rows (before pagination) ----
        $totalRows = (clone $clientsBase)->count();

        // ---- Whole-set stats + top-10 longest-inactive chart ----
        $aggRow = (clone $clientsBase)
            ->selectRaw('SUM(CASE WHEN s.last_sale_dt IS NULL THEN 1 ELSE 0 END) as never_c,
                         AVG(CASE WHEN s.last_sale_dt IS NOT NULL THEN TIMESTAMPDIFF(DAY, s.last_sale_dt, NOW()) END) as avg_days,
                         MAX(CASE WHEN s.last_sale_dt IS NOT NULL THEN TIMESTAMPDIFF(DAY, s.last_sale_dt, NOW()) END) as max_days')
            ->first();
        $stats = [
            'inactive' => (int) $totalRows,
            'never' => (int) ($aggRow->never_c ?? 0),
            'avg_days' => (int) round((float) ($aggRow->avg_days ?? 0)),
            'max_days' => (int) ($aggRow->max_days ?? 0),
        ];

        // Longest inactive among customers who HAVE purchased before.
        $chart = (clone $clientsBase)
            ->whereNotNull('s.last_sale_dt')
            ->orderByRaw('TIMESTAMPDIFF(DAY, s.last_sale_dt, NOW()) DESC')
            ->limit(10)
            ->selectRaw('clients.name as name, TIMESTAMPDIFF(DAY, s.last_sale_dt, NOW()) as days')
            ->get();

        // ---- Sorting (support computed column) ----
        $sortableComputed = [
            'days_inactive' => 'COALESCE(TIMESTAMPDIFF(DAY, s.last_sale_dt, NOW()), 99999)',
            'last_sale_at' => 's.last_sale_dt',
        ];

        if (isset($sortableComputed[$order])) {
            $clientsBase->orderByRaw($sortableComputed[$order].' '.($dir === 'desc' ? 'DESC' : 'ASC'));
        } else {
            // default to clients table columns
            $clientsBase->orderBy($order, $dir);
        }

        // ---- Fetch page ----
        $clients = $clientsBase
            ->select([
                'clients.id',
                'clients.name',
                'clients.code',
                'clients.phone',
                DB::raw('s.last_sale_dt'),
                DB::raw('COALESCE(s.sales_count, 0) AS total_sales'),
            ])
            ->when($perPage !== -1, fn ($q) => $q->offset($offSet)->limit($perPage))
            ->get();

        // ---- Shape payload ----
        $data = [];
        foreach ($clients as $c) {
            $lastAt = $c->last_sale_dt ? Carbon::parse($c->last_sale_dt) : null;
            $daysInactive = $lastAt ? (int) $lastAt->diffInDays(now()) : null;

            $data[] = [
                'id' => $c->id,
                'name' => $c->name,
                'code' => $c->code,
                'phone' => $c->phone,
                'last_sale_at' => $lastAt ? $lastAt->format('Y-m-d H:i') : null,
                'days_inactive' => $daysInactive ?? 99999, // for sorting; front-end can show "—" if null
                'total_sales' => (int) $c->total_sales,
                'status' => $lastAt ? 'Inactive' : 'Never Purchased',
            ];
        }

        return response()->json([
            'report' => $data,
            'totalRows' => $totalRows,
            'stats' => $stats,
            'chart' => $chart,
        ]);
    }

    // ===================== CUSTOMER LOYALTY POINTS REPORT =====================
    public function customerLoyaltyPoints(Request $request)
    {
        // Permission (create a permission key for this report if needed)
        try {
            $this->authorizeForUser($request->user('api'), 'customer_loyalty_points_report', \App\Models\Sale::class);
        } catch (\Throwable $e) { /* fallback allow if no policy */
        }

        // Date range
        $start = $request->filled('from') ? \Carbon\Carbon::parse($request->get('from'))->startOfDay() : now()->subDays(29)->startOfDay();
        $end = $request->filled('to') ? \Carbon\Carbon::parse($request->get('to'))->endOfDay() : now()->endOfDay();

        $search = trim((string) $request->get('search', ''));
        $perPage = max(1, (int) ($request->get('limit', 10)));
        $page = max(1, (int) ($request->get('page', 1)));
        $offset = ($page - 1) * $perPage;

        $order = $request->get('SortField', 'earned_points');
        $dir = strtolower($request->get('SortType', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowed = ['client_id', 'client_name', 'earned_points', 'redeemed_points', 'current_points'];
        if (! in_array($order, $allowed, true)) {
            $order = 'earned_points';
        }

        // Use created_at OR date/time on sales
        $dateExpr = "COALESCE(CONCAT(s.date,' ',IFNULL(s.time,'00:00:00')), s.created_at)";
        $between = [$start->toDateTimeString(), $end->toDateTimeString()];

        // Base completed sales in range — a factory so the aggregate queries
        // below (timeseries, leaderboard) reuse the exact same filters.
        $makeBase = function () use ($dateExpr, $between, $search) {
            $q = \DB::table('sales as s')
                ->join('clients as c', 'c.id', '=', 's.client_id')
                ->whereNull('s.deleted_at')
                ->where('s.statut', 'completed')
                ->whereBetween(\DB::raw($dateExpr), $between);
            if ($search !== '') {
                $q->where(function ($qq) use ($search) {
                    $qq->where('c.name', 'LIKE', "%{$search}%")
                        ->orWhere('c.email', 'LIKE', "%{$search}%")
                        ->orWhere('c.phone', 'LIKE', "%{$search}%");
                });
            }
            return $q;
        };

        $select = $makeBase()
            ->groupBy('c.id', 'c.name', 'c.points')
            ->selectRaw('c.id as client_id')
            ->selectRaw('c.name as client_name')
            ->selectRaw('COALESCE(SUM(s.earned_points),0) as earned_points')
            ->selectRaw('COALESCE(SUM(s.used_points),0) as redeemed_points')
            ->selectRaw('COALESCE(MAX(c.points),0) as current_points');

        // total rows
        $totalRows = \DB::query()->fromSub($select, 'x')->count();

        // page rows
        $rows = (clone $select)
            ->orderBy($order, $dir)
            ->offset($offset)->limit($perPage)
            ->get()
            ->map(function ($r) {
                return [
                    'client_id' => (int) $r->client_id,
                    'client_name' => $r->client_name,
                    'earned_points' => (float) $r->earned_points,
                    'redeemed_points' => (float) $r->redeemed_points,
                    'current_points' => (float) $r->current_points,
                ];
            });

        // overall totals in the same range
        $totals = (array) (\DB::query()->fromSub($select, 't')
            ->selectRaw('COALESCE(SUM(earned_points),0) as earned_total')
            ->selectRaw('COALESCE(SUM(redeemed_points),0) as redeemed_total')
            ->selectRaw('COALESCE(SUM(current_points),0) as balance_total')
            ->first() ?? []);

        // Daily earn/redeem flow for the trend chart.
        $timeseries = $makeBase()
            ->selectRaw("DATE({$dateExpr}) as d, ROUND(COALESCE(SUM(s.earned_points),0),2) as earned, ROUND(COALESCE(SUM(s.used_points),0),2) as redeemed")
            ->groupByRaw("DATE({$dateExpr})")
            ->orderByRaw("DATE({$dateExpr})")
            ->get();

        // Leaderboard: the members who earned the most in the range.
        $top_members = $makeBase()
            ->groupBy('c.id', 'c.name')
            ->selectRaw('c.name as name, ROUND(COALESCE(SUM(s.earned_points),0),2) as earned, ROUND(COALESCE(SUM(s.used_points),0),2) as redeemed, COALESCE(MAX(c.points),0) as balance')
            ->orderByDesc('earned')
            ->limit(5)
            ->get();

        return response()->json([
            'rows' => $rows,
            'totalRows' => $totalRows,
            'totals' => [
                'earned_total' => (float) ($totals['earned_total'] ?? 0),
                'redeemed_total' => (float) ($totals['redeemed_total'] ?? 0),
                'balance_total' => (float) ($totals['balance_total'] ?? 0),
            ],
            'timeseries' => $timeseries,
            'top_members' => $top_members,
        ]);
    }
}
