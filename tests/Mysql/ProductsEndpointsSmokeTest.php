<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Smoke coverage for the ProductsController actions that had no test:
 * product detail / picker lookups, stock alerts, barcode page and direct
 * label printing, opening-stock meta, count-stock download and the single,
 * service and update-only product importers. Each must keep its status and
 * top-level JSON keys, so moving the code is protected.
 */
class ProductsEndpointsSmokeTest extends FinanceTestCase
{
    use InventoryHelpers;

    private const DETAIL_KEYS = ['id', 'type', 'code', 'gtin', 'points', 'Type_barcode', 'name', 'note', 'category', 'categories', 'sub_category', 'subcategories', 'brand', 'size_guide', 'price', 'wholesale_price', 'min_price', 'cost', 'stock_alert', 'weight', 'taxe', 'tax_method', 'discount', 'warranty_period', 'warranty_unit', 'warranty_terms', 'has_guarantee', 'guarantee_period', 'guarantee_unit', 'is_batch_tracked', 'type_name', 'unit', 'is_variant'];

    private const DETAIL_TAIL = ['CountQTY_variants', 'CountQTY', 'image', 'images', 'packs', 'axes', 'specs', 'price_range', 'stock_matrix', 'price_levels'];

    private const LINE_KEYS = ['id', 'image', 'product_type', 'Type_barcode', 'unit_id', 'unit', 'purchase_unit_id', 'unitPurchase', 'sale_unit_id', 'unitSale', 'tax_method', 'tax_percent', 'discount_method', 'discount', 'is_imei', 'not_selling', 'hide_from_online_store', 'is_batch_tracked', 'code', 'name', 'Unit_cost', 'fix_cost', 'Unit_price', 'fix_price', 'DiscountNet', 'Total_cost', 'Total_price', 'Net_cost', 'Net_price', 'tax_price', 'tax_cost', 'Unit_price_wholesale', 'wholesale_Net_price', 'tier_prices', 'min_price', 'qte', 'qte_sale', 'warehouse_location', 'packs'];

    private array $b;

    private array $variant;

    private array $single;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->variant = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 50);
        $this->single = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['stock_alert' => 10]);
        $this->signIn($this->owner());
    }

    private function keys(string $url): array
    {
        return array_keys($this->getJson($url)->assertOk()->json());
    }

    public function test_product_detail_keeps_its_shape(): void
    {
        $this->assertSame([...self::DETAIL_KEYS, 'products_variants_data', ...self::DETAIL_TAIL], $this->keys("/api/get_product_detail/{$this->variant['product']}"));
        $this->assertSame([...self::DETAIL_KEYS, ...self::DETAIL_TAIL], $this->keys("/api/get_product_detail_api/{$this->single['product']}"));
    }

    public function test_product_line_data_keeps_its_shape(): void
    {
        $this->assertSame(self::LINE_KEYS, $this->keys("/api/show_product_data/{$this->variant['product']}/{$this->variant['variant']}"));
        $this->assertSame(self::LINE_KEYS, $this->keys("/api/show_product_data/{$this->single['product']}/null/{$this->b['warehouse']}"));
    }

    public function test_stock_alerts_list_and_materials(): void
    {
        $this->assertSame(['products', 'warehouses', 'stats'], $this->keys('/api/get_products_stock_alerts?page=1&limit=10&warehouse='));
        $this->assertTrue(array_is_list($this->getJson('/api/get_products_materiels')->assertOk()->json()));
    }

    public function test_barcode_page_and_direct_label_printing_when_disabled(): void
    {
        $this->assertSame(['warehouses', 'barcode_label_settings', 'label_printer_enabled'], $this->keys('/api/barcode_create_page'));

        $this->postJson('/api/print_labels_direct', ['labels' => [['barcode' => 'X1', 'name' => 'n', 'qte' => 1]], 'design' => ['w' => 1]])
            ->assertStatus(422)
            ->assertExactJson(['success' => false, 'configured' => false, 'message' => 'Direct label printing is not enabled.']);
    }

    public function test_opening_stock_meta_and_count_stock_download(): void
    {
        $this->assertSame(['warehouses'], $this->keys('/api/opening-stock/import/meta'));

        $this->postJson('/api/store_count_stock', ['date' => now()->toDateString(), 'warehouse_id' => $this->b['warehouse']])->assertOk();
        $count = (int) DB::table('count_stock')->max('id');
        $res = $this->get("/api/count_stock/{$count}/download")->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $res->headers->get('Content-Type'));
    }

    private function xlsx(array $headings, array $rows): UploadedFile
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([$headings, ...$rows], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($sheet->getParent()))->save($path);

        return new UploadedFile($path, 'products.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_single_products_import(): void
    {
        $file = $this->xlsx(
            ['name', 'code', 'category', 'brand', 'unit', 'cost', 'price', 'wholesale_price', 'min_price', 'stock_alert', 'note'],
            [['شراب صوف', 'IMP-S1', 'تيشيرتات', '', 'قطعة', 10, 25, 20, 18, 2, 'x']],
        );

        $this->post('/api/products/import/single', ['products' => $file], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['status' => true]);
        $this->assertSame(25.0, (float) DB::table('products')->where('code', 'IMP-S1')->value('price'));
    }

    public function test_service_products_import(): void
    {
        $file = $this->xlsx(
            ['name', 'code', 'category', 'brand', 'unit', 'price', 'wholesale_price', 'min_price', 'note'],
            [['تقصير بنطلون', 'IMP-SV1', 'تيشيرتات', '', 'قطعة', 30, 0, 0, '']],
        );

        $this->post('/api/products/import/service', ['products' => $file], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['status' => true]);
        $this->assertSame('is_service', DB::table('products')->where('code', 'IMP-SV1')->value('type'));
    }

    public function test_update_only_import(): void
    {
        $code = DB::table('products')->where('id', $this->single['product'])->value('code');
        $path = tempnam(sys_get_temp_dir(), 'upd').'.csv';
        file_put_contents($path, "code,cost,retail_price\n{$code},11,33\nMISSING-CODE,1,2\n");
        $file = new UploadedFile($path, 'update.csv', 'text/csv', null, true);

        $this->post('/api/products/import/update-only', ['products' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson(['status' => true, 'message' => 'Successfully updated 1 product(s). 1 product code(s) not found: MISSING-CODE', 'updated' => 1, 'not_found' => 1, 'errors' => 0]);
        $this->assertSame(33.0, (float) DB::table('products')->where('id', $this->single['product'])->value('price'));
    }
}
