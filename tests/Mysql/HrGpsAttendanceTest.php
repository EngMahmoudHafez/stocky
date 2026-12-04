<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B: clock-in/out from the browser, checked against the branch location. */
class HrGpsAttendanceTest extends FinanceTestCase
{
    use HrTestHelpers;

    private const LAT = 30.0444;

    private const LNG = 31.2357;

    private array $b;

    private array $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->hr = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse']);
        $this->locateBranch($this->b['warehouse'], self::LAT, self::LNG, 100);
        Carbon::setTestNow(Carbon::parse('2026-11-07 10:15:00')); // a Saturday
        $this->signIn($this->hr['user']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clock(?float $lat, ?float $lng, ?float $accuracy = 10)
    {
        return $this->postJson('/api/hr/me/clock', array_filter(['lat' => $lat, 'lng' => $lng, 'accuracy' => $accuracy], fn ($v) => $v !== null),
            ['X-Locale' => 'ar']);
    }

    private function row()
    {
        return DB::table('attendances')->where('employee_id', $this->hr['employee'])->latest('id')->first();
    }

    public function test_haversine_distance_is_in_metres(): void
    {
        $d = \App\Services\Hr\AttendanceClockService::distance(self::LAT, self::LNG, self::LAT + 0.001, self::LNG);
        $this->assertEqualsWithDelta(111.2, $d, 0.5);
    }

    public function test_inside_the_radius_clocks_in_and_stores_the_position(): void
    {
        $this->hrSetting('gps_enforced', 1);

        $this->clock(self::LAT + 0.0003, self::LNG)->assertOk()->assertJson(['action' => 'in']);

        $row = $this->row();
        $this->assertSame('10:15', $row->clock_in);
        $this->assertSame('00:15', $row->late_time);
        $this->assertSame(1, (int) $row->clock_in_out);
        $this->assertSame($this->b['warehouse'], (int) $row->warehouse_id);
        $this->assertEqualsWithDelta(33.4, (float) $row->clock_in_distance, 1);
        $this->assertEqualsWithDelta(self::LAT + 0.0003, (float) $row->clock_in_lat, 0.0000001);
    }

    public function test_outside_the_radius_is_refused_with_an_arabic_message(): void
    {
        $this->hrSetting('gps_enforced', 1);

        $response = $this->clock(self::LAT + 0.003, self::LNG)->assertStatus(422);

        $this->assertStringContainsString('بعيد عن فرع', $response->json('errors.location.0'));
        $this->assertNull($this->row());
    }

    public function test_gps_accuracy_widens_the_radius_only_up_to_the_cap(): void
    {
        $this->hrSetting('gps_enforced', 1);
        // ~133 m away, radius 100: accuracy 40 lets it in, accuracy 500 is capped at 50 → still in;
        $this->clock(self::LAT + 0.0012, self::LNG, 40)->assertOk();
        DB::table('attendances')->delete();
        // ~178 m away: 100 + cap 50 is not enough whatever the accuracy.
        $this->clock(self::LAT + 0.0016, self::LNG, 500)->assertStatus(422);
    }

    public function test_enforcement_off_accepts_any_position_and_keeps_it(): void
    {
        $this->hrSetting('gps_enforced', 0);

        $this->clock(self::LAT + 0.05, self::LNG)->assertOk();

        $this->assertGreaterThan(5000, (float) $this->row()->clock_in_distance);
    }

    public function test_enforcement_off_accepts_a_missing_position(): void
    {
        $this->clock(null, null, null)->assertOk();

        $this->assertNull($this->row()->clock_in_lat);
    }

    public function test_missing_position_is_refused_when_enforced(): void
    {
        $this->hrSetting('gps_enforced', 1);

        $response = $this->clock(null, null, null)->assertStatus(422);

        $this->assertStringContainsString('تسمح للمتصفح', $response->json('errors.location.0'));
    }

    public function test_enforced_without_a_branch_or_branch_location_is_refused(): void
    {
        $this->hrSetting('gps_enforced', 1);
        DB::table('warehouses')->where('id', $this->b['warehouse'])->update(['latitude' => null, 'longitude' => null]);
        $this->clock(self::LAT, self::LNG)->assertStatus(422)->assertJsonPath('errors.location.0', fn ($m) => str_contains($m, 'ملوش موقع'));

        DB::table('employees')->where('id', $this->hr['employee'])->update(['warehouse_id' => null]);
        $this->clock(self::LAT, self::LNG)->assertStatus(422)->assertJsonPath('errors.location.0', fn ($m) => str_contains($m, 'مش مربوط بفرع'));
    }

    public function test_second_press_clocks_out_and_computes_overtime(): void
    {
        $this->hrSetting('gps_enforced', 1);
        $this->clock(self::LAT, self::LNG)->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-07 18:30:00'));

        $this->clock(self::LAT, self::LNG + 0.0002)->assertOk()->assertJson(['action' => 'out']);

        $row = $this->row();
        $this->assertSame('18:30', $row->clock_out);
        $this->assertSame('08:15', $row->total_work);
        $this->assertSame('00:30', $row->overtime);
        $this->assertSame(0, (int) $row->clock_in_out);
        $this->assertNotNull($row->clock_out_lat);
        $this->assertSame(1, DB::table('attendances')->count());
    }

    public function test_clock_out_after_midnight_closes_yesterdays_row(): void
    {
        $this->clock(self::LAT, self::LNG)->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-11-08 01:00:00'));

        $this->clock(self::LAT, self::LNG)->assertOk()->assertJson(['action' => 'out']);

        $row = $this->row();
        $this->assertSame('2026-11-07', (string) $row->date);
        $this->assertSame('14:45', $row->total_work);
    }

    public function test_a_third_press_the_same_day_is_refused(): void
    {
        $this->clock(self::LAT, self::LNG)->assertOk();
        $this->clock(self::LAT, self::LNG)->assertOk();

        $this->clock(self::LAT, self::LNG)->assertStatus(422);
        $this->assertSame(1, DB::table('attendances')->count());
    }

    public function test_a_login_not_linked_to_an_employee_cannot_clock(): void
    {
        $this->signIn($this->userWith(['hr_self_service']));

        $this->clock(self::LAT, self::LNG)->assertStatus(404);
        $this->assertSame(0, DB::table('attendances')->count());
    }

    public function test_without_the_self_service_permission_clocking_is_forbidden(): void
    {
        $other = $this->linkedEmployee($this->sixDayShift(), $this->b['warehouse'], ['attendance']);
        $this->signIn($other['user']);

        $this->clock(self::LAT, self::LNG)->assertStatus(403);
    }

    public function test_location_shows_on_the_attendance_list_only_with_permission(): void
    {
        $this->clock(self::LAT, self::LNG)->assertOk();
        $query = '/api/attendances?limit=10&page=1&SortField=id&SortType=desc';

        $this->signIn($this->userWith(['attendance'], ['record_view' => 1]));
        $row = $this->getJson($query)->assertOk()->json('attendances.0');
        $this->assertArrayNotHasKey('clock_in_lat', $row);

        $this->signIn($this->userWith(['attendance', 'attendance_location'], ['record_view' => 1]));
        $row = $this->getJson($query)->assertOk()->json('attendances.0');
        $this->assertEqualsWithDelta(self::LAT, (float) $row['clock_in_lat'], 0.0000001);
    }

    public function test_hr_settings_and_branch_location_need_the_hr_settings_permission(): void
    {
        $this->signIn($this->userWith(['attendance']));
        $this->getJson('/api/hr/settings')->assertStatus(403);

        $this->signIn($this->userWith(['hr_settings']));
        $this->putJson('/api/hr/settings', ['gps_enforced' => true, 'gps_accuracy_cap' => 30])->assertOk();
        $this->putJson("/api/hr/branches/{$this->b['other']}/location", ['latitude' => 31.2, 'longitude' => 29.9, 'geofence_radius' => 150])->assertOk();

        $data = $this->getJson('/api/hr/settings')->assertOk()->json();
        $this->assertSame(1, $data['settings']['gps_enforced']);
        $this->assertSame(30, $data['settings']['gps_accuracy_cap']);
        $this->assertSame(150, (int) collect($data['branches'])->firstWhere('id', $this->b['other'])['geofence_radius']);
    }

    public function test_an_employee_login_can_be_linked_once_only(): void
    {
        $this->signIn($this->owner());
        $user = $this->userWith([]);
        $a = $this->employee($this->sixDayShift());
        $b = $this->employee($this->sixDayShift());
        $payload = fn ($hr) => ['firstname' => 'أحمد', 'lastname' => 'علي', 'country' => 'مصر', 'gender' => 'male', 'phone' => '0100',
            'total_leave' => 21, 'company_id' => $hr['company'], 'department_id' => $hr['department'],
            'designation_id' => $hr['designation'], 'office_shift_id' => $hr['officeShift'],
            'user_id' => $user->id, 'warehouse_id' => $this->b['warehouse'], 'basic_salary' => 4500.5];

        $this->putJson("/api/employees/{$a['employee']}", $payload($a))->assertOk();
        $this->putJson("/api/employees/{$b['employee']}", $payload($b))->assertStatus(422);

        $employee = \App\Models\Employee::find($a['employee']);
        $this->assertSame($user->id, $employee->user_id);
        $this->assertSame($this->b['warehouse'], $employee->warehouse_id);
        $this->assertSame(4500.5, $employee->basic_salary); // decimal salary is no longer truncated
    }
}
