<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-B: computed monthly payroll.
 *
 * November 2026 has 30 days and 4 Fridays: with a Saturday–Thursday shift
 * that is 26 working days, so a 5,200 salary is 200 a day.
 */
class HrPayrollRunTest extends FinanceTestCase
{
    use HrTestHelpers;

    private array $b;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->account = $this->account(20000);
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00'));
        $this->signIn($this->owner());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(array $attrs = []): array
    {
        return $this->employee($this->sixDayShift(), $attrs + ['basic_salary' => 5200, 'warehouse_id' => $this->b['warehouse']]);
    }

    /** Attendance on every working day of November except $skip (Y-m-d). */
    private function attend(array $hr, array $skip = [], array $late = []): void
    {
        foreach (CarbonPeriod::create('2026-11-01', '2026-11-30') as $day) {
            $d = $day->toDateString();
            if ($day->isFriday() || in_array($d, $skip, true)) {
                continue;
            }
            DB::table('attendances')->insert(['user_id' => DB::table('users')->value('id'), 'company_id' => $hr['company'],
                'employee_id' => $hr['employee'], 'date' => $d, 'clock_in' => '10:00', 'clock_in_ip' => '', 'clock_out' => '18:00',
                'clock_out_ip' => '', 'clock_in_out' => 0, 'late_time' => $late[$d] ?? '00:00', 'total_work' => '08:00']);
        }
    }

    private function newRun(?int $warehouseId = null): int
    {
        $this->postJson('/api/hr/payroll-runs', ['month' => '2026-11', 'warehouse_id' => $warehouseId])->assertOk();

        return (int) DB::table('payroll_runs')->latest('id')->value('id');
    }

    private function line(int $runId, int $employeeId)
    {
        return DB::table('payroll_run_lines')->where('payroll_run_id', $runId)->where('employee_id', $employeeId)->first();
    }

    private function pay(int $runId)
    {
        $this->postJson("/api/hr/payroll-runs/{$runId}/approve")->assertOk();

        return $this->postJson("/api/hr/payroll-runs/{$runId}/pay", ['date' => '2026-11-30', 'account_id' => $this->account,
            'payment_method_id' => $this->b['cash']], ['X-Locale' => 'ar']);
    }

