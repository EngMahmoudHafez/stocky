<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryPurchaseCostTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5); // 5 pieces at cost 150
        $this->supplier = $this->supplier();
        $this->signIn($this->owner());
    }

    private function variantCost(): float
    {
        return (float) DB::table('product_variants')->where('id', $this->item['variant'])->value('cost');
    }

    public function test_receipt_updates_the_moving_average_with_shipping_and_discount(): void
    {
        // 5 pieces for 1050, order discount 50, shipping 100 -> landed 1100 = 220 a piece
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 5, 210),
        ], ['discount' => 50, 'shipping' => 100, 'GrandTotal' => 1100]))->assertOk();

        $this->assertEqualsWithDelta(185.0, $this->variantCost(), 0.001); // (5*150 + 5*220) / 10
    }

    public function test_cost_is_per_base_unit_and_pending_purchases_do_not_count(): void
    {
        $box = $this->boxUnit($this->b['unit'], 12);

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $box, 1, 2400),
        ], ['statut' => 'pending']))->assertOk();
        $this->assertEqualsWithDelta(150.0, $this->variantCost(), 0.001);

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $box, 1, 2400),
        ]))->assertOk();
        $this->assertEqualsWithDelta((5 * 150 + 12 * 200) / 17, $this->variantCost(), 0.001);
    }

    public function test_deleting_the_purchase_takes_its_cost_back_out(): void
    {
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 5, 250),
        ]))->assertOk();
        $this->assertEqualsWithDelta(200.0, $this->variantCost(), 0.001);

        $this->deleteJson('/api/purchases/'.$this->lastPurchaseId())->assertOk();
        $this->assertEqualsWithDelta(150.0, $this->variantCost(), 0.001);
    }

    public function test_editing_the_purchase_re_averages_from_the_edited_lines(): void
    {
        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($this->item, $this->b['unit'], 5, 250),
        ]))->assertOk();
        $id = $this->lastPurchaseId();
        $detail = (int) DB::table('purchase_details')->where('purchase_id', $id)->value('id');

        $this->putJson("/api/purchases/{$id}", $this->purchasePayload($this->supplier, $this->b['warehouse'],
            $this->storedPurchaseLines($id, [$detail => ['quantity' => 10, 'subtotal' => 2500]])
        ))->assertOk();

        $this->assertEqualsWithDelta((5 * 150 + 10 * 250) / 15, $this->variantCost(), 0.001);
    }

    public function test_single_product_cost_is_updated_too(): void
    {
        $single = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 0); // cost 20, nothing on hand

        $this->postJson('/api/purchases', $this->purchasePayload($this->supplier, $this->b['warehouse'], [
            $this->purchaseLine($single, $this->b['unit'], 10, 26),
        ]))->assertOk();

        $this->assertEqualsWithDelta(26.0, (float) DB::table('products')->where('id', $single['product'])->value('cost'), 0.001);
    }
}
