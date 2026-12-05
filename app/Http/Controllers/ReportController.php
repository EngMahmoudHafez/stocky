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
    public function Get_last_Sales()
    {
        return app(Reports\SalesReportController::class)->Get_last_Sales();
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

    public function Report_Sales(Request $request)
    {
        return app(Reports\SalesReportController::class)->Report_Sales($request);
    }


    public function warrantyGuaranteeReport(Request $request)
    {
        return app(Reports\SalesReportController::class)->warrantyGuaranteeReport($request);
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
    

    public function return_ratio_report(Request $request)
    {
        return app(Reports\SalesReportController::class)->return_ratio_report($request);
    }

    public function report_top_products(request $request)
    {
        return app(Reports\SalesReportController::class)->report_top_products($request);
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
        return app(Reports\SalesReportController::class)->sales_by_category_report($request);
    }

  
    public function sales_by_brand_report(Request $request)
    {
        return app(Reports\SalesReportController::class)->sales_by_brand_report($request);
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
        return app(Reports\SalesReportController::class)->draftInvoices($request);
    }



    public function discountSummary(Request $request)
    {
        return app(Reports\SalesReportController::class)->discountSummary($request);
    }

    public function taxSummary(Request $request)
    {
        return app(Reports\SalesReportController::class)->taxSummary($request);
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
