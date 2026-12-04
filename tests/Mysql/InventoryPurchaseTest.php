<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryPurchaseTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->supplier = $this->supplier();
    }

    public function test_received_purchase_adds_base_units_and_writes_the_ledger(): void
    {
        $this->signIn($this->owner());
        $box = $this->boxUnit($this->b['unit'], 12);

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $box, 2, 1800),
        ]))->assertOk();

        $this->assertSame(29.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $this->item['variant'], 'quantity' => 24, 'quantity_after' => 29,
            'document_type' => 'purchase', 'document_id' => $this->lastPurchaseId(),
        ]);
    }

    public function test_purchase_into_a_warehouse_without_a_stock_row_creates_it(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['other'], [
            $this->purchaseLine($this->item, $this->b['unit'], 7),
        ]))->assertOk();

        $this->assertSame(7.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_editing_a_purchase_below_what_was_already_sold_is_refused(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $id = $this->lastPurchaseId();
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 6); // 9 sold since

        $detailId = (int) DB::table('purchase_details')->where('purchase_id', $id)->value('id');
        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['warehouse'],
            $this->storedPurchaseLines($id, [$detailId => ['quantity' => 2, 'subtotal' => 300]])
        ))->assertStatus(422);

        $this->assertSame(6.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(10.0, (float) DB::table('purchase_details')->where('id', $detailId)->value('quantity'));
    }

    public function test_editing_a_purchase_applies_only_the_difference(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $id = $this->lastPurchaseId();
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 6);

        $detailId = (int) DB::table('purchase_details')->where('purchase_id', $id)->value('id');
        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['warehouse'],
            $this->storedPurchaseLines($id, [$detailId => ['quantity' => 12, 'subtotal' => 1800]])
        ))->assertOk();

        $this->assertSame(8.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'purchase', 'document_id' => $id, 'quantity' => 2]);
    }

    public function test_moving_a_purchase_to_another_warehouse_moves_its_stock(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 4),
        ]))->assertOk();
        $id = $this->lastPurchaseId();

        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['other'], $this->storedPurchaseLines($id)))
            ->assertOk();

        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_deleting_a_purchase_whose_goods_were_sold_is_refused(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $id = $this->lastPurchaseId();
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 3);

        $this->deleteJson("/api/purchases/{$id}")->assertStatus(422);
        $this->postJson('/api/purchases_delete_by_selection', ['selectedIds' => [$id]])->assertStatus(422);

        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertNull(DB::table('purchases')->where('id', $id)->value('deleted_at'));
    }

    public function test_deleting_a_received_purchase_removes_its_stock(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $id = $this->lastPurchaseId();

        $this->deleteJson("/api/purchases/{$id}")->assertOk();

        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'purchase', 'document_id' => $id, 'quantity' => -10]);
    }

    public function test_editing_a_purchase_that_has_a_return_is_refused_not_silently_ignored(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 10),
        ]))->assertOk();
        $id = $this->lastPurchaseId();
        DB::table('purchase_returns')->insert([
            'user_id' => auth()->id(), 'Ref' => 'RT1', 'date' => now()->toDateString(), 'purchase_id' => $id,
            'provider_id' => $this->supplier, 'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0,
            'statut' => 'completed', 'payment_statut' => 'unpaid',
        ]);

        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['warehouse'], $this->storedPurchaseLines($id)))
            ->assertStatus(422);
        $this->deleteJson("/api/purchases/{$id}")->assertStatus(422);
    }

    public function test_branch_user_cannot_buy_into_another_branch(): void
    {
        $this->signIn($this->branchUser(['Purchases_add', 'Purchases_edit'], [$this->b['warehouse']]));

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['other'], [
            $this->purchaseLine($this->item, $this->b['unit'], 3),
        ]))->assertForbidden();
        $this->assertSame(0, DB::table('purchases')->count());

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 3),
        ]))->assertOk();
        $id = $this->lastPurchaseId();

        // update used to write $request->warehouse_id without any check
        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['other'], $this->storedPurchaseLines($id)))
            ->assertForbidden();
        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
        $this->assertSame(8.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_purchase_lines_need_a_positive_quantity_and_a_non_negative_cost(): void
    {
        $this->signIn($this->owner());

        foreach ([[0, 150], [-3, 150], ['abc', 150], [2, -1]] as [$qty, $cost]) {
            $line = $this->purchaseLine($this->item, $this->b['unit'], 1, 150, ['quantity' => $qty, 'Unit_cost' => $cost]);
            $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [$line]))
                ->assertStatus(422);
        }

        $this->assertSame(0, DB::table('purchases')->count());
        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }
}
