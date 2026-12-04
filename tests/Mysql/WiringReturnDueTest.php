<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Refunding a customer's return dues in one go: cash comes out of the open drawer, never more than it holds or than is owed. */
class WiringReturnDueTest extends FinanceTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
    }

    private function owed(float $amount): int
    {
        return $this->saleReturn($this->b, null, [], ['GrandTotal' => $amount, 'statut' => 'received']);
    }

    private function openDrawer(int $userId, float $cash): array
    {
        $account = $this->account($cash, ['account_type' => 'cashier', 'cashier_id' => $userId]);
        $register = DB::table('cash_registers')->insertGetId(['user_id' => $userId, 'warehouse_id' => $this->b['warehouse'],
            'account_id' => $account, 'opening_balance' => $cash, 'opened_at' => now()->subMinute(), 'status' => 'open']);

        return compact('account', 'register');
    }

    private function refund(float $amount, ?int $method = null, ?int $account = null)
    {
        return $this->postJson('/api/clients_pay_return_due', ['client_id' => $this->b['client'], 'amount' => $amount,
            'payment_method_id' => $method ?? $this->b['cash'], 'account_id' => $account, 'notes' => '']);
    }

    public function test_cash_refunds_are_taken_from_the_open_drawer(): void
    {
        $owner = $this->signIn($this->owner());
        $first = $this->owed(300);
        $second = $this->owed(200);
        $drawer = $this->openDrawer($owner->id, 500);

        $this->refund(400)->assertOk();

        $this->assertSame('paid', DB::table('sale_returns')->where('id', $first)->value('payment_statut'));
        $this->assertEquals(100, DB::table('sale_returns')->where('id', $second)->value('paid_amount'));
        $this->assertSame(2, DB::table('payment_sale_returns')->where('cash_register_id', $drawer['register'])->count());
        $this->assertEquals(100, $this->balanceOf($drawer['account']));
        $summary = app(\App\Services\CashRegisterService::class)->summary(\App\Models\CashRegister::findOrFail($drawer['register']));
        $this->assertEquals(100, $summary['expected_cash']);
    }

    public function test_cash_refund_without_an_open_drawer_is_refused(): void
    {
        $this->signIn($this->owner());
        $this->owed(300);

        $this->refund(100)->assertStatus(422);
        $this->assertSame(0, DB::table('payment_sale_returns')->count());
    }

    public function test_cash_refund_beyond_the_drawer_cash_is_refused_and_nothing_is_saved(): void
    {
        $owner = $this->signIn($this->owner());
        $this->owed(300);
        $this->owed(300);
        $drawer = $this->openDrawer($owner->id, 400);

        $this->refund(500)->assertStatus(422);
        $this->assertSame(0, DB::table('payment_sale_returns')->count());
        $this->assertEquals(400, $this->balanceOf($drawer['account']));
    }

    public function test_refunding_more_than_owed_is_refused(): void
    {
        $owner = $this->signIn($this->owner());
        $this->owed(300);
        $this->openDrawer($owner->id, 1000);

        $this->refund(301)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->assertSame(0, DB::table('payment_sale_returns')->count());
    }

    public function test_a_card_refund_debits_the_chosen_account(): void
    {
        $this->signIn($this->owner());
        $return = $this->owed(300);
        $bank = $this->account(1000);

        $this->refund(300, $this->b['card'], $bank)->assertOk();

        $this->assertEquals(700, $this->balanceOf($bank));
        $this->assertSame('paid', DB::table('sale_returns')->where('id', $return)->value('payment_statut'));
        $this->assertNull(DB::table('payment_sale_returns')->value('cash_register_id'));
    }
}
