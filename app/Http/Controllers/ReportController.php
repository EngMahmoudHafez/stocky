<?php

namespace App\Http\Controllers;

use App\Traits\CalculatesCogsAndAverageCost;
use Illuminate\Http\Request;

/**
 * Report endpoints (routes/api.php "report/*").
 *
 * The report code lives in App\Http\Controllers\Reports, one controller per
 * report family. The actions below keep their original names and signatures
 * and only delegate, so route URIs, names, middleware and the permission
 * checks inside each report stay exactly as they were.
 */
class ReportController extends BaseController
{
    use CalculatesCogsAndAverageCost;

    // Sales

    public function Get_last_Sales()
    {
        return app(Reports\SalesReportController::class)->Get_last_Sales();
    }

    public function Report_Sales(Request $request)
    {
        return app(Reports\SalesReportController::class)->Report_Sales($request);
    }

    public function warrantyGuaranteeReport(Request $request)
    {
        return app(Reports\SalesReportController::class)->warrantyGuaranteeReport($request);
    }

    public function return_ratio_report(Request $request)
    {
        return app(Reports\SalesReportController::class)->return_ratio_report($request);
    }

    public function report_top_products(request $request)
    {
        return app(Reports\SalesReportController::class)->report_top_products($request);
    }

    public function sales_by_category_report(Request $request)
    {
        return app(Reports\SalesReportController::class)->sales_by_category_report($request);
    }

    public function sales_by_brand_report(Request $request)
    {
        return app(Reports\SalesReportController::class)->sales_by_brand_report($request);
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

    // Customers

    public function Client_Report(request $request)
    {
        return app(Reports\CustomerReportController::class)->Client_Report($request);
    }

    public function Client_Report_detail(request $request, $id)
    {
        return app(Reports\CustomerReportController::class)->Client_Report_detail($request, $id);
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

    public function report_top_customers(request $request)
    {
        return app(Reports\CustomerReportController::class)->report_top_customers($request);
    }

    public function download_report_client_pdf(Request $request, $id)
    {
        return app(Reports\CustomerReportController::class)->download_report_client_pdf($request, $id);
    }

    public function inactiveCustomers(Request $request)
    {
        return app(Reports\CustomerReportController::class)->inactiveCustomers($request);
    }

    public function customerLoyaltyPoints(Request $request)
    {
        return app(Reports\CustomerReportController::class)->customerLoyaltyPoints($request);
    }

    // Purchases and suppliers

    public function Provider_Report_detail(request $request, $id)
    {
        return app(Reports\PurchaseReportController::class)->Provider_Report_detail($request, $id);
    }

    public function Report_Purchases(Request $request)
    {
        return app(Reports\PurchaseReportController::class)->Report_Purchases($request);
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

    public function download_report_provider_pdf(Request $request, $id)
    {
        return app(Reports\PurchaseReportController::class)->download_report_provider_pdf($request, $id);
    }

    public function topSuppliersReport(Request $request)
    {
        return app(Reports\PurchaseReportController::class)->topSuppliersReport($request);
    }

    // Warehouses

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

    // Users and staff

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

    public function seller_report(Request $request)
    {
        return app(Reports\UserReportController::class)->seller_report($request);
    }

    public function attendance_summary(Request $request)
    {
        return app(Reports\UserReportController::class)->attendance_summary($request);
    }

    // Products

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

    public function get_average_cost_by_product($product_id, $product_variant_id, $warehouse_id)
    {
        return app(Reports\ProductReportController::class)->get_average_cost_by_product($product_id, $product_variant_id, $warehouse_id);
    }

    // Stock and inventory

    public function stock_Report(request $request)
    {
        return app(Reports\StockReportController::class)->stock_Report($request);
    }

    public function negative_stock_report(Request $request)
    {
        return app(Reports\StockReportController::class)->negative_stock_report($request);
    }

    public function inventory_valuation_summary(Request $request)
    {
        return app(Reports\StockReportController::class)->inventory_valuation_summary($request);
    }

    public function stock_inventory_valuation(Request $request)
    {
        return app(Reports\StockReportController::class)->stock_inventory_valuation($request);
    }

    public function zeroSalesProducts(Request $request)
    {
        return app(Reports\StockReportController::class)->zeroSalesProducts($request);
    }

    public function deadStock(Request $request)
    {
        return app(Reports\StockReportController::class)->deadStock($request);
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

    public function expiryReport(Request $request)
    {
        return app(Reports\StockReportController::class)->expiryReport($request);
    }

    // Finance

    public function ProfitAndLoss(Request $request)
    {
        return app(Reports\FinanceReportController::class)->ProfitAndLoss($request);
    }

    public function analyticsSummary(Request $request)
    {
        return app(Reports\FinanceReportController::class)->analyticsSummary($request);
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
}
