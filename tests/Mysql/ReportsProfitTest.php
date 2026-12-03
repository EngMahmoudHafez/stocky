<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * One profit definition everywhere (P&L, profit-by-dimension, today summary):
 * net revenue = Σ(GrandTotal − VAT − shipping) of completed sales − net returns,
 * COGS = cost of sold qty − cost of returned qty, net profit = gross − expenses.
 */
class ReportsProfitTest extends FinanceTestCase
{
    private array $b;

    private int $saleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20); // cost 150
        $owner = $this->owner();
        $line = fn (int $qty) => [[$item['product'], $item['variant'], $qty, 300]];

        // 2 × 300 + 84 VAT + 30 shipping
        $this->saleId = $this->sale($this->b, $line(2), ['user_id' => $owner->id, 'TaxNet' => 84, 'shipping' => 30]);
        $this->sale($this->b, $line(1), ['user_id' => $owner->id, 'statut' => 'pending']);
        $this->sale($this->b, $line(1), ['user_id' => $owner->id, 'deleted_at' => now()]);
        $this->sale($this->b, $line(5), ['user_id' => $owner->id, 'warehouse_id' => $this->b['other']]);
        $this->saleReturn($this->b, $this->saleId, $line(1), ['user_id' => $owner->id]);
        $this->expense($this->b['warehouse'], 50);
    }

    private function manager()
    {
        $manager = $this->userWith(['Reports_profit'], ['record_view' => 0]);
        $this->assignWarehouses($manager->id, [$this->b['warehouse']]);

        return $manager;
    }

    private function range(): string
    {
        return 'from='.now()->toDateString().'&to='.now()->toDateString();
    }

    public function test_profit_and_loss_kpis_and_statement_use_one_definition(): void
    {
        $this->signIn($this->manager());
        $data = $this->getJson('/api/report/profit_and_loss?'.$this->range())->assertOk()->json('data');

        $this->assertEquals(600, $data['sales_net']);           // 714 − 84 − 30
        $this->assertEquals(300, $data['returns_sales_net']);
        $this->assertEquals(300, $data['net_revenue']);
        $this->assertEquals(150, $data['product_cost_fifo']);   // 2 × 150 − 1 × 150
        $this->assertEquals(150, $data['averagecost']);
        $this->assertEquals(150, $data['gross_profit_fifo']);
        $this->assertEquals(100, $data['profit_fifo']);
        $this->assertEquals(100, $data['profit_average_cost']);
        $this->assertEquals(714, $data['sales_sum']);           // legacy document total kept
    }

    public function test_profit_by_dimension_kpis_match_the_profit_and_loss(): void
    {
        $this->signIn($this->manager());
        $kpis = $this->getJson('/api/report/profit/product?'.$this->range())->assertOk()->json('kpis');

        $this->assertEquals(300, $kpis['revenue']);
        $this->assertEquals(150, $kpis['cost']);
        $this->assertEquals(150, $kpis['profit']);
    }

    public function test_today_summary_profit_matches_the_profit_and_loss(): void
    {
        $this->signIn($this->manager());
        $profit = $this->getJson('/api/today_summary')->assertOk()->json('profit');

        $this->assertEquals(150, $profit['cogs']);
        $this->assertEquals(150, $profit['gross']);
        $this->assertEquals(100, $profit['net']);
    }

    public function test_dashboard_profit_card_matches_the_profit_and_loss(): void
    {
        $manager = $this->userWith(['Reports_profit', 'dashboard'], ['record_view' => 1]);
        $this->assignWarehouses($manager->id, [$this->b['warehouse']]);
        $this->signIn($manager);

        $report = $this->getJson('/api/dashboard_data?'.$this->range())->assertOk()->json('report_dashboard.original.report');

        $this->assertEquals(100, $report['today_profit']);
    }

    public function test_a_deleted_sale_does_not_add_cost(): void
    {
        DB::table('sales')->where('id', $this->saleId)->update(['deleted_at' => now()]);
        DB::table('sale_returns')->where('sale_id', $this->saleId)->update(['deleted_at' => now()]);
        $this->signIn($this->manager());
        $data = $this->getJson('/api/report/profit_and_loss?'.$this->range())->assertOk()->json('data');

        $this->assertEquals(0, $data['sales_net']);
        $this->assertEquals(0, $data['product_cost_fifo']);
        $this->assertEquals(-50, $data['profit_fifo']);
    }
}
