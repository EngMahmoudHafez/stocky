<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Leave length counts working days of the employee's shift, across month boundaries. */
class HrLeaveTest extends FinanceTestCase
{
    private function request(array $hr, string $start, string $end, string $status = 'approved')
    {
        $type = DB::table('leave_types')->insertGetId(['title' => 'سنوية']);

        return $this->postJson('/api/leave', ['employee_id' => $hr['employee'], 'company_id' => $hr['company'],
            'department_id' => $hr['department'], 'leave_type_id' => $type, 'start_date' => $start, 'end_date' => $end,
            'status' => $status, 'reason' => '']);
    }

    private function sixDayShift(): array
    {
        $days = [];
        foreach (['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'] as $d) {
            $days[$d] = ['11:00', '19:00'];
        }

        return $days; // Friday off
    }

    public function test_a_leave_spanning_months_counts_every_working_day(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee($this->sixDayShift(), ['remaining_leave' => 60]);

        // 2026-01-20 (Tue) … 2026-03-02 (Mon): 42 calendar days, 6 Fridays.
        $this->request($hr, '2026-01-20', '2026-03-02')->assertOk()->assertJson(['isvalid' => true]);

        $this->assertEquals(36, DB::table('leaves')->value('days'));
        $this->assertEquals(24, DB::table('employees')->where('id', $hr['employee'])->value('remaining_leave'));
    }

    public function test_the_weekly_day_off_is_not_counted(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee($this->sixDayShift());

        // Thu 2026-01-01 … Sat 2026-01-03: Friday is off.
        $this->request($hr, '2026-01-01', '2026-01-03')->assertOk();

        $this->assertEquals(2, DB::table('leaves')->value('days'));
    }
}
