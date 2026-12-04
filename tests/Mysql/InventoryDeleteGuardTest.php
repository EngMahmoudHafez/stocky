<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryDeleteGuardTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->signIn($this->owner());
    }

    private function openTransfer(int $from, int $to, array $item): void
    {
        $id = DB::table('transfers')->insertGetId([
            'user_id' => auth()->id(), 'Ref' => 'TR_'.uniqid(), 'date' => now()->toDateString(),
            'from_warehouse_id' => $from, 'to_warehouse_id' => $to, 'items' => 1, 'statut' => 'pending',
            'approval_status' => 'pending', 'receipt_status' => 'in_transit', 'GrandTotal' => 0,
        ]);
        DB::table('transfer_details')->insert([
            'transfer_id' => $id, 'product_id' => $item['product'], 'product_variant_id' => $item['variant'],
            'purchase_unit_id' => $this->b['unit'], 'quantity' => 1, 'cost' => 0, 'total' => 0,
        ]);
    }

    public function test_product_with_stock_cannot_be_deleted(): void
    {
        $this->deleteJson("/api/products/{$this->item['product']}")->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->postJson('/api/products/delete/by_selection', ['selectedIds' => [$this->item['product']]])->assertStatus(422);

        $this->assertNull(DB::table('products')->where('id', $this->item['product'])->value('deleted_at'));
        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_product_on_an_open_transfer_cannot_be_deleted_but_an_empty_one_can(): void
    {
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 0);
        $this->openTransfer($this->b['warehouse'], $this->b['other'], $this->item);

        $this->deleteJson("/api/products/{$this->item['product']}")->assertStatus(422);

        DB::table('transfers')->update(['receipt_status' => 'received', 'statut' => 'completed']);
        $this->deleteJson("/api/products/{$this->item['product']}")->assertOk();
        $this->assertNotNull(DB::table('products')->where('id', $this->item['product'])->value('deleted_at'));
    }

    public function test_warehouse_with_stock_or_open_transfer_cannot_be_deleted(): void
    {
        $this->deleteJson("/api/warehouses/{$this->b['warehouse']}")->assertStatus(422)->assertJsonValidationErrors('warehouse');
        $this->postJson('/api/warehouses/delete/by_selection', ['selectedIds' => [$this->b['warehouse']]])->assertStatus(422);
        $this->assertNull(DB::table('warehouses')->where('id', $this->b['warehouse'])->value('deleted_at'));

        $this->openTransfer($this->b['warehouse'], $this->b['other'], $this->item);
        $this->deleteJson("/api/warehouses/{$this->b['other']}")->assertStatus(422);

        DB::table('transfers')->update(['deleted_at' => now()]);
        $this->deleteJson("/api/warehouses/{$this->b['other']}")->assertOk();
        $this->assertNotNull(DB::table('warehouses')->where('id', $this->b['other'])->value('deleted_at'));
    }

    public function test_removing_a_stocked_variant_in_product_edit_is_refused(): void
    {
        $keep = DB::table('product_variants')->insertGetId([
            'product_id' => $this->item['product'], 'name' => 'أبيض / L', 'code' => uniqid('V'), 'cost' => 150, 'price' => 349, 'color' => 'أبيض', 'size' => 'L',
        ]);
        $code = DB::table('products')->where('id', $this->item['product'])->value('code');
        $payload = [
            'code' => $code, 'name' => 'تيشيرت قطن', 'category_id' => $this->b['category'], 'tax_method' => '1',
            'discount_method' => '1', 'type' => 'is_variant', 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'],
            'unit_purchase_id' => $this->b['unit'], 'Type_barcode' => 'CODE128', 'TaxNet' => 0, 'stock_alert' => 0,
            'variants' => [[
                'id' => $keep, 'product_id' => $this->item['product'], 'text' => 'أبيض / L', 'code' => DB::table('product_variants')->where('id', $keep)->value('code'),
                'cost' => 150, 'price' => 349, 'color' => 'أبيض', 'size' => 'L',
            ]],
        ];

        $this->putJson("/api/products/{$this->item['product']}", $payload)->assertStatus(422);
        $this->assertNull(DB::table('product_variants')->where('id', $this->item['variant'])->value('deleted_at'));
        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 0);
        $this->putJson("/api/products/{$this->item['product']}", $payload)->assertOk();
        $this->assertNotNull(DB::table('product_variants')->where('id', $this->item['variant'])->value('deleted_at'));
    }
}
