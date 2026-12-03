<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\AccountingV2\AccountingHelper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** AccountingV2 must be correct before anyone switches automatic journals on. */
class FinanceLedgerTest extends FinanceTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        DB::table('settings')->update(['auto_journal_enabled' => 1]);
    }

    /** Net debit per chart code for one document. */
    private function posted(string $type, int $id): array
    {
        return DB::table('acc_journal_entry_lines as l')
            ->join('acc_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('acc_chart_of_accounts as c', 'c.id', '=', 'l.coa_id')
            ->where('j.reference_type', $type)->where('j.reference_id', $id)
            ->groupBy('c.code')
            ->selectRaw('c.code, ROUND(SUM(l.debit) - SUM(l.credit), 2) as net')
            ->pluck('net', 'code')->map(fn ($v) => (float) $v)->filter(fn ($v) => $v != 0.0)->all();
    }

    private function postSale(): int
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10); // cost 150
        $this->postJson('/api/sales', [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'warehouse_id' => $this->b['warehouse'],
            'statut' => 'completed', 'notes' => '', 'tax_rate' => 14, 'TaxNet' => 84, 'discount' => 0,
            'discount_Method' => '2', 'shipping' => 30, 'GrandTotal' => 714,
            'details' => [[
                'product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'product_type' => 'is_variant',
                'quantity' => 2, 'sale_unit_id' => $this->b['unit'], 'Unit_price' => 300, 'Net_price' => 300,
                'discount' => 0, 'discount_Method' => '2', 'DiscountNet' => 0, 'taxe' => 0, 'tax_percent' => 0,
                'tax_method' => '1', 'subtotal' => 600, 'serial_numbers' => [], 'batches' => [],
            ]],
            'payment' => ['status' => 'pending'], 'payments' => [], 'amount' => 0, 'change' => 0,
        ])->assertOk();

        return (int) DB::table('sales')->latest('id')->value('id');
    }

    public function test_a_sale_posts_net_revenue_vat_liability_shipping_and_cogs(): void
    {
        $this->signIn($this->owner());
        $saleId = $this->postSale();

        $this->assertEquals([
            '1100-AR' => 714.0, '4000-REV' => -600.0, '2200-VAT-OUT' => -84.0, '4020-SHIP' => -30.0,
            '5100-COGS' => 300.0, '1200-INV' => -300.0,
        ], $this->posted('sale', $saleId));
    }

    public function test_soft_deleting_a_sale_reverses_its_journal(): void
    {
        $this->signIn($this->owner());
        $saleId = $this->postSale();

        $this->deleteJson("/api/sales/{$saleId}")->assertOk();

        $this->assertNotNull(DB::table('sales')->where('id', $saleId)->value('deleted_at'));
        $this->assertSame([], $this->posted('sale', $saleId));
    }

    public function test_editing_and_deleting_an_expense_follow_the_ledger(): void
    {
        $this->signIn($this->owner());
        $category = $this->expenseCategory();
        $this->postJson('/api/expenses', ['expense' => ['date' => now()->toDateString(), 'warehouse_id' => $this->b['warehouse'],
            'category_id' => $category, 'details' => 'كهرباء', 'amount' => 100, 'payment_method_id' => $this->b['cash'], 'account_id' => null]])->assertOk();
        $id = (int) DB::table('expenses')->latest('id')->value('id');
        $this->assertEquals(['EXP' => 100.0, '1000-CASH' => -100.0], $this->posted('expense', $id));

        $this->putJson("/api/expenses/{$id}", ['expense' => ['date' => now()->toDateString(), 'warehouse_id' => $this->b['warehouse'],
            'category_id' => $category, 'details' => 'كهرباء', 'amount' => 140, 'payment_method_id' => $this->b['cash'], 'account_id' => null]])->assertOk();
        $this->assertEquals(['EXP' => 140.0, '1000-CASH' => -140.0], $this->posted('expense', $id));

        $this->deleteJson("/api/expenses/{$id}")->assertOk();
        $this->assertSame([], $this->posted('expense', $id));
    }

    public function test_opening_a_shift_posts_nothing(): void
    {
        $user = $this->signIn($this->owner());
        $account = $this->account(500, ['account_type' => 'cashier', 'cashier_id' => $user->id]);
        \App\Models\CashRegister::create(['user_id' => $user->id, 'warehouse_id' => $this->b['warehouse'], 'account_id' => $account,
            'opening_balance' => 500, 'opened_at' => now(), 'status' => 'open']);

        $this->assertSame(0, DB::table('acc_journal_entries')->count());
    }

    public function test_an_unbalanced_entry_is_refused_before_anything_is_written(): void
    {
        $cash = AccountingHelper::coa('cash');
        $revenue = AccountingHelper::coa('revenue');

        try {
            AccountingHelper::postEntry(['journal' => ['reference_type' => 'manual'], 'lines' => [
                ['coa_id' => $cash, 'debit' => 100, 'credit' => 0], ['coa_id' => $revenue, 'debit' => 0, 'credit' => 90],
            ]]);
            $this->fail('An unbalanced entry was accepted.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('unbalanced', $e->getMessage());
        }
        $this->assertSame(0, DB::table('acc_journal_entries')->count());
        $this->assertSame(0, DB::table('acc_journal_entry_lines')->count());
    }

    public function test_a_manual_journal_line_needs_an_existing_account(): void
    {
        $this->signIn($this->owner(['journal_entries']));

        $this->postJson('/api/accounting/v2/journal-entries', ['date' => now()->toDateString(), 'lines' => [
            ['coa_id' => 999999, 'debit' => 10, 'credit' => 0], ['coa_id' => AccountingHelper::coa('cash'), 'debit' => 0, 'credit' => 10],
        ]])->assertStatus(422)->assertJsonValidationErrors('lines.0.coa_id');
    }

    public function test_year_close_zeroes_income_and_expense_including_negative_balances(): void
    {
        $year = (int) now()->year - 1;
        $date = "{$year}-06-01";
        $post = fn (array $lines) => AccountingHelper::postEntry(['journal' => ['date' => $date, 'reference_type' => 'manual'], 'lines' => $lines]);
        $ar = AccountingHelper::coa('ar');
        $post([['coa_id' => $ar, 'debit' => 1000], ['coa_id' => AccountingHelper::coa('revenue'), 'credit' => 1000]]);
        $post([['coa_id' => AccountingHelper::coa('returns'), 'debit' => 100], ['coa_id' => $ar, 'credit' => 100]]); // income in debit
        $post([['coa_id' => AccountingHelper::coa('expense'), 'debit' => 300], ['coa_id' => AccountingHelper::coa('cash'), 'credit' => 300]]);

        Artisan::call('accounting:close-year', ['--year' => $year]);

        $pl = DB::table('acc_journal_entry_lines as l')
            ->join('acc_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('acc_chart_of_accounts as c', 'c.id', '=', 'l.coa_id')
            ->whereIn('c.type', ['income', 'expense'])
            ->selectRaw('c.code, ROUND(SUM(l.debit) - SUM(l.credit), 2) as net')->groupBy('c.code')
            ->pluck('net', 'code')->map(fn ($v) => (float) $v)->filter()->all();
        $this->assertSame([], $pl);
        $this->assertEquals(-600, (float) DB::table('acc_journal_entry_lines as l')
            ->join('acc_chart_of_accounts as c', 'c.id', '=', 'l.coa_id')->where('c.code', '3100')
            ->sum(DB::raw('l.debit - l.credit')));
    }
}
