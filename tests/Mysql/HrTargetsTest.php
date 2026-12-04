<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-B: monthly sales targets on net sales (VAT, shipping and
 * returns excluded, as in ProfitService), and their bonus in the payroll run.
 */
class HrTargetsTest extends FinanceTestCase
{
    use HrTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 100);
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00'));
        $this->signIn($this->owner());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A November sale of $net + 14% VAT + 50 shipping. */
    private function novSale(float $net, array $attrs = []): int
    {
        return $this->sale($this->b, [[$this->item['product'], $this->item['variant'], 1, $net]],
            $attrs + ['date' => '2026-11-10', 'TaxNet' => round($net * 0.14, 2), 'shipping' => 50]);
    }

    private function target(array $data)
    {
        return $this->postJson('/api/hr/targets', $data + ['month' => '2026-11'], ['X-Locale' => 'ar']);
    }

    private function dashboard(): array
    {
        return $this->getJson('/api/hr/targets?month=2026-11')->assertOk()->json('targets');
    }

    public function test_seller_achievement_counts_net_sales_credited_like_commissions_minus_returns(): void
    {
        $seller = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse']);
        $other = $this->userWith([]);
        $agent = DB::table('sales_agents')->insertGetId(['name' => 'مندوب', 'is_active' => 1, 'user_id' => $seller['user']->id]);

        $this->novSale(4000, ['user_id' => $seller['user']->id]);                         // own sale, no agent
        $this->novSale(3000, ['user_id' => $other->id, 'sales_agent_id' => $agent]);       // rung by someone else for him
        $this->novSale(9000, ['user_id' => $seller['user']->id, 'sales_agent_id' =>
            DB::table('sales_agents')->insertGetId(['name' => 'غيره', 'is_active' => 1])]); // credited to another agent
        $this->novSale(5000, ['user_id' => $seller['user']->id, 'statut' => 'pending']);   // not completed
        $this->novSale(5000, ['user_id' => $seller['user']->id, 'date' => '2026-10-31']); // other month
        $returned = $this->novSale(1000, ['user_id' => $seller['user']->id]);
        $this->saleReturn($this->b, $returned, [[$this->item['product'], $this->item['variant'], 1, 600]],
            ['date' => '2026-11-20', 'user_id' => $other->id]);

        $this->target(['scope' => 'employee', 'employee_id' => $seller['employee'], 'target_amount' => 10000])->assertOk();

        $row = $this->dashboard()[0];
        $this->assertEqualsWithDelta(4000 + 3000 + 1000 - 600, $row['achieved'], 0.01);
        $this->assertEqualsWithDelta(74.0, $row['percent'], 0.01);
        $this->assertEqualsWithDelta(2600, $row['remaining'], 0.01);
        $this->assertFalse($row['reached']);
    }

    public function test_branch_achievement_uses_the_warehouse(): void
    {
        $this->novSale(6000);
        $this->novSale(2000, ['warehouse_id' => $this->b['other']]);
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'], 'target_amount' => 5000])->assertOk();

        $row = $this->dashboard()[0];
        $this->assertEqualsWithDelta(6000, $row['achieved'], 0.01);
        $this->assertEqualsWithDelta(120.0, $row['percent'], 0.01);
    }

    public function test_one_target_per_seller_per_month_and_branch_bonus_must_be_fixed(): void
    {
        $seller = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse']);
        $this->target(['scope' => 'employee', 'employee_id' => $seller['employee'], 'target_amount' => 10000])->assertOk();
        $this->target(['scope' => 'employee', 'employee_id' => $seller['employee'], 'target_amount' => 8000])
            ->assertStatus(422)->assertJsonPath('errors.month.0', __('hr.target_exists', [], 'ar'));
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'], 'target_amount' => 8000,
            'bonus_threshold_percent' => 100, 'bonus_type' => 'percent', 'bonus_value' => 1])
            ->assertStatus(422)->assertJsonPath('errors.bonus_type.0', __('hr.target_percent_branch', [], 'ar'));

        // Deleting frees the slot.
        $id = DB::table('hr_targets')->value('id');
        $this->deleteJson("/api/hr/targets/{$id}")->assertOk();
        $this->target(['scope' => 'employee', 'employee_id' => $seller['employee'], 'target_amount' => 8000])->assertOk();
        $this->assertCount(1, $this->dashboard());
    }

    public function test_reached_targets_add_a_bonus_to_the_payroll_run(): void
    {
        $seller = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse'], ['hr_self_service'], ['basic_salary' => 5200]);
        $colleague = $this->employee($this->sixDayShift(), ['basic_salary' => 5200, 'warehouse_id' => $this->b['warehouse']]);
        $elsewhere = $this->employee($this->sixDayShift(), ['basic_salary' => 5200, 'warehouse_id' => $this->b['other']]);
        foreach ([$seller, $colleague, $elsewhere] as $hr) {
            $this->attendAll($hr);
        }
        $this->novSale(12000, ['user_id' => $seller['user']->id]);

        // Seller: 2% of achieved net sales once 100% is reached → 240.
        $this->target(['scope' => 'employee', 'employee_id' => $seller['employee'], 'target_amount' => 10000,
            'bonus_threshold_percent' => 100, 'bonus_type' => 'percent', 'bonus_value' => 2])->assertOk();
        // Branch: 300 each once 90% is reached.
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'], 'target_amount' => 13000,
            'bonus_threshold_percent' => 90, 'bonus_type' => 'fixed', 'bonus_value' => 300])->assertOk();
        // Other branch: missed (0 of 1000) → nothing.
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['other'], 'target_amount' => 1000,
            'bonus_threshold_percent' => 100, 'bonus_type' => 'fixed', 'bonus_value' => 500])->assertOk();

        $this->postJson('/api/hr/payroll-runs', ['month' => '2026-11'])->assertOk();
        $run = (int) DB::table('payroll_runs')->value('id');
        $line = fn ($hr) => DB::table('payroll_run_lines')->where('payroll_run_id', $run)->where('employee_id', $hr['employee'])->first();

        $this->assertEqualsWithDelta(540, $line($seller)->target_bonus, 0.01);
        $this->assertEqualsWithDelta(5740, $line($seller)->net_pay, 0.01);
        $this->assertEqualsWithDelta(300, $line($colleague)->target_bonus, 0.01);
        $this->assertEqualsWithDelta(0, $line($elsewhere)->target_bonus, 0.01);
        $this->assertCount(2, json_decode($line($seller)->details, true)['targets']);

        // The payslip lists the target bonus.
        $slip = $this->getJson('/api/hr/payroll-lines/'.$line($seller)->id.'/payslip')->assertOk();
        $this->assertEqualsWithDelta(540, $slip->json('line.target_bonus'), 0.01);
    }

    public function test_just_under_the_threshold_earns_no_bonus_even_when_the_percent_rounds_up(): void
    {
        $this->novSale(9996); // 99.96% shows as 100.0%
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'], 'target_amount' => 10000,
            'bonus_threshold_percent' => 100, 'bonus_type' => 'fixed', 'bonus_value' => 500])->assertOk();

        $row = $this->dashboard()[0];
        $this->assertFalse($row['reached']);
        $this->assertEqualsWithDelta(0, $row['bonus'], 0.01);
        $this->assertEqualsWithDelta(99.9, $row['percent'], 0.001);

        $this->novSale(4);
        $this->assertTrue($this->dashboard()[0]['reached']);
    }

    public function test_targets_need_the_permission_and_are_limited_to_visible_branches(): void
    {
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'], 'target_amount' => 1000])->assertOk();
        $this->target(['scope' => 'warehouse', 'warehouse_id' => $this->b['other'], 'target_amount' => 1000])->assertOk();

        $this->signIn($this->userWith(['hr_self_service']));
        $this->getJson('/api/hr/targets?month=2026-11')->assertForbidden();

        $manager = $this->userWith(['hr_targets'], ['is_all_warehouses' => 0]);
        $this->assignWarehouses($manager->id, [$this->b['warehouse']]);
        $this->signIn($manager);
        $rows = $this->dashboard();
        $this->assertCount(1, $rows);
        $this->assertSame($this->b['warehouse'], $rows[0]['warehouse_id']);
    }

    private function attendAll(array $hr): void
    {
        foreach (CarbonPeriod::create('2026-11-01', '2026-11-30') as $day) {
            if ($day->isFriday()) {
                continue;
            }
            DB::table('attendances')->insert(['user_id' => DB::table('users')->value('id'), 'company_id' => $hr['company'],
                'employee_id' => $hr['employee'], 'date' => $day->toDateString(), 'clock_in' => '10:00', 'clock_in_ip' => '',
                'clock_out' => '18:00', 'clock_out_ip' => '', 'clock_in_out' => 0, 'late_time' => '00:00', 'total_work' => '08:00']);
        }
    }
}
