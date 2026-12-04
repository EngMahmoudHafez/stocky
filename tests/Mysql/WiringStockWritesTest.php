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
}
