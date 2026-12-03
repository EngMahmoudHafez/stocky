<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 1: every sale / POS / return stock change goes through StockService. */
class SalesStockTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 2);
        $this->signIn($this->owner());
    }

    private function stock(): float
    {
        return $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']);
    }

    public function test_pos_refuses_to_sell_more_than_in_stock(): void
    {
        $payload = $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 3)], 1047, [$this->cardPayment($this->b, 1047)]);

        $this->postJson('/api/pos/create_pos', $payload)->assertStatus(422)->assertJsonValidationErrors('stock');

        $this->assertSame(2.0, $this->stock());
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_sale_deducts_through_the_ledger(): void
    {
        $payload = $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698, [$this->cardPayment($this->b, 698)]);

        $this->postJson('/api/pos/create_pos', $payload)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(0.0, $this->stock());
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'sale', 'document_id' => $this->lastSaleId(), 'quantity' => -2]);
    }

    public function test_sale_store_refuses_to_oversell_and_respects_allow_overselling(): void
    {
        $payload = $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 3)], 1047);
        $this->postJson('/api/sales', $payload)->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->assertSame(2.0, $this->stock());

        DB::table('pos_settings')->update(['allow_overselling' => 1]);
        $this->postJson('/api/sales', $payload)->assertOk();
        $this->assertSame(-1.0, $this->stock());
    }

    public function test_pack_lines_deduct_base_units(): void
    {
        DB::table('pos_settings')->update(['allow_overselling' => 0]);
        $line = $this->line($this->item, $this->b['unit'], 1, 600, ['pack_multiplier' => 3]);
        $this->postJson('/api/sales', $this->salePayload($this->b, [$line], 600))->assertStatus(422);

        $line['pack_multiplier'] = 2;
        $this->postJson('/api/sales', $this->salePayload($this->b, [$line], 600))->assertOk();
        $this->assertSame(0.0, $this->stock());
    }

    public function test_sale_update_and_destroy_move_stock_both_ways(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();
        $saleId = $this->lastSaleId();
        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');
        $this->assertSame(1.0, $this->stock());

        $line = $this->line($this->item, $this->b['unit'], 2) + ['id' => $detailId];
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$line], 698))->assertOk();
        $this->assertSame(0.0, $this->stock());

        $line['quantity'] = 3;
        $line['subtotal'] = 1047;
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$line], 1047))->assertStatus(422);
        $this->assertSame(0.0, $this->stock());

        $this->deleteJson("/api/sales/{$saleId}")->assertOk();
        $this->assertSame(2.0, $this->stock());
        $this->assertSame(4, DB::table('stock_movements')->where('document_type', 'sale')->where('document_id', $saleId)->count());
    }

    public function test_delete_by_selection_restores_stock_even_without_a_sale_unit(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();
        DB::table('sale_details')->where('sale_id', $saleId)->update(['sale_unit_id' => null]);

        $this->postJson('/api/sales_delete_by_selection', ['selectedIds' => [$saleId]])->assertOk();

        $this->assertSame(2.0, $this->stock());
        $this->assertSoftDeleted('sales', ['id' => $saleId]);
    }

    public function test_sale_return_store_update_and_destroy_move_stock(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertSame(0.0, $this->stock());

        $return = [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($this->item, $this->b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ];
        $this->postJson('/api/returns/sale', $return)->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $this->assertSame(1.0, $this->stock());
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'sale_return', 'document_id' => $returnId, 'quantity' => 1]);

        $detailId = (int) DB::table('sale_return_details')->where('sale_return_id', $returnId)->value('id');
        $return['details'][0] = ['id' => $detailId, 'quantity' => 2, 'subtotal' => 698] + $return['details'][0];
        $return['GrandTotal'] = 698;
        $this->putJson("/api/returns/sale/{$returnId}", $return)->assertOk();
        $this->assertSame(2.0, $this->stock());

        // The returned pieces were sold again: undoing the return may go negative.
        DB::table('product_warehouse')->where('product_variant_id', $this->item['variant'])->update(['qte' => 0]);
        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertSame(-2.0, $this->stock());
    }
}
