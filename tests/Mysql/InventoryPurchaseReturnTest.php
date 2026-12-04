<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryPurchaseReturnTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    private int $supplier;

    private int $purchase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        $this->supplier = $this->supplier();

        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $this->purchase = $this->lastPurchaseId();
    }

    private function returnPayload(float $qty, array $extra = [], array $lineExtra = []): array
    {
        return $extra + [
            'date' => now()->toDateString(), 'purchase_id' => $this->purchase, 'supplier_id' => $this->supplier,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'completed', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => $qty * 150,
            'details' => [$lineExtra + $this->purchaseLine($this->item, $this->b['unit'], $qty)],
        ];
    }

    private function lastReturnId(): int
    {
        return (int) DB::table('purchase_returns')->max('id');
    }

    public function test_completed_return_takes_stock_out_and_writes_the_ledger(): void
    {
        $this->postJson('/api/returns/purchase', $this->returnPayload(4))->assertOk();

        $this->assertSame(6.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', [
            'document_type' => 'purchase_return', 'document_id' => $this->lastReturnId(), 'quantity' => -4,
        ]);
    }

    public function test_cannot_return_more_than_was_bought_minus_earlier_returns(): void
    {
        $this->postJson('/api/returns/purchase', $this->returnPayload(11))->assertStatus(422);

        $this->postJson('/api/returns/purchase', $this->returnPayload(6))->assertOk();
        $this->postJson('/api/returns/purchase', $this->returnPayload(5))->assertStatus(422);
        $this->postJson('/api/returns/purchase', $this->returnPayload(4))->assertOk();

        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_return_always_uses_the_purchase_warehouse(): void
    {
        $this->stockedVariant($this->b['other'], $this->b['unit'], 0); // unrelated
        DB::table('product_warehouse')->insert(['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'warehouse_id' => $this->b['other'], 'qte' => 20, 'manage_stock' => 1]);

        $this->postJson('/api/returns/purchase', $this->returnPayload(3, ['warehouse_id' => $this->b['other']]))->assertOk();

        $this->assertSame(7.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(20.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
        $this->assertSame($this->b['warehouse'], (int) DB::table('purchase_returns')->where('id', $this->lastReturnId())->value('warehouse_id'));
    }

    public function test_cannot_return_goods_that_are_no_longer_in_stock(): void
    {
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 2);

        $this->postJson('/api/returns/purchase', $this->returnPayload(3))->assertStatus(422);
        $this->assertSame(2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_return_quantity_must_be_positive(): void
    {
        $this->postJson('/api/returns/purchase', $this->returnPayload(1, [], ['quantity' => 0]))->assertStatus(422);
        $this->postJson('/api/returns/purchase', $this->returnPayload(1, [], ['quantity' => -2]))->assertStatus(422);
        $this->assertSame(0, DB::table('purchase_returns')->count());
    }

    public function test_lines_left_at_zero_by_the_return_form_are_ignored(): void
    {
        // The return form sends every purchase line, with 0 on the ones not returned.
        $payload = $this->returnPayload(2);
        $payload['details'][] = $this->purchaseLine($this->item, $this->b['unit'], 0);

        $this->postJson('/api/returns/purchase', $payload)->assertOk();

        $this->assertSame(1, DB::table('purchase_return_details')->where('purchase_return_id', $this->lastReturnId())->count());
        $this->assertSame(8.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        // ...but at least one line must have a quantity
        $this->postJson('/api/returns/purchase', $this->returnPayload(0))->assertStatus(422);
    }

    public function test_branch_user_cannot_return_a_purchase_of_another_branch(): void
    {
        $this->signIn($this->branchUser(['Purchase_Returns_add'], [$this->b['other']]));

        $this->postJson('/api/returns/purchase', $this->returnPayload(2, ['warehouse_id' => $this->b['other']]))->assertForbidden();
        $this->assertSame(10.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_editing_and_deleting_a_return_rebalances_stock(): void
    {
        $this->postJson('/api/returns/purchase', $this->returnPayload(4))->assertOk();
        $id = $this->lastReturnId();
        $detail = DB::table('purchase_return_details')->where('purchase_return_id', $id)->first();

        $edit = $this->returnPayload(6, [], ['id' => $detail->id, 'no_unit' => 1]);
        $this->putJson("/api/returns/purchase/{$id}", $edit)->assertOk();
        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        $tooMuch = $this->returnPayload(11, [], ['id' => $detail->id, 'no_unit' => 1]);
        $this->putJson("/api/returns/purchase/{$id}", $tooMuch)->assertStatus(422);
        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        $this->deleteJson("/api/returns/purchase/{$id}")->assertOk();
        $this->assertSame(10.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'purchase_return', 'document_id' => $id, 'quantity' => 6]);
    }
}
