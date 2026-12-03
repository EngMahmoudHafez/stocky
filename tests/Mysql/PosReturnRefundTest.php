<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\CashRegister;
use App\Services\CashRegisterService;
use Illuminate\Support\Facades\DB;

/**
 * Task 4: the POS return modal now posts the return and then refunds its
 * server amount through payment/returns_sale — the two calls it makes.
 */
class PosReturnRefundTest extends MysqlTestCase
{
    use SalesPosHelpers;

    public function test_pos_return_refund_takes_the_cash_out_of_the_open_drawer(): void
    {
        $this->runFlow(fn () => $this->owner());
    }

    /** A branch cashier needs Sale_Returns_add + payment_returns_add (the modal hides the refund otherwise). */
    public function test_a_branch_cashier_can_return_and_refund(): void
    {
        $this->runFlow(fn () => $this->userWith(['Pos_view', 'Sales_add', 'Sales_view', 'Sale_Returns_add', 'payment_returns_add']));
    }

    private function runFlow(\Closure $makeUser): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $user = $this->signIn($makeUser());
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $b['warehouse']]);
        $drawer = $this->openRegister($user, $b['warehouse'], 100);

        // Cash POS sale: 2 × 349.
        $this->postJson('/api/pos/create_pos', $this->posPayload($b, [$this->line($item, $b['unit'], 2)], 698,
            [['amount' => 698, 'payment_method_id' => $b['cash'], 'account_id' => null]]))->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertSame(798.0, (float) DB::table('accounts')->where('id', $drawer['account'])->value('balance'));

        // Step 1 (modal): the return; the server answers with its id and amount.
        $saved = $this->postJson('/api/returns/sale', [
            'date' => now()->toDateString(), 'client_id' => $b['client'], 'sale_id' => $saleId, 'warehouse_id' => $b['warehouse'],
            'statut' => 'received', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($item, $b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ])->assertOk()->json();

        // Step 2 (modal): refund that amount in cash.
        $this->postJson('/api/payment/returns_sale', [
            'sale_return_id' => $saved['id'], 'date' => now()->toDateString(), 'montant' => $saved['GrandTotal'],
            'change' => 0, 'payment_method_id' => $b['cash'], 'account_id' => null, 'notes' => '',
        ])->assertOk();

        $this->assertSame(449.0, (float) DB::table('accounts')->where('id', $drawer['account'])->value('balance'));
        $summary = app(CashRegisterService::class)->summary(CashRegister::findOrFail($drawer['register']));
        $this->assertSame(349.0, (float) $summary['cash_refunded']);
        $this->assertSame(449.0, (float) $summary['expected_cash']);
        $this->assertDatabaseHas('sale_returns', ['id' => $saved['id'], 'payment_statut' => 'paid']);
    }
}
