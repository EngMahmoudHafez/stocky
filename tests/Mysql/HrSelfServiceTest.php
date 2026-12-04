<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-B: «حسابي» — an employee sees and acts on their own leave,
 * payslips and advances only. Nothing takes an employee id from the request.
 */
class HrSelfServiceTest extends FinanceTestCase
{
    use HrTestHelpers;

    private array $b;

    private array $me;

    private array $colleague;

    private int $leaveType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00')); // a Saturday
        $this->owner();
        $this->me = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse'], ['hr_self_service'], ['remaining_leave' => 5, 'basic_salary' => 5200]);
        $this->colleague = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse'], ['hr_self_service'], ['basic_salary' => 5200]);
        $this->leaveType = DB::table('leave_types')->insertGetId(['title' => 'اعتيادي']);
        $this->signIn($this->me['user']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function leaveFor(array $hr, string $status = 'pending'): int
    {
        return DB::table('leaves')->insertGetId(['employee_id' => $hr['employee'], 'company_id' => $hr['company'],
            'department_id' => $hr['department'], 'leave_type_id' => $this->leaveType, 'start_date' => '2026-12-10',
            'end_date' => '2026-12-10', 'days' => '1', 'status' => $status]);
    }

    public function test_request_a_leave_counts_working_days_and_is_always_pending(): void
    {
        // Thu 10 → Sun 13 Dec: Friday is off → 3 working days.
        $this->postJson('/api/hr/me/leaves', ['leave_type_id' => $this->leaveType, 'start_date' => '2026-12-10',
            'end_date' => '2026-12-13', 'reason' => 'سفر', 'status' => 'approved', 'employee_id' => $this->colleague['employee']])
            ->assertOk();

        $leave = DB::table('leaves')->latest('id')->first();
        $this->assertSame($this->me['employee'], (int) $leave->employee_id);
        $this->assertSame('pending', $leave->status);
        $this->assertSame('3', (string) $leave->days);
        $this->assertSame($this->me['company'], (int) $leave->company_id);
        // The balance only moves when HR approves.
        $this->assertSame(5, (int) DB::table('employees')->where('id', $this->me['employee'])->value('remaining_leave'));

        $rows = $this->getJson('/api/hr/me/leaves')->assertOk();
        $this->assertCount(1, $rows->json('leaves'));
        $this->assertSame(5, $rows->json('remaining_leave'));
    }

    public function test_a_leave_beyond_the_balance_including_pending_requests_is_refused(): void
    {
        $this->postJson('/api/hr/me/leaves', ['leave_type_id' => $this->leaveType, 'start_date' => '2026-12-12', 'end_date' => '2026-12-15'])
            ->assertOk(); // 4 days
        $this->postJson('/api/hr/me/leaves', ['leave_type_id' => $this->leaveType, 'start_date' => '2026-12-19', 'end_date' => '2026-12-20'],
            ['X-Locale' => 'ar'])
            ->assertStatus(422)->assertJsonPath('errors.start_date.0', __('hr.leave_insufficient', ['remaining' => 1], 'ar'));
        // A Friday only: no working day to take off.
        $this->postJson('/api/hr/me/leaves', ['leave_type_id' => $this->leaveType, 'start_date' => '2026-12-11', 'end_date' => '2026-12-11'],
            ['X-Locale' => 'ar'])
            ->assertStatus(422)->assertJsonPath('errors.start_date.0', __('hr.leave_no_working_days', [], 'ar'));
    }

    public function test_cancel_only_own_pending_leave(): void
    {
        $mine = $this->leaveFor($this->me);
        $approved = $this->leaveFor($this->me, 'approved');
        $theirs = $this->leaveFor($this->colleague);

        $this->deleteJson("/api/hr/me/leaves/{$theirs}")->assertNotFound();
        $this->assertNull(DB::table('leaves')->where('id', $theirs)->value('deleted_at'));
        $this->deleteJson("/api/hr/me/leaves/{$approved}", [], ['X-Locale' => 'ar'])
            ->assertStatus(422)->assertJsonPath('errors.leave.0', __('hr.leave_not_pending', [], 'ar'));
        $this->deleteJson("/api/hr/me/leaves/{$mine}")->assertOk();
        $this->assertNotNull(DB::table('leaves')->where('id', $mine)->value('deleted_at'));

        $ids = collect($this->getJson('/api/hr/me/leaves')->json('leaves'))->pluck('id')->all();
        $this->assertSame([$approved], $ids);
    }

    public function test_payslips_show_only_own_lines_of_approved_runs(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/hr/payroll-runs', ['month' => '2026-11'])->assertOk();
        $run = (int) DB::table('payroll_runs')->value('id');
        $mine = (int) DB::table('payroll_run_lines')->where('employee_id', $this->me['employee'])->value('id');
        $theirs = (int) DB::table('payroll_run_lines')->where('employee_id', $this->colleague['employee'])->value('id');

        $this->signIn($this->me['user']);
        // Draft: not visible yet.
        $this->assertCount(0, $this->getJson('/api/hr/me/payslips')->assertOk()->json('payslips'));
        $this->getJson("/api/hr/me/payslips/{$mine}")->assertNotFound();

        $this->signIn($this->owner());
        $this->postJson("/api/hr/payroll-runs/{$run}/approve")->assertOk();

        $this->signIn($this->me['user']);
        $list = $this->getJson('/api/hr/me/payslips')->assertOk()->json('payslips');
        $this->assertSame([$mine], array_column($list, 'id'));
        $this->getJson("/api/hr/me/payslips/{$mine}")->assertOk()->assertJsonPath('employee.id', $this->me['employee']);
        $this->getJson("/api/hr/me/payslips/{$theirs}")->assertNotFound();
        // And the HR payslip endpoint needs the HR permission.
        $this->getJson("/api/hr/payroll-lines/{$theirs}/payslip")->assertForbidden();
    }

    public function test_advances_show_own_with_remaining(): void
    {
        foreach ([[$this->me, 3000, 1000], [$this->colleague, 9000, 0]] as [$hr, $amount, $recovered]) {
            DB::table('employee_advances')->insert(['Ref' => uniqid('ADV'), 'employee_id' => $hr['employee'], 'date' => '2026-11-01',
                'amount' => $amount, 'installments' => 3, 'installment_amount' => $amount / 3, 'start_month' => '2026-12-01',
                'recovered_amount' => $recovered, 'status' => 'active', 'user_id' => $hr['user']->id]);
        }

        $res = $this->getJson('/api/hr/me/advances')->assertOk();
        $this->assertCount(1, $res->json('advances'));
        $this->assertEqualsWithDelta(2000, $res->json('advances.0.remaining'), 0.01);
        $this->assertEqualsWithDelta(2000, $res->json('outstanding'), 0.01);
    }

    public function test_profile_shows_own_target_progress_this_month(): void
    {
        DB::table('hr_targets')->insert(['month' => '2026-12-01', 'scope' => 'employee', 'employee_id' => $this->me['employee'],
            'scope_key' => 'e:'.$this->me['employee'], 'target_amount' => 10000]);
        DB::table('hr_targets')->insert(['month' => '2026-12-01', 'scope' => 'employee', 'employee_id' => $this->colleague['employee'],
            'scope_key' => 'e:'.$this->colleague['employee'], 'target_amount' => 10000]);
        DB::table('hr_targets')->insert(['month' => '2026-12-01', 'scope' => 'warehouse', 'warehouse_id' => $this->b['warehouse'],
            'scope_key' => 'w:'.$this->b['warehouse'], 'target_amount' => 20000]);
        $this->sale($this->b, [], ['user_id' => $this->me['user']->id, 'GrandTotal' => 2500, 'date' => '2026-12-03']);

        $targets = collect($this->getJson('/api/hr/me')->assertOk()->json('targets'))->keyBy('scope');
        $this->assertCount(2, $targets);
        $this->assertEqualsWithDelta(2500, $targets['employee']['achieved'], 0.01);
        $this->assertEqualsWithDelta(25.0, $targets['employee']['percent'], 0.01);
        // Branch progress as a percent only — no branch sales amounts.
        $this->assertEqualsWithDelta(12.5, $targets['warehouse']['percent'], 0.01);
        $this->assertArrayNotHasKey('achieved', $targets['warehouse']);
        $this->assertArrayNotHasKey('target', $targets['warehouse']);
    }

    public function test_a_login_without_an_employee_gets_not_linked(): void
    {
        $this->signIn($this->userWith(['hr_self_service']));
        foreach (['/api/hr/me/leaves', '/api/hr/me/payslips', '/api/hr/me/advances'] as $url) {
            $this->getJson($url)->assertNotFound();
        }
    }
}
