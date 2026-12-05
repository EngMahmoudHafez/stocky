<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\CashRegister;
use App\Models\User;
use App\Services\CashRegisterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 7 cashier shift: paid-in / paid-out on the account-based drawer,
 * the optional counted opening float, and the X / Z shift report.
 */
class PosShiftTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
    }

    private function cashier(array $permissions = ['Pos_view']): User
    {
        $user = $this->userWith($permissions);
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $this->b['warehouse']]);

        return $user;
    }

    private function move(int $registerId, string $type, float $amount, array $extra = [])
    {
        return $this->postJson('/api/cash-registers/movements', $extra + ['register_id' => $registerId, 'type' => $type,
            'amount' => $amount, 'reason' => $type === 'in' ? 'فكة من الخزنة' : 'شاي وقهوة', 'note' => null, 'request_uuid' => (string) Str::uuid()]);
    }

    private function balance(int $accountId): float
    {
        return (float) DB::table('accounts')->where('id', $accountId)->value('balance');
    }

    private function expected(int $registerId): float
    {
        return app(CashRegisterService::class)->summary(CashRegister::findOrFail($registerId))['expected_cash'];
    }

    public function test_paid_in_and_paid_out_move_the_drawer_account_shift_totals_and_log_together(): void
    {
        $me = $this->signIn($this->cashier());
        $drawer = $this->openRegister($me, $this->b['warehouse'], 200);

        $this->move($drawer['register'], 'in', 150)->assertOk()->assertJsonPath('movement.type', 'in');
        $this->assertSame(350.0, $this->balance($drawer['account']));
        $this->assertSame(350.0, $this->expected($drawer['register']));

        $uuid = (string) Str::uuid();
        $this->move($drawer['register'], 'out', 75.5, ['request_uuid' => $uuid])->assertOk();
        // A double click with the same key posts nothing twice.
        $this->move($drawer['register'], 'out', 75.5, ['request_uuid' => $uuid])->assertOk();

        $this->assertSame(274.5, $this->balance($drawer['account']));
        $this->assertSame(274.5, $this->expected($drawer['register']));
        $register = CashRegister::findOrFail($drawer['register']);
        $this->assertSame(150.0, $register->cash_in);
        $this->assertSame(75.5, $register->cash_out);
        $this->assertSame(2, DB::table('cash_register_movements')->where('cash_register_id', $register->id)->count());
        $this->assertDatabaseHas('cash_register_movements', ['cash_register_id' => $register->id, 'type' => 'out', 'amount' => 75.5,
            'reason' => 'شاي وقهوة', 'user_id' => $me->id, 'account_id' => $drawer['account'], 'kind' => 'manual']);
    }

    public function test_paid_out_above_expected_cash_is_refused_and_nothing_moves(): void
    {
        $me = $this->signIn($this->cashier());
        $drawer = $this->openRegister($me, $this->b['warehouse'], 100);

        $this->move($drawer['register'], 'out', 100.01)->assertStatus(422)->assertJsonValidationErrors('cash_register');
        $this->move($drawer['register'], 'in', 0)->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(100.0, $this->balance($drawer['account']));
        $this->assertSame(0.0, (float) CashRegister::findOrFail($drawer['register'])->cash_out);
        $this->assertSame(0, DB::table('cash_register_movements')->count());
        $this->move($drawer['register'], 'out', 100)->assertOk();
        $this->assertSame(0.0, $this->balance($drawer['account']));
    }

    public function test_a_closed_shift_takes_no_movement(): void
    {
        $me = $this->signIn($this->cashier());
        $drawer = $this->openRegister($me, $this->b['warehouse'], 100);
        $this->postJson('/api/cash-registers/close-shift', ['register_id' => $drawer['register'], 'counted_cash' => 100])->assertOk();

        $this->move($drawer['register'], 'in', 10)->assertStatus(422)->assertJsonValidationErrors('cash_register');
        $this->assertSame(100.0, $this->balance($drawer['account']));
        $this->assertSame(0, DB::table('cash_register_movements')->count());
    }

    public function test_a_cashier_cannot_move_cash_on_another_cashiers_shift(): void
    {
        $other = $this->cashier();
        $drawer = $this->openRegister($other, $this->b['warehouse'], 300);
        $this->signIn($this->cashier());

        $this->move($drawer['register'], 'out', 50)->assertForbidden();
        $this->getJson("/api/cash-registers/{$drawer['register']}/report")->assertForbidden();

        $this->assertSame(300.0, $this->balance($drawer['account']));
        $this->assertSame(0, DB::table('cash_register_movements')->count());
    }

    public function test_a_treasury_manager_can_post_on_a_cashiers_shift_and_is_recorded_as_the_poster(): void
    {
        $cashier = $this->cashier();
        $drawer = $this->openRegister($cashier, $this->b['warehouse'], 100);
        $owner = $this->signIn($this->owner());

        $this->move($drawer['register'], 'in', 40)->assertOk();

        $this->assertSame(140.0, $this->balance($drawer['account']));
        $this->assertDatabaseHas('cash_register_movements', ['cash_register_id' => $drawer['register'], 'user_id' => $owner->id, 'type' => 'in']);
    }

    public function test_a_counted_opening_above_the_balance_posts_a_paid_in_gap(): void
    {
        $me = $this->signIn($this->cashier());
        $account = DB::table('accounts')->insertGetId(['account_num' => uniqid('D'), 'account_name' => 'درج', 'initial_balance' => 300,
            'balance' => 300, 'account_type' => 'cashier', 'cashier_id' => $me->id]);

        $id = $this->postJson('/api/cash-registers/open', ['warehouse_id' => $this->b['warehouse'], 'account_id' => $account,
            'opening_balance' => 300, 'counted_opening' => 315.25])->assertOk()->json('register.id');

        $this->assertSame(315.25, $this->balance($account));
        $this->assertSame(315.25, $this->expected($id));
        $this->assertSame(15.25, CashRegister::findOrFail($id)->cash_in);
        $this->assertDatabaseHas('cash_register_movements', ['cash_register_id' => $id, 'type' => 'in', 'kind' => 'opening_count', 'amount' => 15.25]);
    }

    public function test_the_old_cash_move_and_close_routes_are_gone(): void
    {
        $me = $this->signIn($this->cashier());
        $drawer = $this->openRegister($me, $this->b['warehouse'], 100);

        $this->postJson('/api/cash-registers/cash-move', ['register_id' => $drawer['register'], 'type' => 'in', 'amount' => 5])->assertNotFound();
        $this->postJson('/api/cash-registers/close', ['register_id' => $drawer['register'], 'counted_cash' => 100])->assertNotFound();
    }

    public function test_a_counted_opening_float_logs_the_gap_and_keeps_the_account_equal_to_expected_cash(): void
    {
        $me = $this->signIn($this->cashier());
        $account = DB::table('accounts')->insertGetId(['account_num' => uniqid('D'), 'account_name' => 'درج', 'initial_balance' => 500,
            'balance' => 500, 'account_type' => 'cashier', 'cashier_id' => $me->id]);

        // The opening amount must still match the books (stale-screen guard)…
        $this->postJson('/api/cash-registers/open', ['warehouse_id' => $this->b['warehouse'], 'account_id' => $account,
            'opening_balance' => 450, 'counted_opening' => 450])->assertStatus(422);

        // …and the counted cash is a separate field: 20 short.
        $id = $this->postJson('/api/cash-registers/open', ['warehouse_id' => $this->b['warehouse'], 'account_id' => $account,
            'opening_balance' => 500, 'counted_opening' => 480])->assertOk()->json('register.id');

        $register = CashRegister::findOrFail($id);
        $this->assertSame(500.0, $register->opening_balance);
        $this->assertSame(20.0, $register->cash_out);
        $this->assertSame(480.0, $this->balance($account));
        $this->assertSame(480.0, $this->expected($id));
        $this->assertDatabaseHas('cash_register_movements', ['cash_register_id' => $id, 'type' => 'out', 'kind' => 'opening_count', 'amount' => 20]);

        $report = $this->getJson("/api/cash-registers/{$id}/report")->assertOk()->json('report');
        $this->assertSame(-20.0, (float) $report['cash']['opening_count_gap']);
        $this->assertSame(0.0, (float) $report['cash']['paid_out']);
        $this->assertSame(0.0, (float) $report['cash']['other_out']);
    }

    public function test_x_report_then_z_report_add_up_sales_returns_movements_and_handovers(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $treasurer = $this->owner();
        $treasury = DB::table('accounts')->insertGetId(['account_num' => uniqid('T'), 'account_name' => 'الخزنة', 'initial_balance' => 0,
            'balance' => 0, 'account_type' => 'treasury']);
        $me = $this->signIn($this->cashier(['Pos_view', 'Sales_add', 'Sales_view', 'Sale_Returns_add', 'payment_returns_add']));
        $drawer = $this->openRegister($me, $this->b['warehouse'], 100);

        // Cash sale 2 × 349 and a card sale 1 × 349.
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($item, $this->b['unit'], 2)], 698,
            [['amount' => 698, 'payment_method_id' => $this->b['cash'], 'account_id' => null]]))->assertOk();
        $cashSale = $this->lastSaleId();
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($item, $this->b['unit'], 1)], 349,
            [$this->cardPayment($this->b, 349)]))->assertOk();

        // Return one piece of the cash sale, refunded in cash.
        $return = $this->postJson('/api/returns/sale', [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $cashSale, 'warehouse_id' => $this->b['warehouse'],
            'statut' => 'received', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($item, $this->b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ])->assertOk()->json();
        $this->postJson('/api/payment/returns_sale', ['sale_return_id' => $return['id'], 'date' => now()->toDateString(), 'montant' => 349,
            'change' => 0, 'payment_method_id' => $this->b['cash'], 'account_id' => null, 'notes' => ''])->assertOk();

        $this->move($drawer['register'], 'in', 50)->assertOk();
        $this->move($drawer['register'], 'out', 20)->assertOk();
        $this->postJson('/api/cash-registers/handover', ['register_id' => $drawer['register'], 'to_account_id' => $treasury,
            'receiver_id' => $treasurer->id, 'amount' => 300, 'request_uuid' => (string) Str::uuid()])->assertOk();

        // 100 + 698 − 349 + 50 − 20 − 300
        $expected = 179.0;
        $x = $this->getJson("/api/cash-registers/{$drawer['register']}/report")->assertOk()->json('report');
        $this->assertSame('X', $x['type']);
        $this->assertSame(2, $x['sales']['count']);
        $this->assertSame(1047.0, (float) $x['sales']['total']);
        $this->assertSame(1, $x['returns']['count']);
        $methods = collect($x['sales']['by_method'])->keyBy('payment_method_id');
        $this->assertSame(698.0, (float) $methods[$this->b['cash']]['total']);
        $this->assertTrue($methods[$this->b['cash']]['is_cash']);
        $this->assertSame(349.0, (float) $methods[$this->b['card']]['total']);
        $this->assertFalse($methods[$this->b['card']]['is_cash']);
        $this->assertSame(349.0, (float) collect($x['returns']['by_method'])->firstWhere('payment_method_id', $this->b['cash'])['total']);
        // The cash line of the breakdown is the same number the drawer summary uses.
        $this->assertSame((float) $methods[$this->b['cash']]['total'], (float) $x['cash']['cash_sales']);
        $this->assertCount(2, $x['movements']);
        $this->assertCount(1, $x['handovers']);
        $this->assertEquals(['opening' => 100.0, 'cash_sales' => 698.0, 'cash_refunds' => 349.0, 'paid_in' => 50.0, 'paid_out' => 20.0,
            'handovers' => 300.0, 'other_in' => 0.0, 'other_out' => 0.0, 'expected' => $expected],
            collect($x['cash'])->only(['opening', 'cash_sales', 'cash_refunds', 'paid_in', 'paid_out', 'handovers', 'other_in', 'other_out', 'expected'])->map(fn ($v) => (float) $v)->all());
        $this->assertNull($x['cash']['counted']);
        $this->assertSame($expected, $this->balance($drawer['account']));

        $this->postJson('/api/cash-registers/close-shift', ['register_id' => $drawer['register'], 'counted_cash' => 170])->assertOk();

        $z = $this->getJson("/api/cash-registers/{$drawer['register']}/report")->assertOk()->json('report');
        $this->assertSame('Z', $z['type']);
        $this->assertNotNull($z['register']['closed_at']);
        $this->assertSame($expected, (float) $z['cash']['expected']);
        $this->assertSame(170.0, (float) $z['cash']['counted']);
        $this->assertSame(-9.0, (float) $z['cash']['difference']);
        $this->assertSame(698.0, (float) $z['cash']['cash_sales']);
        $this->assertSame(1047.0, (float) $z['sales']['total']);
    }
}
