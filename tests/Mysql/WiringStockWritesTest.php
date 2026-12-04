<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Stock written outside the sale/purchase screens also goes through StockService (locked row + stock_movements). */
class WiringStockWritesTest extends MysqlTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
    }

    private function productPayload(array $extra = []): array
    {
        return $extra + [
            'name' => 'بنطلون جينز', 'code' => uniqid('J'), 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_single', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'cost' => 200, 'price' => 450, 'stock_alert' => 0, 'is_variant' => 'false', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false',
            'warehouses' => json_encode([$this->b['warehouse'] => ['qte' => 7], $this->b['other'] => ['qte' => 0]]),
        ];
    }

    public function test_opening_stock_on_product_create_is_a_recorded_movement(): void
    {
        $this->postJson('/api/products', $this->productPayload())->assertOk();
        $productId = (int) DB::table('products')->max('id');

        $this->assertSame(7.0, $this->stockOf($productId, null, $this->b['warehouse']));
        $this->assertSame(0.0, $this->stockOf($productId, null, $this->b['other']));
        $this->assertDatabaseHas('stock_movements', ['product_id' => $productId, 'warehouse_id' => $this->b['warehouse'],
            'document_type' => 'opening_stock', 'document_id' => $productId, 'quantity' => 7, 'quantity_after' => 7]);
        $this->assertSame(1, DB::table('stock_movements')->where('product_id', $productId)->count());
    }

    public function test_set_balance_moves_the_difference_and_logs_it(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $stock = app(\App\Services\StockService::class);

        DB::transaction(fn () => $stock->setBalance($this->b['warehouse'], $item['product'], $item['variant'], 4, 'woocommerce_sync', 99));
        DB::transaction(fn () => $stock->setBalance($this->b['warehouse'], $item['product'], $item['variant'], 4, 'woocommerce_sync', 99));

        $this->assertSame(4.0, $this->stockOf($item['product'], $item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['product_id' => $item['product'], 'document_type' => 'woocommerce_sync', 'quantity' => -6, 'quantity_after' => 4]);
        $this->assertSame(1, DB::table('stock_movements')->where('product_id', $item['product'])->count()); // nothing to move the 2nd time
    }

    public function test_batch_corrections_and_write_offs_are_recorded_movements(): void
    {
        $this->signIn($this->owner(['manage_batches', 'writeoff_batches']));
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $batch = DB::table('product_batches')->insertGetId(['product_id' => $item['product'], 'product_variant_id' => $item['variant'],
            'warehouse_id' => $this->b['warehouse'], 'batch_no' => 'B-1', 'qty' => 10, 'status' => 'active']);

        $this->putJson("/api/product_batches/{$batch}", ['batch_no' => 'B-1', 'qty' => 8])->assertOk();
        $this->assertSame(8.0, $this->stockOf($item['product'], $item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'product_batch', 'document_id' => $batch, 'quantity' => -2, 'quantity_after' => 8]);

        $this->deleteJson("/api/product_batches/{$batch}")->assertOk();
        $this->assertSame(0.0, $this->stockOf($item['product'], $item['variant'], $this->b['warehouse']));
        $this->assertSame(2, DB::table('stock_movements')->where('document_type', 'product_batch')->count());
    }

    public function test_service_job_parts_move_through_the_stock_ledger(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 1);
        $move = new \ReflectionMethod(\App\Http\Controllers\ServiceJobController::class, 'applyStockDelta');
        $controller = app(\App\Http\Controllers\ServiceJobController::class);

        $move->invoke($controller, $this->b['warehouse'], $item['product'], $item['variant'], -3.0, 55);

        $this->assertSame(-2.0, $this->stockOf($item['product'], $item['variant'], $this->b['warehouse'])); // allowed, as before
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'service_job', 'document_id' => 55, 'quantity' => -3, 'quantity_after' => -2]);
    }

    public function test_shopify_stock_pull_is_a_recorded_movement(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $store = new \App\Models\ShopifyStore(['shop_domain' => 'eleraky-test.myshopify.com', 'access_token' => 'x', 'api_version' => '2024-01']);
        $link = new \App\Models\ShopifyLink(['entity_type' => 'variant', 'local_id' => $item['variant']]);
        $link->entity_type = 'variant';
        $link->local_id = $item['variant'];

        app('auth')->forgetGuards(); // a sync job runs with no signed-in user
        (new \App\Services\Shopify\SyncService($store))->writeLocalStock($link, $this->b['warehouse'], 13);

        $this->assertSame(13.0, $this->stockOf($item['product'], $item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['product_variant_id' => $item['variant'], 'document_type' => 'shopify_sync', 'quantity' => 3, 'quantity_after' => 13, 'user_id' => null]);
    }
}
