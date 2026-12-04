<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Salaries and commission payouts are costs: they must reach the P&L as expenses, moving the account once. */
class FinancePayoutExpenseTest extends FinanceTestCase
{
    private function payrollExpense(int $payrollId)
    {
        return DB::table('expenses')->where('source_type', 'payroll')->where('source_id', $payrollId)->first();
    }

    public function test_a_payroll_payment_posts_a_salaries_expense_and_moves_the_account_once(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee();
        $account = $this->account(10000);

        $this->postJson('/api/payroll', [
            'date' => now()->toDateString(), 'employee_id' => $hr['employee'], 'amount' => 4000,
            'payment_method_id' => $b['cash'], 'account_id' => $account,
        ])->assertOk();

        $payroll = DB::table('payrolls')->latest('id')->first();
        $expense = $this->payrollExpense($payroll->id);
        $this->assertNotNull($expense);
        $this->assertEquals(4000, $expense->amount);
        $this->assertSame('رواتب', DB::table('expense_categories')->where('id', $expense->expense_category_id)->value('name'));
        $this->assertEquals(6000, $this->balanceOf($account));

        $pnl = $this->getJson('/api/report/profit_and_loss?from='.now()->toDateString().'&to='.now()->toDateString())->json('data');
        $this->assertEquals(4000, $pnl['expenses_sum']);
        $this->assertEquals(-4000, $pnl['profit_fifo']);
    }

    public function test_editing_and_deleting_a_payroll_keeps_its_expense_and_account_in_step(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee();
        $account = $this->account(10000);
        $payload = ['date' => now()->toDateString(), 'employee_id' => $hr['employee'], 'amount' => 4000,
            'payment_method_id' => $b['cash'], 'account_id' => $account];
        $this->postJson('/api/payroll', $payload)->assertOk();
        $id = DB::table('payrolls')->latest('id')->value('id');

        $this->putJson("/api/payroll/{$id}", ['amount' => 3500] + $payload)->assertOk();
        $this->assertEquals(3500, $this->payrollExpense($id)->amount);
        $this->assertEquals(6500, $this->balanceOf($account));

        $this->deleteJson("/api/payroll/{$id}")->assertOk();
        $this->assertNotNull($this->payrollExpense($id)->deleted_at);
        $this->assertEquals(10000, $this->balanceOf($account));
    }

    public function test_a_linked_expense_cannot_be_edited_from_the_expenses_screen(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee();
        $this->postJson('/api/payroll', ['date' => now()->toDateString(), 'employee_id' => $hr['employee'],
            'amount' => 4000, 'payment_method_id' => $b['cash']])->assertOk();
        $expense = $this->payrollExpense(DB::table('payrolls')->latest('id')->value('id'));

        $this->deleteJson("/api/expenses/{$expense->id}")->assertStatus(422);
        $this->assertNull(DB::table('expenses')->where('id', $expense->id)->value('deleted_at'));
    }

    public function test_a_commission_payout_posts_a_commissions_expense(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $agent = DB::table('sales_agents')->insertGetId(['name' => 'مندوب', 'is_active' => 1]);
        $program = DB::table('commission_programs')->insertGetId(['name' => 'برنامج']);
        $rule = DB::table('commission_rules')->insertGetId(['commission_program_id' => $program, 'name' => '5%', 'value' => 5]);
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $sale = $this->sale($b, [[$item['product'], $item['variant'], 1, 5000]]);
        $commission = DB::table('sale_commissions')->insertGetId(['sale_id' => $sale, 'sales_agent_id' => $agent,
            'commission_program_id' => $program, 'commission_rule_id' => $rule, 'base_amount' => 5000,
            'commission_amount' => 250, 'status' => 'approved']);

        $this->postJson('/api/commission_receipts', [
            'sales_agent_id' => $agent, 'commission_ids' => [$commission], 'amount' => 250,
            'paid_at' => now()->toDateString(), 'payment_method_id' => $b['cash'],
        ])->assertOk();

        $receipt = DB::table('commission_receipts')->latest('id')->first();
        $expense = DB::table('expenses')->where('source_type', 'commission_receipt')->where('source_id', $receipt->id)->first();
        $this->assertNotNull($expense);
        $this->assertEquals(250, $expense->amount);
        $this->assertSame('عمولات', DB::table('expense_categories')->where('id', $expense->expense_category_id)->value('name'));
    }
}
