<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\Hr\AdvanceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B: advances leave the account once, post no expense, and plan their installments. */
class HrAdvancesTest extends FinanceTestCase
{
    use HrTestHelpers;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
    }

    private function advance(array $hr, array $attrs = [])
    {
        return $this->postJson('/api/hr/advances', $attrs + [
            'employee_id' => $hr['employee'], 'date' => '2026-11-10', 'amount' => 3000,
            'installments' => 3, 'reason' => 'ظروف عائلية', 'payment_method_id' => $this->b['cash'],
        ], ['X-Locale' => 'ar']);
    }

    public function test_paying_an_advance_moves_the_account_once_and_posts_no_expense(): void
    {
        $this->signIn($this->userWith(['hr_advances']));
        $hr = $this->employee();
        $account = $this->account(10000);

        $this->advance($hr, ['account_id' => $account])->assertOk()->assertJsonPath('Ref', fn ($r) => str_starts_with($r, 'ADV-'));

        $row = DB::table('employee_advances')->first();
        $this->assertEquals(1000, $row->installment_amount);
        $this->assertSame('2026-12-01', (string) $row->start_month); // first deduction: next month
        $this->assertSame('active', $row->status);
        $this->assertEquals(7000, $this->balanceOf($account));
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_an_installment_amount_gives_the_number_of_installments(): void
    {
        $this->signIn($this->userWith(['hr_advances']));
        $hr = $this->employee();

        $this->advance($hr, ['installments' => null, 'installment_amount' => 800, 'start_month' => '2026-11'])->assertOk();

        $row = DB::table('employee_advances')->first();
        $this->assertEquals(4, $row->installments);
        $this->assertSame('2026-11-01', (string) $row->start_month);
    }

    public function test_short_balance_and_open_drawer_accounts_are_refused(): void
    {
        $this->signIn($this->userWith(['hr_advances']));
        $hr = $this->employee();
        $poor = $this->account(500);
        $this->advance($hr, ['account_id' => $poor])->assertStatus(422)
            ->assertJsonPath('errors.account_id.0', 'رصيد الحساب مش كفاية لصرف المبلغ ده.');
        $this->assertEquals(500, $this->balanceOf($poor));

        $cashier = $this->userWith(['Pos_view']);
        $drawer = $this->account(10000, ['account_type' => 'cashier', 'cashier_id' => $cashier->id]);
        DB::table('cash_registers')->insert(['user_id' => $cashier->id, 'warehouse_id' => $this->b['warehouse'], 'account_id' => $drawer,
            'status' => 'open', 'opening_balance' => 0, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->advance($hr, ['account_id' => $drawer])->assertStatus(422);
        $this->assertEquals(10000, $this->balanceOf($drawer));
        $this->assertSame(0, DB::table('employee_advances')->count());
    }

    public function test_cancelling_returns_the_money_but_not_after_a_recovery(): void
    {
        $this->signIn($this->userWith(['hr_advances']));
        $hr = $this->employee();
        $account = $this->account(10000);
        $this->advance($hr, ['account_id' => $account])->assertOk();
        $id = DB::table('employee_advances')->value('id');

        $this->deleteJson("/api/hr/advances/{$id}")->assertOk();
        $this->assertEquals(10000, $this->balanceOf($account));
        $this->assertSame('cancelled', DB::table('employee_advances')->value('status'));
        $this->deleteJson("/api/hr/advances/{$id}")->assertOk(); // twice = once
        $this->assertEquals(10000, $this->balanceOf($account));

        $this->advance($hr, ['account_id' => $account])->assertOk();
        $second = DB::table('employee_advances')->max('id');
        app(AdvanceService::class)->recover($hr['employee'], 1000, 1, '2026-12-28');
        $this->deleteJson("/api/hr/advances/{$second}")->assertStatus(422);
        $this->assertEquals(7000, $this->balanceOf($account));
    }

    public function test_installments_due_take_the_rounding_cents_in_the_last_month(): void
    {
        $this->signIn($this->userWith(['hr_advances']));
        $hr = $this->employee();
        $this->advance($hr, ['amount' => 1000, 'installments' => 3])->assertOk();
        $service = app(AdvanceService::class);
        $id = DB::table('employee_advances')->value('id');

        $this->assertSame([], $service->dueFor($hr['employee'], Carbon::parse('2026-11-01'))); // starts December
        foreach ([333.33, 333.33, 333.34] as $i => $expected) {
            $due = $service->dueFor($hr['employee'], Carbon::parse('2026-12-01')->addMonths($i));
            $this->assertEqualsWithDelta($expected, $due[$id], 0.001);
            $service->recover($hr['employee'], $due[$id], 100 + $i, '2026-12-28');
        }

        $this->assertSame('settled', DB::table('employee_advances')->value('status'));
        $this->assertEquals(0, $service->outstanding($hr['employee']));
    }

    public function test_advances_need_their_permission(): void
    {
        $this->signIn($this->userWith(['payroll']));
        $hr = $this->employee();

        $this->advance($hr)->assertStatus(403);
        $this->getJson('/api/hr/advances')->assertStatus(403);
    }

    public function test_bonuses_and_deductions_are_kept_per_month_and_locked_once_in_a_run(): void
    {
        $this->signIn($this->userWith(['hr_adjustments']));
        $hr = $this->employee();

        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'bonus',
            'amount' => 250, 'reason' => 'مبيعات الجمعة البيضاء'])->assertOk();
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11-15', 'type' => 'deduction',
            'amount' => 100, 'reason' => 'كسر'])->assertOk();
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'gift',
            'amount' => 100, 'reason' => 'x'])->assertStatus(422);

        $rows = $this->getJson('/api/hr/adjustments?month=2026-11&limit=10&page=1')->assertOk()->json('adjustments');
        $this->assertCount(2, $rows);
        $this->assertSame(['2026-11-01'], array_values(array_unique(array_map(fn ($r) => substr($r['month'], 0, 10), $rows))));

        $id = DB::table('employee_adjustments')->where('type', 'bonus')->value('id');
        DB::table('employee_adjustments')->where('id', $id)->update(['payroll_run_line_id' => 1]);
        $this->deleteJson("/api/hr/adjustments/{$id}", [], ['X-Locale' => 'ar'])->assertStatus(422);
        $this->assertNull(DB::table('employee_adjustments')->where('id', $id)->value('deleted_at'));
    }
}
