<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B bug fixes on the employee edit endpoint. */
class HrEmployeeEditTest extends FinanceTestCase
{
    private function shortForm(array $hr): array
    {
        // What EmployeeForm (edit from the list) sends: no salary, no leave totals, no address.
        return ['firstname' => 'محمود', 'lastname' => 'حسن', 'country' => 'مصر', 'gender' => 'male', 'phone' => '0100',
            'company_id' => $hr['company'], 'department_id' => $hr['department'],
            'designation_id' => $hr['designation'], 'office_shift_id' => $hr['officeShift']];
    }

    public function test_the_short_edit_form_no_longer_wipes_salary_and_leave(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee([], ['basic_salary' => 6000, 'city' => 'المنصورة', 'total_leave' => 21, 'remaining_leave' => 15]);

        $this->putJson("/api/employees/{$hr['employee']}", $this->shortForm($hr))->assertOk();

        $row = DB::table('employees')->find($hr['employee']);
        $this->assertSame('محمود حسن', $row->username);
        $this->assertEquals(6000, $row->basic_salary);
        $this->assertSame('المنصورة', $row->city);
        $this->assertEquals(21, $row->total_leave);
        $this->assertEquals(15, $row->remaining_leave);
    }

    public function test_raising_the_annual_leave_moves_the_stored_balance(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee([], ['total_leave' => 21, 'remaining_leave' => 15]);

        // A browser-sent remaining_leave is ignored: the stored 15 is the base.
        $this->putJson("/api/employees/{$hr['employee']}", $this->shortForm($hr) + ['total_leave' => 25, 'remaining_leave' => 99])->assertOk();

        $this->assertEquals(19, DB::table('employees')->where('id', $hr['employee'])->value('remaining_leave'));
    }

    public function test_an_employee_added_without_phone_or_country_can_be_edited(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $hr = $this->employee([], ['phone' => null, 'country' => null, 'basic_salary' => 6000]);

        $form = $this->shortForm($hr);
        unset($form['phone'], $form['country']);
        $this->putJson("/api/employees/{$hr['employee']}", $form)->assertOk();

        $this->assertSame('محمود حسن', DB::table('employees')->where('id', $hr['employee'])->value('username'));
    }
}
