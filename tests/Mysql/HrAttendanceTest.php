<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Manual attendance entry against the employee's office shift. */
class HrAttendanceTest extends FinanceTestCase
{
    private string $monday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->retailBasics();
        $this->signIn($this->owner());
        $this->monday = now()->startOfWeek()->subWeek()->toDateString(); // a Monday
    }

    private function record(array $hr, string $in, string $out, ?string $date = null)
    {
        return $this->postJson('/api/attendances', ['company_id' => $hr['company'], 'employee_id' => $hr['employee'],
            'date' => $date ?? $this->monday, 'clock_in' => $in, 'clock_out' => $out]);
    }

    private function last()
    {
        return DB::table('attendances')->latest('id')->first();
    }

    public function test_a_shift_stored_as_plain_hh_mm_is_understood(): void
    {
        $hr = $this->employee(['monday' => ['11:00', '19:00']]);

        $this->record($hr, '11:20', '19:00')->assertOk()->assertJson(['success' => true]);

        $row = $this->last();
        $this->assertSame('00:20', $row->late_time);
        $this->assertSame('07:40', $row->total_work);
    }

    public function test_a_shift_stored_with_an_am_pm_suffix_keeps_its_afternoon_end(): void
    {
        $hr = $this->employee(['monday' => ['09:00AM', '17:00PM']]);

        $this->record($hr, '09:00', '16:30')->assertOk();

        $this->assertSame('00:30', $this->last()->depart_early);
    }

    public function test_an_early_clock_in_is_kept_as_entered(): void
    {
        $hr = $this->employee(['monday' => ['11:00', '19:00']]);

        $this->record($hr, '10:30', '19:00')->assertOk();

        $row = $this->last();
        $this->assertSame('10:30', $row->clock_in);
        $this->assertSame('00:00', $row->late_time);
        $this->assertSame('08:30', $row->total_work);
    }

    public function test_an_overnight_shift_counts_hours_across_midnight(): void
    {
        $hr = $this->employee(['monday' => ['22:00', '06:00']]);

        $this->record($hr, '22:00', '07:00')->assertOk();

        $row = $this->last();
        $this->assertSame('09:00', $row->total_work);
        $this->assertSame('01:00', $row->overtime);
    }

    public function test_work_on_a_day_off_is_saved_without_late_or_early(): void
    {
        $hr = $this->employee(['tuesday' => ['11:00', '19:00']]); // Monday is off

        $this->record($hr, '12:00', '15:00')->assertOk();

        $row = $this->last();
        $this->assertSame('03:00', $row->total_work);
        $this->assertSame('00:00', $row->late_time);
        $this->assertSame(1, DB::table('attendances')->count());
    }

    public function test_an_unreadable_time_is_a_validation_error_not_a_silent_success(): void
    {
        $hr = $this->employee(['monday' => ['11:00', '19:00']]);

        $this->record($hr, 'soon', '19:00')->assertStatus(422);
        $this->assertSame(0, DB::table('attendances')->count());
    }

    public function test_the_same_employee_cannot_be_recorded_twice_on_one_day(): void
    {
        $hr = $this->employee(['monday' => ['11:00', '19:00']]);
        $this->record($hr, '11:00', '19:00')->assertOk();

        $this->record($hr, '11:00', '19:00')->assertStatus(422);
        $this->assertSame(1, DB::table('attendances')->count());
    }

    public function test_the_clock_in_ip_is_recorded(): void
    {
        $hr = $this->employee(['monday' => ['11:00', '19:00']]);

        $this->record($hr, '11:00', '19:00')->assertOk();

        $this->assertSame('127.0.0.1', $this->last()->clock_in_ip);
    }
}
