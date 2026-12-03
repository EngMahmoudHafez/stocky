<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Account balances move exactly once per document, even when a delete is repeated. */
class FinanceAccountBalanceTest extends FinanceTestCase
{
    public function test_deleting_an_expense_twice_credits_the_account_once(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $account = $this->account(1000);
        $expense = $this->expense($b['warehouse'], 200, ['account_id' => $account]);
        DB::table('accounts')->where('id', $account)->update(['balance' => 800]);

        $this->deleteJson("/api/expenses/{$expense}")->assertOk();
        $this->deleteJson("/api/expenses/{$expense}")->assertNotFound();

        $this->assertEquals(1000, $this->balanceOf($account));
    }

    public function test_deleting_a_deposit_twice_debits_the_account_once(): void
    {
        $this->retailBasics();
        $user = $this->signIn($this->owner());
        $account = $this->account(1500);
        $category = DB::table('deposit_categories')->insertGetId(['title' => 'إيداع']);
        $deposit = DB::table('deposits')->insertGetId(['user_id' => $user->id, 'date' => now()->toDateString(),
            'deposit_ref' => 'DEP_1', 'account_id' => $account, 'deposit_category_id' => $category, 'amount' => 500]);

        $this->deleteJson("/api/deposits/{$deposit}")->assertOk();
        $this->deleteJson("/api/deposits/{$deposit}")->assertNotFound();

        $this->assertEquals(1000, $this->balanceOf($account));
    }
}
