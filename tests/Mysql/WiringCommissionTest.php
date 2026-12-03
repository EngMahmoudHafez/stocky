<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Commissions follow every endpoint that changes a sale: POS, edit, delete, returns and payments. */
class WiringCommissionTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20, 300);
        $user = $this->signIn($this->owner());
        // The cashier is the agent (POS sales carry no sales_agent_id).
        DB::table('sales_agents')->insert(['name' => 'مندوب', 'user_id' => $user->id, 'is_active' => 1]);
    }

    private function rule(string $source = 'sale_total'): void
    {
        $program = DB::table('commission_programs')->insertGetId(['name' => 'برنامج', 'is_active' => 1]);
        DB::table('commission_rules')->insert(['commission_program_id' => $program, 'name' => '10%',
            'type' => 'percentage', 'source' => $source, 'value' => 10, 'is_active' => 1]);
    }

    private function commission(int $saleId): float
    {
        return round((float) DB::table('sale_commissions')->where('sale_id', $saleId)->whereNull('deleted_at')->sum('commission_amount'), 2);
    }

    private function returnPayload(int $saleId, float $qty): array
    {
        return [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => $qty * 300,
            'details' => [$this->line($this->item, $this->b['unit'], $qty, 300) + ['imei_number' => null, 'no_unit' => 1]],
        ];
    }

    public function test_a_pos_sale_earns_commission_and_its_returns_reduce_it(): void
    {
        $this->rule();
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 2, 300)], 600,
            [$this->cardPayment($this->b, 600)]))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(60, $this->commission($saleId));

        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $this->assertEquals(30, $this->commission($saleId));

        $detailId = (int) DB::table('sale_return_details')->where('sale_return_id', $returnId)->value('id');
        $edit = $this->returnPayload($saleId, 2);
        $edit['details'][0]['id'] = $detailId;
        $this->putJson("/api/returns/sale/{$returnId}", $edit)->assertOk();
        $this->assertEquals(0, $this->commission($saleId));

        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertEquals(60, $this->commission($saleId));
    }

    public function test_sale_edit_delete_and_bulk_delete_recalculate(): void
    {
        $this->rule();
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2, 300)], 600))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(60, $this->commission($saleId));

        // Back to pending: nothing is earned on it any more.
        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2, 300) + ['id' => $detailId]], 600,
            ['statut' => 'pending']))->assertOk();
        $this->assertEquals(0, $this->commission($saleId));

        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300)], 300))->assertOk();
        $other = $this->lastSaleId();
        $this->assertEquals(30, $this->commission($other));
        $this->deleteJson("/api/sales/{$other}")->assertOk();
        $this->assertEquals(0, $this->commission($other));

        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300)], 300))->assertOk();
        $third = $this->lastSaleId();
        $this->postJson('/api/sales_delete_by_selection', ['selectedIds' => [$third]])->assertOk();
        $this->assertEquals(0, $this->commission($third));
    }

    public function test_paid_amount_rules_follow_payment_create_edit_and_delete(): void
    {
        $this->rule('paid_amount');
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2, 300)], 600))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertEquals(0, $this->commission($saleId));

        $account = $this->bankAccount(1000);
        $this->postJson('/api/payment_sale', [
            'sale_id' => $saleId, 'date' => now()->toDateString(), 'montant' => 300, 'change' => 0,
            'payment_method_id' => $this->b['card'], 'account_id' => $account, 'notes' => '',
        ])->assertOk();
        $this->assertEquals(30, $this->commission($saleId));
        $paymentId = (int) DB::table('payment_sales')->where('sale_id', $saleId)->value('id');

        $this->putJson("/api/payment_sale/{$paymentId}", [
            'date' => now()->toDateString(), 'montant' => 600, 'change' => 0,
            'payment_method_id' => $this->b['card'], 'account_id' => $account, 'notes' => '',
        ])->assertOk();
        $this->assertEquals(60, $this->commission($saleId));

        $this->deleteJson("/api/payment_sale/{$paymentId}")->assertOk();
        $this->assertEquals(0, $this->commission($saleId));
    }
}
