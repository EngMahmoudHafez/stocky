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

    public function ProfitAndLoss(Request $request)
    {
        return app(Reports\FinanceReportController::class)->ProfitAndLoss($request);
    }



    public function analyticsSummary(Request $request)
    {
        return app(Reports\FinanceReportController::class)->analyticsSummary($request);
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

    public function expenses_report(request $request)
    {
        return app(Reports\FinanceReportController::class)->expenses_report($request);
    }

    public function deposits_report(request $request)
    {
        return app(Reports\FinanceReportController::class)->deposits_report($request);
    }

    public function report_transactions(Request $request)
    {
        return app(Reports\FinanceReportController::class)->report_transactions($request);
    }

    public function cash_flow_report(Request $request)
    {
        return app(Reports\FinanceReportController::class)->cash_flow_report($request);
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
