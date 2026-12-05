<?php

declare(strict_types=1);

namespace Tests\Mysql;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Smoke coverage for every routed /api/report/* endpoint served by
 * ReportController: each one answers 200 with the same top-level JSON keys
 * (in the same order) on a small seeded dataset (a sale with a payment and a
 * return, an expense and a received purchase). Guards moves of the report
 * code against missing imports, lost helpers and changed response shapes.
 */
class ReportsEndpointsSmokeTest extends FinanceTestCase
{
    use InventoryHelpers;

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 50);
        $owner = $this->signIn($this->owner());
        $supplier = $this->supplier();
        $sale = $this->sale($b, [[$item['product'], $item['variant'], 2, 300]], ['user_id' => $owner->id]);
        $this->salePayment($sale, 100, $b['cash']);
        $this->saleReturn($b, $sale, [[$item['product'], $item['variant'], 1, 300]], ['user_id' => $owner->id]);
        $this->expense($b['warehouse'], 40);
        $this->postJson('/api/purchases', $this->purchasePayload($supplier, $b['warehouse'], [
            $this->purchaseLine($item, $b['unit'], 5),
        ]))->assertOk();

        $this->ids = ['client' => $b['client'], 'supplier' => $supplier, 'product' => $item['product'], 'user' => $owner->id];
    }

    private function url(string $uri, string $kind): string
    {
        $id = $this->ids[$kind];

        return str_replace('{id}', (string) $id, $uri).'?'.http_build_query([
            'from' => now()->subMonth()->toDateString(), 'to' => now()->addDay()->toDateString(),
            'page' => 1, 'limit' => 10, 'SortField' => 'id', 'SortType' => 'desc', 'search' => '', 'id' => $id,
        ]);
    }

    public static function jsonEndpoints(): array
    {
        return [
            'analyticsSummary' => ['/api/report/analytics_summary', 'client', ['opening_stock_purchase_price', 'opening_stock_sale_price', 'total_purchase_excl_tax', 'total_stock_adjustment', 'total_expense', 'total_purchase_shipping_charge', 'total_transfer_shipping_charge', 'total_sell_discount', 'total_customer_reward', 'total_sell_return', 'closing_stock_purchase_price', 'closing_stock_sale_price', 'total_sales_excl_tax', 'total_sell_shipping_charge', 'total_purchase_return', 'total_purchase_discount', 'warehouses']],
            'attendance_summary' => ['/api/report/attendance_summary', 'client', ['report', 'totalRows', 'companies', 'employees', 'from', 'to', 'scope']],
            'cash_flow_report' => ['/api/report/cash_flow_report', 'client', ['rows', 'total_inflow', 'total_outflow', 'net_cash_flow', 'group_by', 'timeseries', 'warehouses', 'payment_methods', 'accounts']],
            'Client_Report' => ['/api/report/client', 'client', ['report', 'totalRows', 'summary', 'top_customers', 'top_debtors']],
            'Client_Report_detail' => ['/api/report/client/{id}', 'client', ['report']],
            'Payments_Client' => ['/api/report/client_payments', 'client', ['payments', 'totalRows']],
            'Quotations_Client' => ['/api/report/client_quotations', 'client', ['quotations', 'totalRows']],
            'Returns_Client' => ['/api/report/client_returns', 'client', ['totalRows', 'returns_customer']],
            'Sales_Client' => ['/api/report/client_sales', 'client', ['totalRows', 'sales']],
            'customerLoyaltyPoints' => ['/api/report/customer_loyalty_points', 'client', ['rows', 'totalRows', 'totals', 'timeseries', 'top_members']],
            'deadStock' => ['/api/report/dead_stock', 'client', ['report', 'totalRows', 'summary', 'top_frozen', 'by_category', 'page', 'perPage', 'range', 'brands', 'categories']],
            'deposits_report' => ['/api/report/deposits_report', 'client', ['reports', 'totalRows', 'kpis', 'timeseries']],
            'discountSummary' => ['/api/report/discount_summary', 'client', ['report', 'totalRows', 'overall_total', 'timeseries']],
            'draftInvoices' => ['/api/report/draft_invoices', 'client', ['report', 'totalRows', 'summary', 'age_buckets', 'by_user', 'warehouses']],
            'expenses_report' => ['/api/report/expenses_report', 'client', ['reports', 'totalRows', 'kpis', 'timeseries', 'warehouses']],
            'Expenses_Warehouse' => ['/api/report/expenses_warehouse', 'client', ['totalRows', 'expenses']],
            'expiryReport' => ['/api/report/expiry', 'client', ['batches', 'totalRows', 'warehouses', 'kpis', 'expiry_warning_days', 'supported']],
            'get_adjustment_by_product' => ['/api/report/get_adjustment_by_product', 'product', ['totalRows', 'adjustments']],
            'get_adjustment_by_user' => ['/api/report/get_adjustment_by_user', 'user', ['totalRows', 'adjustments']],
            'get_purchase_return_by_product' => ['/api/report/get_purchase_return_by_product', 'product', ['totalRows', 'purchases_return']],
            'get_purchase_return_by_user' => ['/api/report/get_purchase_return_by_user', 'user', ['totalRows', 'purchases_return']],
            'get_purchases_by_product' => ['/api/report/get_purchases_by_product', 'product', ['totalRows', 'purchases']],
            'get_purchases_by_user' => ['/api/report/get_purchases_by_user', 'user', ['totalRows', 'purchases']],
            'get_quotations_by_product' => ['/api/report/get_quotations_by_product', 'product', ['totalRows', 'quotations']],
            'get_quotations_by_user' => ['/api/report/get_quotations_by_user', 'user', ['quotations', 'totalRows']],
            'get_sales_by_product' => ['/api/report/get_sales_by_product', 'product', ['totalRows', 'sales']],
            'get_sales_by_user' => ['/api/report/get_sales_by_user', 'user', ['totalRows', 'sales']],
            'get_sales_return_by_product' => ['/api/report/get_sales_return_by_product', 'product', ['totalRows', 'sales_return']],
            'get_sales_return_by_user' => ['/api/report/get_sales_return_by_user', 'user', ['totalRows', 'sales_return']],
            'get_transfer_by_product' => ['/api/report/get_transfer_by_product', 'product', ['totalRows', 'transfers']],
            'get_transfer_by_user' => ['/api/report/get_transfer_by_user', 'user', ['totalRows', 'transfers']],
            'inactiveCustomers' => ['/api/report/inactive_customers', 'client', ['report', 'totalRows', 'stats', 'chart']],
            'Internal_Location_Report' => ['/api/report/internal_location_report', 'client', ['rows', 'totalRows', 'warehouses']],
            'inventory_valuation_summary' => ['/api/report/inventory_valuation_summary', 'client', ['reports', 'totalRows', 'summary', 'top_products', 'warehouse_values', 'warehouses']],
            'negative_stock_report' => ['/api/report/negative_stock', 'client', ['totalRows', 'rows', 'summary', 'worst_products', 'by_warehouse', 'warehouses']],
            'product_purchases_report' => ['/api/report/product_purchases_report', 'client', ['totalRows', 'purchases', 'suppliers', 'warehouses']],
            'product_report' => ['/api/report/product_report', 'client', ['products', 'stats', 'chart', 'totalRows', 'warehouses']],
            'product_sales_report' => ['/api/report/product_sales_report', 'client', ['totalRows', 'sales', 'catalog_options', 'customers', 'warehouses']],
            'ProfitAndLoss' => ['/api/report/profit_and_loss', 'client', ['data', 'warehouses', 'timeseries']],
            'Providers_Report' => ['/api/report/provider', 'supplier', ['report', 'totalRows', 'stats', 'chart']],
            'Provider_Report_detail' => ['/api/report/provider/{id}', 'supplier', ['report']],
            'Payments_Provider' => ['/api/report/provider_payments', 'supplier', ['payments', 'totalRows']],
            'Purchases_Provider' => ['/api/report/provider_purchases', 'supplier', ['totalRows', 'purchases']],
            'Returns_Provider' => ['/api/report/provider_returns', 'supplier', ['totalRows', 'returns_supplier']],
            'Report_Purchases' => ['/api/report/purchases', 'client', ['totalRows', 'purchases', 'summary', 'timeseries', 'payment_breakdown', 'suppliers', 'warehouses']],
            'Purchases_Warehouse' => ['/api/report/purchases_warehouse', 'client', ['totalRows', 'purchases']],
            'Quotations_Warehouse' => ['/api/report/quotations_warehouse', 'client', ['quotations', 'totalRows']],
            'report_transactions' => ['/api/report/report_transactions', 'client', ['totalRows', 'payments', 'sales', 'clients', 'payment_methods', 'suppliers', 'purchases', 'payment_summary']],
            'return_ratio_report' => ['/api/report/return_ratio_report', 'client', ['data', 'warehouses']],
            'Returns_Purchase_Warehouse' => ['/api/report/returns_purchase_warehouse', 'client', ['totalRows', 'returns_purchase']],
            'Returns_Sale_Warehouse' => ['/api/report/returns_sale_warehouse', 'client', ['totalRows', 'returns_sale']],
            'sale_products_details' => ['/api/report/sale_products_details', 'client', ['totalRows', 'sales', 'customers', 'warehouses', 'users']],
            'Report_Sales' => ['/api/report/sales', 'client', ['totalRows', 'sales', 'summary', 'timeseries', 'payment_breakdown', 'sellers', 'customers', 'warehouses']],
            'sales_by_brand_report' => ['/api/report/sales_by_brand_report', 'client', ['reports', 'totalRows', 'summary', 'top_groups', 'timeseries', 'currency']],
            'sales_by_category_report' => ['/api/report/sales_by_category_report', 'client', ['reports', 'totalRows', 'summary', 'top_groups', 'timeseries', 'currency']],
            'Sales_Warehouse' => ['/api/report/sales_warehouse', 'client', ['totalRows', 'sales']],
            'seller_report' => ['/api/report/seller_report', 'client', ['report', 'warehouses', 'paymentMethods', 'totalRows']],
            'stock_Report' => ['/api/report/stock', 'client', ['report', 'totalRows', 'summary', 'category_units', 'low_stock', 'warehouses']],
            'stockAdjustmentReport' => ['/api/report/stock_adjustment', 'client', ['data', 'warehouses']],
            'stockAging' => ['/api/report/stock_aging', 'client', ['report', 'totalRows']],
            'stockAgingFilters' => ['/api/report/stock_aging/filters', 'client', ['warehouses', 'brands', 'categories']],
            'stock_inventory_valuation' => ['/api/report/stock_inventory_valuation', 'client', ['reports', 'totalRows', 'warehouses']],
            'stockTransferReport' => ['/api/report/stock_transfer', 'client', ['data', 'warehouses']],
            'taxSummary' => ['/api/report/tax_summary', 'client', ['report', 'totalRows', 'totals', 'timeseries']],
            'report_top_customers' => ['/api/report/top_customers', 'client', ['customers', 'totalRows', 'stats', 'chart']],
            'report_top_products' => ['/api/report/top_products', 'client', ['products', 'totalRows', 'stats', 'chart']],
            'topSuppliersReport' => ['/api/report/top_suppliers', 'supplier', ['data', 'warehouses']],
            'users_Report' => ['/api/report/users', 'client', ['report', 'totalRows', 'summary', 'activity', 'top_users']],
            'Warehouse_Report' => ['/api/report/warehouse_report', 'client', ['data', 'warehouses']],
            'Warhouse_Count_Stock' => ['/api/report/warhouse_count_stock', 'client', ['stock_count', 'stock_value', 'warehouses', 'count_labels', 'count_items', 'count_qty', 'value_labels', 'value_price', 'value_cost', 'warehouse_names']],
            'warrantyGuaranteeReport' => ['/api/report/warranty_guarantee', 'client', ['totalRows', 'rows', 'summary', 'expiry_timeline', 'customers', 'warehouses', 'products']],
            'zeroSalesProducts' => ['/api/report/zero_sales_products', 'client', ['report', 'totalRows', 'summary', 'idle_buckets', 'by_category', 'brands', 'categories']],
        ];
    }

    #[DataProvider('jsonEndpoints')]
    public function test_report_endpoint_answers_with_its_json_shape(string $uri, string $kind, array $keys): void
    {
        $json = $this->getJson($this->url($uri, $kind))->assertOk()->json();

        $this->assertSame($keys, array_keys($json));
    }

    public function test_last_sales_is_a_list(): void
    {
        $json = $this->getJson($this->url('/api/report/get_last_sales', 'client'))->assertOk()->json();

        $this->assertTrue(array_is_list($json));
        $this->assertCount(1, $json);
    }

    public function test_quantity_alert_count_is_a_number(): void
    {
        $json = $this->getJson($this->url('/api/report/count_quantity_alert', 'client'))->assertOk()->json();

        $this->assertIsInt($json);
    }

    public function test_supplier_pdf_downloads(): void
    {
        $res = $this->get($this->url('/api/report/provider_pdf/{id}', 'supplier'))->assertOk();

        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
    }

    /**
     * Known bug, kept as is: pdf/report_client_pdf.blade.php uses $priceFormat
     * and formatPrice() without defining them (the other PDF views declare the
     * helper inline), so the customer PDF fails while rendering. The controller
     * code still runs up to the view. Update this test when the view is fixed.
     */
    public function test_customer_pdf_reaches_the_view(): void
    {
        $this->withoutExceptionHandling();
        $this->expectExceptionMessage('report_client_pdf.blade.php');

        $this->get($this->url('/api/report/client_pdf/{id}', 'client'));
    }
}
