<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 10: refusals inside the DB transaction reach the client (and roll everything back). */
class SalesTransactionResponseTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $this->signIn($this->owner());
    }

    private function saleWithReturn(): int
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();
        $this->postJson('/api/returns/sale', [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId, 'warehouse_id' => $this->b['warehouse'],
            'statut' => 'received', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($this->item, $this->b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ])->assertOk();

        return $saleId;
    }

    public function test_updating_a_sale_with_a_return_is_refused_cleanly(): void
    {
        $saleId = $this->saleWithReturn();
        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');

        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1) + ['id' => $detailId]], 349))
            ->assertStatus(422)->assertJsonValidationErrors('sale');
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'GrandTotal' => 698]);
    }

    public function test_delete_by_selection_stops_and_rolls_back_when_one_sale_has_a_return(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();
        $plain = $this->lastSaleId();
        $withReturn = $this->saleWithReturn();
        $stock = $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']);

        $this->postJson('/api/sales_delete_by_selection', ['selectedIds' => [$plain, $withReturn]])
            ->assertStatus(422)->assertJsonValidationErrors('sale');

        $this->assertDatabaseHas('sales', ['id' => $plain, 'deleted_at' => null]);
        $this->assertSame($stock, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_warehouse_restriction_on_edit_is_a_403(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();
        $saleId = $this->lastSaleId();
        $user = $this->userWith(['Sales_delete', 'Sales_view'], ['record_view' => 1]);
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $this->b['other']]);
        $this->signIn($user);

        $this->deleteJson("/api/sales/{$saleId}")->assertForbidden();
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'deleted_at' => null]);
    }
}
