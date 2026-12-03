<?php

declare(strict_types=1);

namespace Tests\Mysql;

/** The topbar "today" drawer shows margin, COGS and stock at cost: profit-report holders only, scoped to their branches. */
class FinanceTodaySummaryTest extends FinanceTestCase
{
    public function test_a_cashier_cannot_read_the_today_summary(): void
    {
        $this->retailBasics();
        $this->signIn($this->userWith(['Pos_view']));

        $this->getJson('/api/today_summary')->assertForbidden();
    }

    public function test_a_branch_manager_sees_only_their_branch_payments_and_expenses(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 10);
        $owner = $this->owner();
        $manager = $this->userWith(['Reports_profit']);
        $this->assignWarehouses($manager->id, [$b['warehouse']]);

        $mine = $this->sale($b, [[$item['product'], $item['variant'], 1, 300]], ['user_id' => $owner->id]);
        $this->salePayment($mine, 300, $b['cash']);
        $theirs = $this->sale($b, [[$item['product'], $item['variant'], 2, 300]], ['user_id' => $owner->id, 'warehouse_id' => $b['other']]);
        $this->salePayment($theirs, 600, $b['cash']);
        $this->expense($b['warehouse'], 40);
        $this->expense($b['other'], 900);

        $this->signIn($manager);
        $json = $this->getJson('/api/today_summary')->assertOk()->json();

        $this->assertEquals(300, $json['sales']['net']);
        $this->assertEquals(300, $json['payments']['received_total']);
        $this->assertEquals(40, $json['profit']['expenses']);
        // 300 revenue − 150 cost − 40 expenses
        $this->assertEquals(110, $json['profit']['net']);
    }
}