    public function test_full_month_with_absence_leave_holiday_bonus_deduction_and_advance(): void
    {
        $this->hrSetting('absence_deduction', 1);
        $hr = $this->staff();
        $this->attend($hr, ['2026-11-03', '2026-11-04', '2026-11-10', '2026-11-12']);
        $type = DB::table('leave_types')->insertGetId(['title' => 'عارضة']);
        DB::table('leaves')->insert(['employee_id' => $hr['employee'], 'company_id' => $hr['company'], 'department_id' => $hr['department'],
            'leave_type_id' => $type, 'start_date' => '2026-11-10', 'end_date' => '2026-11-10', 'days' => 1, 'status' => 'approved']);
        DB::table('holidays')->insert(['title' => 'عيد', 'company_id' => $hr['company'], 'start_date' => '2026-11-12', 'end_date' => '2026-11-12']);
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'bonus', 'amount' => 300, 'reason' => 'تارجت'])->assertOk();
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'deduction', 'amount' => 100, 'reason' => 'تأخير'])->assertOk();
        $this->postJson('/api/hr/advances', ['employee_id' => $hr['employee'], 'date' => '2026-10-20', 'amount' => 3000, 'installments' => 3,
            'account_id' => $this->account, 'payment_method_id' => $this->b['cash']])->assertOk();
        $this->assertEquals(17000, $this->balanceOf($this->account));

        $run = $this->newRun();
        $line = $this->line($run, $hr['employee']);
        $this->assertSame(26, (int) $line->working_days);
        $this->assertSame(22, (int) $line->present_days);
        $this->assertSame(2, (int) $line->absent_days);
        $this->assertSame(1, (int) $line->leave_days);
        $this->assertSame(1, (int) $line->holiday_days);
        $this->assertEquals(400, $line->absence_deduction);
        $this->assertEquals(300, $line->bonuses);
        $this->assertEquals(100, $line->deductions);
        $this->assertEquals(1000, $line->advance_deduction);
        $this->assertEquals(4000, $line->net_pay); // 5200 − 400 + 300 − 100 − 1000

        $this->pay($run)->assertOk();

        // Cash: only the net pay leaves; the advance left in October.
        $this->assertEquals(13000, $this->balanceOf($this->account));
        $payroll = DB::table('payrolls')->where('payroll_run_line_id', $line->id)->first();
        $this->assertEquals(4000, $payroll->amount);
        // Expense: the month's earned salary (net + recovered advance), once.
        $expenses = DB::table('expenses')->whereNull('deleted_at')->where('source_type', 'payroll')->get();
        $this->assertCount(1, $expenses);
        $this->assertEquals(5000, $expenses[0]->amount);
        $this->assertSame($this->b['warehouse'], (int) $expenses[0]->warehouse_id);
        $advance = DB::table('employee_advances')->first();
        $this->assertEquals(1000, $advance->recovered_amount);
        $this->assertSame(1, DB::table('employee_advance_recoveries')->count());
        $this->assertSame('paid', DB::table('payroll_runs')->value('status'));
        $this->assertSame(2, DB::table('employee_adjustments')->whereNotNull('payroll_run_line_id')->count());
    }

    public function test_paying_twice_pays_once(): void
    {
        $hr = $this->staff();
        $run = $this->newRun();
        $this->pay($run)->assertOk();

        $this->postJson("/api/hr/payroll-runs/{$run}/pay", ['account_id' => $this->account, 'payment_method_id' => $this->b['cash']], ['X-Locale' => 'ar'])
            ->assertStatus(422)->assertJsonPath('errors.run.0', 'المسير ده اتصرف قبل كده.');

        $this->assertSame(1, DB::table('payrolls')->count());
        $this->assertSame(1, DB::table('expenses')->whereNull('deleted_at')->count());
        $this->assertEquals(14800, $this->balanceOf($this->account));
    }

    public function test_payslip_numbers_are_never_handed_out_twice(): void
    {
        $row = fn (string $ref) => ['user_id' => DB::table('users')->value('id'), 'Ref' => $ref, 'date' => '2026-10-31',
            'employee_id' => $this->staff()['employee'], 'amount' => 0, 'payment_status' => 'paid'];
        // PS_8 was written first by an older path; the newest row is PS_7.
        DB::table('payrolls')->insert($row('PS_8'));
        DB::table('payrolls')->insert($row('PS_7'));

        $service = app(\App\Services\Hr\PayrollPayoutService::class);

        $this->assertSame('PS_9', $service->nextRef());  // PS_8 is taken, skipped
        $this->assertSame('PS_10', $service->nextRef()); // a number taken once is not given again
    }

    public function test_absence_is_not_deducted_while_the_setting_is_off(): void
    {
        $hr = $this->staff(); // no attendance at all

        $line = $this->line($this->newRun(), $hr['employee']);

        $this->assertSame(26, (int) $line->absent_days);
        $this->assertEquals(0, $line->absence_deduction);
        $this->assertEquals(5200, $line->net_pay);
    }

    public function test_days_before_joining_are_unpaid(): void
    {
        $hr = $this->staff(['joining_date' => '2026-11-16']);
        $this->attend($hr);

        $line = $this->line($this->newRun(), $hr['employee']);

        // Nov 1–15 has 13 working days (Fridays 6 and 13 are off).
        $this->assertSame(13, (int) $line->not_employed_days);
        $this->assertEquals(2600, $line->not_employed_deduction);
        $this->assertEquals(2600, $line->net_pay);
    }

    public function test_future_days_of_the_current_month_are_not_absences(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00'));
        $this->hrSetting('absence_deduction', 1);
        $hr = $this->staff();

        $line = $this->line($this->newRun(), $hr['employee']);

        $this->assertSame(9, (int) $line->absent_days); // Nov 1–10 minus Friday 6
        $this->assertEquals(1800, $line->absence_deduction);
    }

    public function test_late_minutes_beyond_the_grace_are_deducted_at_the_minute_rate(): void
    {
        $this->hrSetting('late_deduction', 1);
        $this->hrSetting('late_grace_minutes', 10);
        $hr = $this->staff();
        $this->attend($hr, [], ['2026-11-02' => '00:40', '2026-11-03' => '00:05']);

        $line = $this->line($this->newRun(), $hr['employee']);

        $this->assertSame(30, (int) $line->late_minutes);
        $this->assertEquals(12.5, $line->late_deduction); // 30 × 200 / 480
    }

    public function test_an_installment_bigger_than_the_salary_is_capped_and_still_expensed(): void
    {
        $hr = $this->staff(['basic_salary' => 1000]);
        $this->attend($hr);
        $this->postJson('/api/hr/advances', ['employee_id' => $hr['employee'], 'date' => '2026-10-01', 'amount' => 3000,
            'installments' => 1, 'account_id' => $this->account])->assertOk();
        $run = $this->newRun();
        $line = $this->line($run, $hr['employee']);
        $this->assertEquals(1000, $line->advance_deduction);
        $this->assertEquals(0, $line->net_pay);

        $this->pay($run)->assertOk();

        $this->assertEquals(17000, $this->balanceOf($this->account)); // nothing more left the account
        $this->assertEquals(1000, DB::table('expenses')->where('source_type', 'payroll')->value('amount'));
        $this->assertEquals(2000, app(\App\Services\Hr\AdvanceService::class)->outstanding($hr['employee']));
    }

    public function test_review_edits_survive_recalculation_and_approval_locks_the_run(): void
    {
        $hr = $this->staff();
        $run = $this->newRun();
        $lineId = $this->line($run, $hr['employee'])->id;

        $this->putJson("/api/hr/payroll-lines/{$lineId}", ['manual_adjustment' => -200, 'note' => 'سلفة كاش من الدرج'])->assertOk();
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'bonus', 'amount' => 50, 'reason' => 'x'])->assertOk();
        $this->postJson("/api/hr/payroll-runs/{$run}/recalculate")->assertOk();

        $line = $this->line($run, $hr['employee']);
        $this->assertEquals(5200 + 50 - 200, $line->net_pay);
        $this->assertSame('سلفة كاش من الدرج', $line->note);

        $this->postJson("/api/hr/payroll-runs/{$run}/approve")->assertOk();
        $this->putJson("/api/hr/payroll-lines/{$lineId}", ['manual_adjustment' => 0])->assertStatus(422);
        $this->postJson("/api/hr/payroll-runs/{$run}/recalculate")->assertStatus(422);
        $this->deleteJson("/api/hr/payroll-runs/{$run}")->assertStatus(422);
        $this->postJson('/api/hr/adjustments', ['employee_id' => $hr['employee'], 'month' => '2026-11', 'type' => 'bonus', 'amount' => 50, 'reason' => 'late'])->assertStatus(422);

        $this->postJson("/api/hr/payroll-runs/{$run}/unapprove")->assertOk();
        $this->assertSame(0, DB::table('employee_adjustments')->whereNotNull('payroll_run_line_id')->count());
        $this->putJson("/api/hr/payroll-lines/{$lineId}", ['manual_adjustment' => 0])->assertOk();
    }

    public function test_an_advance_override_cannot_exceed_what_is_owed(): void
    {
        $hr = $this->staff();
        $this->postJson('/api/hr/advances', ['employee_id' => $hr['employee'], 'date' => '2026-10-01', 'amount' => 600, 'installments' => 3])->assertOk();
        $run = $this->newRun();
        $lineId = $this->line($run, $hr['employee'])->id;
        $this->assertEquals(200, $this->line($run, $hr['employee'])->advance_deduction);

        $this->putJson("/api/hr/payroll-lines/{$lineId}", ['advance_deduction' => 900])->assertStatus(422);
        $this->putJson("/api/hr/payroll-lines/{$lineId}", ['advance_deduction' => 0])->assertOk(); // skip this month
        $this->assertEquals(0, $this->line($run, $hr['employee'])->advance_deduction);
        $this->assertEquals(5200, $this->line($run, $hr['employee'])->net_pay);
    }

    public function test_an_employee_is_paid_by_one_run_per_month_only(): void
    {
        $here = $this->staff();
        $there = $this->staff(['warehouse_id' => $this->b['other']]);

        $branchRun = $this->newRun($this->b['warehouse']);
        $allRun = $this->newRun();
        $this->postJson('/api/hr/payroll-runs', ['month' => '2026-11', 'warehouse_id' => $this->b['warehouse']])->assertStatus(422);

        $this->assertNotNull($this->line($branchRun, $here['employee']));
        $this->assertNull($this->line($branchRun, $there['employee']));
        $this->assertNull($this->line($allRun, $here['employee']));
        $this->assertNotNull($this->line($allRun, $there['employee']));
    }

    public function test_a_salary_paid_by_a_run_cannot_be_changed_from_the_old_payroll_screen(): void
    {
        $hr = $this->staff();
        $run = $this->newRun();
        $this->pay($run)->assertOk();
        $payroll = DB::table('payrolls')->first();

        $this->putJson("/api/payroll/{$payroll->id}", ['date' => '2026-11-30', 'employee_id' => $hr['employee'], 'amount' => 1,
            'payment_method_id' => $this->b['cash']], ['X-Locale' => 'ar'])->assertStatus(422);
        $this->deleteJson("/api/payroll/{$payroll->id}")->assertStatus(422);

        $this->assertEquals(5200, DB::table('payrolls')->value('amount'));
        $this->assertEquals(5200, DB::table('expenses')->whereNull('deleted_at')->value('amount'));
    }

    public function test_the_payslip_carries_the_figures_and_needs_the_permission(): void
    {
        $hr = $this->staff();
        $run = $this->newRun();
        $lineId = $this->line($run, $hr['employee'])->id;

        $slip = $this->getJson("/api/hr/payroll-lines/{$lineId}/payslip")->assertOk()->json();
        $this->assertSame('2026-11', $slip['run']['month']);
        $this->assertEquals(5200, $slip['line']['net_pay']);

        $this->signIn($this->userWith(['payroll']));
        $this->getJson("/api/hr/payroll-lines/{$lineId}/payslip")->assertStatus(403);
        $this->postJson('/api/hr/payroll-runs', ['month' => '2026-12'])->assertStatus(403);
    }

    public function test_the_manual_payroll_screen_still_posts_one_expense(): void
    {
        $hr = $this->staff();

        $this->postJson('/api/payroll', ['date' => '2026-11-30', 'employee_id' => $hr['employee'], 'amount' => 4000,
            'payment_method_id' => $this->b['cash'], 'account_id' => $this->account])->assertOk();

        $this->assertEquals(16000, $this->balanceOf($this->account));
        $this->assertEquals(4000, DB::table('expenses')->where('source_type', 'payroll')->value('amount'));
        $this->assertNull(DB::table('payrolls')->value('payroll_run_line_id'));
    }
}
