<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Collecting a customer's debt: one transaction, no overpayment, cash goes through the open drawer. */
class FinanceClientPayDueTest extends FinanceTestCase
{
    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 50);
    }

    private function owe(float $amount, string $date): int
    {
        return $this->sale($this->b, [[$this->item['product'], $this->item['variant'], 1, $amount]], ['date' => $date]);
    }

    private function openDrawer(int $userId): array
    {
        $account = $this->account(100, ['account_type' => 'cashier', 'cashier_id' => $userId]);
        $register = DB::table('cash_registers')->insertGetId(['user_id' => $userId, 'warehouse_id' => $this->b['warehouse'],
            'account_id' => $account, 'opening_balance' => 100, 'opened_at' => now(), 'status' => 'open']);

        return compact('account', 'register');
    }

    public function test_paying_more_than_the_debt_is_refused_and_nothing_is_saved(): void
    {
        $owner = $this->signIn($this->owner());
        $sale = $this->owe(500, now()->toDateString());
        $drawer = $this->openDrawer($owner->id);

        $this->postJson('/api/clients_pay_due', ['client_id' => $this->b['client'], 'amount' => 600,
            'payment_method_id' => $this->b['cash']])->assertStatus(422);

        $this->assertSame(0, DB::table('payment_sales')->where('sale_id', $sale)->count());
        $this->assertEquals(100, $this->balanceOf($drawer['account']));
    }

    public function test_cash_collection_is_linked_to_the_open_drawer_oldest_sale_first(): void
    {
        $owner = $this->signIn($this->owner());
        $old = $this->owe(300, now()->subDays(3)->toDateString());
        $new = $this->owe(400, now()->toDateString());
        $drawer = $this->openDrawer($owner->id);

        $this->postJson('/api/clients_pay_due', ['client_id' => $this->b['client'], 'amount' => 500,
            'payment_method_id' => $this->b['cash']])->assertOk();

        $this->assertSame('paid', DB::table('sales')->where('id', $old)->value('payment_statut'));
        $this->assertSame('partial', DB::table('sales')->where('id', $new)->value('payment_statut'));
        $this->assertEquals(200, DB::table('sales')->where('id', $new)->value('paid_amount'));
        $this->assertSame(2, DB::table('payment_sales')->where('cash_register_id', $drawer['register'])->count());
        $this->assertEquals(600, $this->balanceOf($drawer['account']));
    }

    public function test_cash_collected_on_an_opening_balance_is_part_of_the_drawer_expected_cash(): void
    {
        $owner = $this->signIn($this->owner());
        DB::table('clients')->where('id', $this->b['client'])->update(['opening_balance' => 200]);
        $this->owe(300, now()->toDateString());
        $drawer = $this->openDrawer($owner->id);

        $this->postJson('/api/clients_pay_due', ['client_id' => $this->b['client'], 'amount' => 500,
            'payment_method_id' => $this->b['cash']])->assertOk();

        $summary = app(\App\Services\CashRegisterService::class)->summary(\App\Models\CashRegister::findOrFail($drawer['register']));
        $this->assertEquals(600, $summary['expected_cash']); // 100 float + 200 opening balance + 300 sale
        $this->assertEquals(600, $summary['account_balance']);
    }

    public function test_cash_collection_without_an_open_drawer_is_refused(): void
    {
        $this->signIn($this->owner());
        $this->owe(300, now()->toDateString());

        $this->postJson('/api/clients_pay_due', ['client_id' => $this->b['client'], 'amount' => 100,
            'payment_method_id' => $this->b['cash']])->assertStatus(422);
        $this->assertSame(0, DB::table('payment_sales')->count());
    }

    public function test_a_card_collection_credits_the_chosen_account(): void
    {
        $this->signIn($this->owner());
        $sale = $this->owe(300, now()->toDateString());
        $bank = $this->account(1000);

        $this->postJson('/api/clients_pay_due', ['client_id' => $this->b['client'], 'amount' => 300,
            'payment_method_id' => $this->b['card'], 'account_id' => $bank])->assertOk();

        $this->assertEquals(1300, $this->balanceOf($bank));
        $this->assertSame('paid', DB::table('sales')->where('id', $sale)->value('payment_statut'));
    }
}
