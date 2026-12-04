<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\CashRegister;
use App\Services\CashRegisterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Phase 4 – W2-A: POS exchange (استبدال) — return + new sale + only the difference in money. */
class SalesExchangeTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $old;

    private array $new;

    private array $drawer;

    private $user;

    private int $saleId;

    /** Cash POS sale of 2 × 349 (old item); drawer opened with 100. */
    private function setUpSale(?\Closure $makeUser = null, float $newPrice = 349): void
    {
        $this->b = $this->retailBasics();
        $this->old = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->new = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 4, $newPrice);
        $this->user = $this->signIn($makeUser ? $makeUser() : $this->owner());
        DB::table('user_warehouse')->insert(['user_id' => $this->user->id, 'warehouse_id' => $this->b['warehouse']]);
        $this->drawer = $this->openRegister($this->user, $this->b['warehouse'], 100);

        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->old, $this->b['unit'], 2)], 698,
            [['amount' => 698, 'payment_method_id' => $this->b['cash'], 'account_id' => null]]))->assertOk();
        $this->saleId = $this->lastSaleId();
    }

    private function detailId(?int $saleId = null): int
    {
        return (int) DB::table('sale_details')->where('sale_id', $saleId ?? $this->saleId)->value('id');
    }

    private function exchangePayload(float $returnQty, float $newQty, float $newPrice, float $difference, array $extra = []): array
    {
        return $extra + [
            'request_uuid' => (string) Str::uuid(),
            'original_sale_id' => $this->saleId,
            'warehouse_id' => $this->b['warehouse'],
            'reason' => 'المقاس صغير',
            'returned' => [['sale_detail_id' => $this->detailId(), 'quantity' => $returnQty]],
            'details' => [$this->line($this->new, $this->b['unit'], $newQty, $newPrice)],
            'GrandTotal' => round($newQty * $newPrice, 2),
            'expected_difference' => $difference,
            'discount' => 0, 'discount_Method' => '2', 'tax_rate' => 0, 'shipping' => 0,
            'payments' => [],
        ];
    }

    private function drawerBalance(): float
    {
        return (float) DB::table('accounts')->where('id', $this->drawer['account'])->value('balance');
    }

    private function summary(): array
    {
        return app(CashRegisterService::class)->summary(CashRegister::findOrFail($this->drawer['register']));
    }

    public function test_even_exchange_moves_stock_but_no_money(): void
    {
        $this->setUpSale();
        $payload = $this->exchangePayload(1, 1, 349, 0);

        $res = $this->postJson('/api/pos/exchange', $payload)->assertOk()->json();

        $exchange = DB::table('sale_exchanges')->where('request_uuid', $payload['request_uuid'])->first();
        $this->assertSame('even', $exchange->settlement);
        $this->assertSame($res['id'], (int) $exchange->new_sale_id);
        $this->assertDatabaseHas('sale_returns', ['id' => $exchange->sale_return_id, 'sale_id' => $this->saleId, 'GrandTotal' => 349, 'paid_amount' => 349, 'payment_statut' => 'paid', 'warehouse_id' => $this->b['warehouse']]);
        $this->assertDatabaseHas('sales', ['id' => $exchange->new_sale_id, 'GrandTotal' => 349, 'paid_amount' => 349, 'payment_statut' => 'paid', 'is_pos' => 1, 'client_id' => $this->b['client']]);
        $this->assertSame(0, DB::table('payment_sales')->where('sale_id', $exchange->new_sale_id)->count());
        $this->assertSame(0, DB::table('payment_sale_returns')->where('sale_return_id', $exchange->sale_return_id)->count());

        // Stock: old item 5 − 2 sold + 1 back = 4; new item 4 − 1 = 3; ledgered.
        $this->assertSame(4.0, $this->stockOf($this->old['product'], $this->old['variant'], $this->b['warehouse']));
        $this->assertSame(3.0, $this->stockOf($this->new['product'], $this->new['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'sale_return', 'document_id' => $exchange->sale_return_id, 'quantity' => 1, 'product_variant_id' => $this->old['variant']]);
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'sale', 'document_id' => $exchange->new_sale_id, 'quantity' => -1, 'product_variant_id' => $this->new['variant']]);

        // Drawer: only the original 698 came in.
        $this->assertSame(798.0, $this->drawerBalance());
        $this->assertSame(798.0, (float) $this->summary()['expected_cash']);

        // «سجل العمليات»: one exchange row on the new sale's reference.
        $audit = DB::table('audit_logs')->where('action', 'exchange.create')->get();
        $this->assertCount(1, $audit);
        $this->assertSame((int) $exchange->id, (int) $audit[0]->subject_id);
        $this->assertSame(DB::table('sales')->where('id', $exchange->new_sale_id)->value('Ref'), $audit[0]->ref);
        $this->assertSame('المقاس صغير', json_decode($audit[0]->after, true)['reason']);
    }

    public function test_customer_pays_the_difference_in_cash(): void
    {
        $this->setUpSale(null, 449);
        $payload = $this->exchangePayload(1, 1, 449, 100, [
            'payments' => [['amount' => 200, 'payment_method_id' => $this->b['cash'], 'account_id' => null]],
        ]);

        $this->postJson('/api/pos/exchange', $payload)->assertOk();

        $exchange = DB::table('sale_exchanges')->where('request_uuid', $payload['request_uuid'])->first();
        $this->assertSame('customer_paid', $exchange->settlement);
        $this->assertEquals(100, $exchange->paid_now);
        $this->assertDatabaseHas('sales', ['id' => $exchange->new_sale_id, 'GrandTotal' => 449, 'paid_amount' => 449, 'payment_statut' => 'paid']);
        // One payment of the difference only; the 100 extra handed back as change.
        $payment = DB::table('payment_sales')->where('sale_id', $exchange->new_sale_id)->first();
        $this->assertEquals(100, $payment->montant);
        $this->assertEquals(100, $payment->change);
        $this->assertSame((int) $this->drawer['register'], (int) $payment->cash_register_id);
        $this->assertSame(898.0, $this->drawerBalance());
        $summary = $this->summary();
        $this->assertSame(798.0, (float) $summary['cash_received']);
        $this->assertSame(898.0, (float) $summary['expected_cash']);
    }

    public function test_shop_refunds_the_difference_from_the_drawer(): void
    {
        $this->setUpSale(null, 249);
        $payload = $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'cash', 'refund_payment_method_id' => $this->b['cash']]);

        $this->postJson('/api/pos/exchange', $payload)->assertOk();

        $exchange = DB::table('sale_exchanges')->where('request_uuid', $payload['request_uuid'])->first();
        $this->assertSame('refund_cash', $exchange->settlement);
        $this->assertDatabaseHas('sale_returns', ['id' => $exchange->sale_return_id, 'GrandTotal' => 349, 'paid_amount' => 349, 'payment_statut' => 'paid']);
        $this->assertDatabaseHas('sales', ['id' => $exchange->new_sale_id, 'GrandTotal' => 249, 'paid_amount' => 249, 'payment_statut' => 'paid']);
        $refund = DB::table('payment_sale_returns')->where('sale_return_id', $exchange->sale_return_id)->first();
        $this->assertEquals(100, $refund->montant);
        $this->assertSame(698.0, $this->drawerBalance());
        $summary = $this->summary();
        $this->assertSame(100.0, (float) $summary['cash_refunded']);
        $this->assertSame(698.0, (float) $summary['expected_cash']);
    }

    public function test_refund_needs_an_open_shift(): void
    {
        $this->setUpSale(null, 249);
        DB::table('cash_registers')->where('id', $this->drawer['register'])->update(['status' => 'closed', 'closed_at' => now()]);

        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'cash', 'refund_payment_method_id' => $this->b['cash']]))
            ->assertStatus(422)->assertJsonValidationErrors('cash_register');
        $this->assertSame(0, DB::table('sale_exchanges')->count());
        $this->assertSame(0, DB::table('sale_returns')->count());
    }

    public function test_over_return_is_refused_and_nothing_is_written(): void
    {
        $this->setUpSale();
        // First exchange takes 1 back; then 2 more is over what was sold.
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 349, 0))->assertOk();
        $this->postJson('/api/pos/exchange', $this->exchangePayload(2, 2, 349, 0))->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->assertSame(1, DB::table('sale_exchanges')->count());
        $this->assertSame(1, DB::table('sale_returns')->count());
        $this->assertSame(4.0, $this->stockOf($this->old['product'], $this->old['variant'], $this->b['warehouse']));
        $this->assertSame(3.0, $this->stockOf($this->new['product'], $this->new['variant'], $this->b['warehouse']));
    }

    public function test_double_submit_creates_one_exchange(): void
    {
        $this->setUpSale(null, 449);
        $payload = $this->exchangePayload(1, 1, 449, 100, [
            'payments' => [['amount' => 100, 'payment_method_id' => $this->b['cash'], 'account_id' => null]],
        ]);

        $first = $this->postJson('/api/pos/exchange', $payload)->assertOk()->json();
        $second = $this->postJson('/api/pos/exchange', $payload)->assertOk()->json();

        $this->assertSame($first['exchange_id'], $second['exchange_id']);
        $this->assertSame(1, DB::table('sale_exchanges')->count());
        $this->assertSame(2, DB::table('sales')->count());
        $this->assertSame(1, DB::table('payment_sales')->where('sale_id', $first['id'])->count());
        $this->assertSame(3.0, $this->stockOf($this->new['product'], $this->new['variant'], $this->b['warehouse']));
        $this->assertSame(898.0, $this->drawerBalance());
    }

    public function test_difference_the_cashier_saw_must_match(): void
    {
        $this->setUpSale(null, 449);
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 449, 50))
            ->assertStatus(422)->assertJsonValidationErrors('expected_difference');
        $this->assertSame(0, DB::table('sale_exchanges')->count());
    }

    public function test_reason_is_required(): void
    {
        $this->setUpSale();
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 349, 0, ['reason' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_preview_returns_the_server_value(): void
    {
        $this->setUpSale();
        $this->postJson('/api/pos/exchange/preview', [
            'original_sale_id' => $this->saleId, 'warehouse_id' => $this->b['warehouse'],
            'returned' => [['sale_detail_id' => $this->detailId(), 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('return_total', 698);
    }

    public function test_sale_from_another_branch_needs_access_to_both(): void
    {
        $this->b = $this->retailBasics();
        $this->old = $this->stockedVariant($this->b['other'], $this->b['unit'], 5);
        $this->new = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 4);
        $manager = $this->signIn($this->owner());
        $this->openRegister($manager, $this->b['other'], 0);
        $this->postJson('/api/pos/create_pos', array_merge($this->posPayload($this->b, [$this->line($this->old, $this->b['unit'], 1)], 349,
            [['amount' => 349, 'payment_method_id' => $this->b['cash'], 'account_id' => null]]), ['warehouse_id' => $this->b['other']]))->assertOk();
        $this->saleId = $this->lastSaleId();

        // Branch cashier (POS warehouse only): refused, clearly.
        $cashier = $this->signIn($this->userWith(['Pos_view', 'Sales_add', 'Sales_view', 'Sale_Returns_add', 'payment_returns_add'], ['record_view' => 1]));
        DB::table('user_warehouse')->insert(['user_id' => $cashier->id, 'warehouse_id' => $this->b['warehouse']]);
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 349, 0))
            ->assertStatus(422)->assertJsonValidationErrors('original_sale_id');

        // With access to both branches: allowed; the piece comes back into the POS branch.
        DB::table('user_warehouse')->insert(['user_id' => $cashier->id, 'warehouse_id' => $this->b['other']]);
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 349, 0))->assertOk();
        $this->assertSame(4.0, $this->stockOf($this->old['product'], $this->old['variant'], $this->b['other']));
        $this->assertSame(1.0, $this->stockOf($this->old['product'], $this->old['variant'], $this->b['warehouse']));
    }

    public function test_cash_refund_is_capped_at_what_the_customer_paid_and_credit_needs_a_named_customer(): void
    {
        $this->b = $this->retailBasics();
        $this->old = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->new = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 4, 249);
        $this->user = $this->signIn($this->owner());
        $this->drawer = $this->openRegister($this->user, $this->b['warehouse'], 500);
        // Sale on credit (sale form, nothing paid).
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->old, $this->b['unit'], 1)], 349))->assertOk();
        $this->saleId = $this->lastSaleId();

        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'cash', 'refund_payment_method_id' => $this->b['cash']]))
            ->assertStatus(422)->assertJsonValidationErrors('refund_mode');

        // Walk-in (default) customer: no credit.
        DB::table('settings')->update(['client_id' => $this->b['client']]);
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'credit']))
            ->assertStatus(422)->assertJsonValidationErrors('refund_mode');

        DB::table('settings')->update(['client_id' => null]);
        $payload = $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'credit']);
        $this->postJson('/api/pos/exchange', $payload)->assertOk();
        $exchange = DB::table('sale_exchanges')->where('request_uuid', $payload['request_uuid'])->first();
        $this->assertSame('credit', $exchange->settlement);
        // Return keeps 100 due to the customer; drawer untouched.
        $this->assertDatabaseHas('sale_returns', ['id' => $exchange->sale_return_id, 'paid_amount' => 249, 'payment_statut' => 'partial']);
        $this->assertSame(500.0, $this->drawerBalance());
    }

    public function test_credit_needs_the_exchange_credit_permission(): void
    {
        $this->setUpSale(fn () => $this->userWith(['Pos_view', 'Sales_add', 'Sales_view', 'Sale_Returns_add'], ['record_view' => 1]), 249);
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'credit']))
            ->assertStatus(422)->assertJsonValidationErrors('refund_mode');
        $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 249, -100, ['refund_mode' => 'cash', 'refund_payment_method_id' => $this->b['cash']]))
            ->assertStatus(422)->assertJsonValidationErrors('refund_mode');
    }

    public function test_exchange_documents_cannot_be_deleted_alone(): void
    {
        $this->setUpSale();
        $res = $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 349, 0))->assertOk()->json();

        $this->deleteJson('/api/returns/sale/'.$res['sale_return_id'])->assertStatus(422);
        $this->deleteJson('/api/sales/'.$res['id'])->assertStatus(422);
        $this->assertDatabaseHas('sale_returns', ['id' => $res['sale_return_id'], 'deleted_at' => null]);
        $this->assertDatabaseHas('sales', ['id' => $res['id'], 'deleted_at' => null]);
    }

    public function test_receipt_carries_the_exchange(): void
    {
        $this->setUpSale(null, 449);
        $res = $this->postJson('/api/pos/exchange', $this->exchangePayload(1, 1, 449, 100, [
            'payments' => [['amount' => 100, 'payment_method_id' => $this->b['cash'], 'account_id' => null]],
        ]))->assertOk()->json();

        $receipt = $this->getJson('/api/sales_print_invoice/'.$res['id'])->assertOk()->json();
        $this->assertSame(349.0, (float) $receipt['exchange']['return_total']);
        $this->assertSame(100.0, (float) $receipt['exchange']['difference']);
        $this->assertCount(1, $receipt['exchange']['returned']);
    }

    public function test_new_pieces_above_the_role_discount_limit_need_a_manager(): void
    {
        $this->setUpSale(fn () => $this->userWith(['Pos_view', 'Sale_Returns_add', 'edit_product_sale']), 449);
        DB::table('roles')->where('id', $this->user->role_id)->update(['max_line_discount_pct' => 10]);
        $manager = $this->userWith(['discount_approve'], ['is_all_warehouses' => 1, 'approval_pin' => \Illuminate\Support\Facades\Hash::make('2468')]);
        $payload = $this->exchangePayload(1, 1, 380, 31, [ // 449 sold at 380: 15.37 % off
            'payments' => [['amount' => 31, 'payment_method_id' => $this->b['cash'], 'account_id' => null]],
        ]);

        $this->postJson('/api/pos/exchange', $payload)->assertStatus(422)->assertJsonValidationErrors('discount_approval');
        $this->assertSame(0, DB::table('sale_exchanges')->count());
        $this->assertSame('exchange', json_decode(DB::table('audit_logs')->where('action', 'discount.over_limit_refused')->value('meta'), true)['context']);

        $token = $this->postJson('/api/discount-approvals', ['approver_id' => $manager->id, 'pin' => '2468', 'line_pct' => 15.37, 'warehouse_id' => $this->b['warehouse']])
            ->assertOk()->json('token');
        $this->postJson('/api/pos/exchange', $payload + ['discount_approval_token' => $token])->assertOk();

        $exchange = DB::table('sale_exchanges')->where('request_uuid', $payload['request_uuid'])->first();
        $this->assertSame((int) $manager->id, (int) $exchange->approved_by);
        $this->assertSame((int) $manager->id, (int) DB::table('sales')->where('id', $exchange->new_sale_id)->value('discount_approved_by'));

        // Retry with the (now used) token: the same exchange, not a refusal.
        $this->postJson('/api/pos/exchange', $payload + ['discount_approval_token' => $token])->assertOk()->assertJsonPath('exchange_id', (int) $exchange->id);
    }
}
