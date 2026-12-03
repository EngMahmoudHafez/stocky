<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * Loyalty points through the real endpoints: every movement goes through
 * LoyaltyService (one ledger row per movement), and a sale → return →
 * delete return → delete sale chain never reverses anything twice.
 */
class WiringLoyaltyTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10, 349, ['points' => 5]);
        DB::table('settings')->update(['point_to_amount_rate' => 1]);
        DB::table('clients')->where('id', $this->b['client'])->update(['is_royalty_eligible' => 1, 'points' => 30]);
        $this->signIn($this->owner());
    }

    private function points(): float
    {
        return (float) DB::table('clients')->where('id', $this->b['client'])->value('points');
    }

    private function ledgerSum(): float
    {
        return (float) DB::table('loyalty_point_transactions')->where('client_id', $this->b['client'])->sum('points');
    }

    private function returnPayload(int $saleId, float $qty): array
    {
        return [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => $qty * 349,
            'details' => [$this->line($this->item, $this->b['unit'], $qty) + ['imei_number' => null, 'no_unit' => 1]],
        ];
    }

    public function test_pos_sale_spends_and_earns_through_the_ledger(): void
    {
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 678,
            [$this->cardPayment($this->b, 678)], ['used_points' => 20, 'discount_from_points' => 20]))->assertOk();
        $saleId = $this->lastSaleId();

        // 30 − 20 spent + 2 × 5 earned
        $this->assertEquals(20, $this->points());
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'used_points' => 20, 'earned_points' => 10, 'discount_from_points' => 20]);
        $this->assertDatabaseHas('loyalty_point_transactions', ['reference_id' => $saleId, 'type' => 'redeem', 'points' => -20]);
        $this->assertDatabaseHas('loyalty_point_transactions', ['reference_id' => $saleId, 'type' => 'earn', 'points' => 10]);
        $this->assertEquals($this->points() - 30, $this->ledgerSum());
    }

    public function test_sale_return_delete_return_delete_sale_puts_points_back_exactly_once(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 688,
            ['used_points' => 10, 'discount_from_points' => 10]))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(30, $this->points()); // −10 + 10

        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $this->assertEquals(25, $this->points());
        $this->assertDatabaseHas('sale_returns', ['id' => $returnId, 'points_reversed' => 5]);
        $this->assertDatabaseHas('loyalty_point_transactions', ['reference_type' => \App\Models\SaleReturn::class, 'reference_id' => $returnId, 'points' => -5]);

        // Editing the return to both pieces takes the other 5 (never more than earned).
        $detailId = (int) DB::table('sale_return_details')->where('sale_return_id', $returnId)->value('id');
        $edit = $this->returnPayload($saleId, 2);
        $edit['details'][0]['id'] = $detailId;
        $this->putJson("/api/returns/sale/{$returnId}", $edit)->assertOk();
        $this->assertEquals(20, $this->points());
        $this->assertDatabaseHas('sale_returns', ['id' => $returnId, 'points_reversed' => 10]);

        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertEquals(30, $this->points());

        $this->deleteJson("/api/sales/{$saleId}")->assertOk();
        // Spent 10 given back, earned 10 taken back: where the customer started.
        $this->assertEquals(30, $this->points());
        $this->assertEquals(0, $this->ledgerSum());
    }

    public function test_bulk_deletes_reverse_through_the_ledger(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $this->assertEquals(35, $this->points());

        $this->postJson('/api/returns/sale/delete/by_selection', ['selectedIds' => [$returnId]])->assertOk();
        $this->assertEquals(40, $this->points());
        $this->postJson('/api/sales_delete_by_selection', ['selectedIds' => [$saleId]])->assertOk();
        $this->assertEquals(30, $this->points());
        $this->assertEquals(0, $this->ledgerSum());
    }

    public function test_editing_a_sale_re_applies_points_once(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 678,
            ['used_points' => 20, 'discount_from_points' => 20]))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(20, $this->points()); // 30 − 20 + 10
        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');

        // 1 piece, 25 points: the 20 it already spent count as available again.
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1) + ['id' => $detailId]], 324,
            ['used_points' => 25, 'discount_from_points' => 25]))->assertOk();

        $this->assertEquals(10, $this->points()); // 30 − 25 + 5
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'used_points' => 25, 'earned_points' => 5]);
        $this->assertEquals(-20, $this->ledgerSum());
    }

    public function test_a_return_after_an_edit_revokes_only_what_the_sale_earns_now(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(40, $this->points());

        // Product no longer gives points; the edit re-applies 0 earned.
        DB::table('products')->where('id', $this->item['product'])->update(['points' => 0]);
        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2) + ['id' => $detailId]], 698))->assertOk();
        $this->assertEquals(30, $this->points());

        DB::table('products')->where('id', $this->item['product'])->update(['points' => 5]);
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1))->assertOk();
        $this->assertEquals(30, $this->points());
    }
}
