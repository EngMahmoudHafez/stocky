<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\Sale;
use App\Services\CommissionService;
use Illuminate\Support\Facades\DB;

/** Commissions follow the sale: net of VAT/shipping, recalculated on edits and payments, clawed back on returns/deletes. */
class FinanceCommissionTest extends FinanceTestCase
{
    private array $b;

    private array $item;

    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 50);
        $this->owner();
        $this->agent = DB::table('sales_agents')->insertGetId(['name' => 'مندوب', 'is_active' => 1]);
    }

    private function rule(string $source = 'sale_total'): int
    {
        $program = DB::table('commission_programs')->insertGetId(['name' => 'برنامج', 'is_active' => 1]);

        return DB::table('commission_rules')->insertGetId(['commission_program_id' => $program, 'name' => '10%',
            'type' => 'percentage', 'source' => $source, 'value' => 10, 'is_active' => 1]);
    }

    /** 1000 net + 140 VAT + 50 shipping. */
    private function agentSale(array $attrs = []): Sale
    {
        $id = $this->sale($this->b, [[$this->item['product'], $this->item['variant'], 2, 500]],
            $attrs + ['TaxNet' => 140, 'shipping' => 50, 'sales_agent_id' => $this->agent]);

        return Sale::findOrFail($id);
    }

    private function commissions(int $saleId)
    {
        return DB::table('sale_commissions')->where('sale_id', $saleId)->whereNull('deleted_at')->orderBy('id')->get();
    }

    private function service(): CommissionService
    {
        return app(CommissionService::class);
    }

    public function test_the_base_excludes_vat_and_shipping(): void
    {
        $this->rule();
        $sale = $this->agentSale();

        $this->service()->calculateForSale($sale);

        $rows = $this->commissions($sale->id);
        $this->assertCount(1, $rows);
        $this->assertEquals(1000, $rows[0]->base_amount);
        $this->assertEquals(100, $rows[0]->commission_amount);
    }

    public function test_an_edited_sale_updates_its_pending_commission(): void
    {
        $this->rule();
        $sale = $this->agentSale();
        $this->service()->calculateForSale($sale);

        DB::table('sales')->where('id', $sale->id)->update(['GrandTotal' => 2190]); // net 2000
        $this->service()->recalculate($sale->fresh());

        $rows = $this->commissions($sale->id);
        $this->assertCount(1, $rows);
        $this->assertEquals(200, $rows[0]->commission_amount);
    }

    public function test_a_paid_amount_rule_follows_later_payments(): void
    {
        $this->rule('paid_amount');
        $sale = $this->agentSale(['paid_amount' => 595]); // half of 1190 → net basis 500
        $this->service()->calculateForSale($sale);
        $this->assertEquals(50, $this->commissions($sale->id)->sum('commission_amount'));

        DB::table('sales')->where('id', $sale->id)->update(['paid_amount' => 1190]);
        $this->service()->calculateForSale($sale->fresh());

        $this->assertEquals(100, $this->commissions($sale->id)->sum('commission_amount'));
    }

    public function test_a_return_claws_back_a_paid_commission(): void
    {
        $this->rule();
        $sale = $this->agentSale();
        $this->service()->calculateForSale($sale);
        DB::table('sale_commissions')->where('sale_id', $sale->id)->update(['status' => 'paid']);

        $this->saleReturn($this->b, $sale->id, [[$this->item['product'], $this->item['variant'], 1, 500]]);
        $this->service()->recalculate($sale->fresh());

        $rows = $this->commissions($sale->id);
        $this->assertCount(2, $rows);
        $this->assertEquals(100, $rows[0]->commission_amount); // paid row untouched
        $this->assertEquals(-50, $rows[1]->commission_amount);
        $this->assertSame('pending', $rows[1]->status);
    }

    public function test_deactivating_an_agent_does_not_claw_back_their_commission(): void
    {
        $this->rule();
        $sale = $this->agentSale();
        $this->service()->calculateForSale($sale);
        DB::table('sale_commissions')->where('sale_id', $sale->id)->update(['status' => 'paid']);
        DB::table('sales_agents')->where('id', $this->agent)->update(['is_active' => 0]);

        DB::table('sales')->where('id', $sale->id)->update(['paid_amount' => 1190]); // a late payment
        $this->service()->recalculate($sale->fresh());

        $this->assertCount(1, $this->commissions($sale->id));
        $this->assertEquals(100, $this->commissions($sale->id)->sum('commission_amount'));
    }

    public function test_reversing_a_deleted_sale_removes_pending_and_claws_back_paid(): void
    {
        $this->rule();
        $pending = $this->agentSale();
        $paid = $this->agentSale();
        $this->service()->calculateForSale($pending);
        $this->service()->calculateForSale($paid);
        DB::table('sale_commissions')->where('sale_id', $paid->id)->update(['status' => 'paid']);

        $this->service()->reverseForSale($pending);
        $this->service()->reverseForSale($paid);

        $this->assertCount(0, $this->commissions($pending->id));
        $this->assertEquals(0, $this->commissions($paid->id)->sum('commission_amount'));
        $this->assertCount(2, $this->commissions($paid->id));
    }
}
