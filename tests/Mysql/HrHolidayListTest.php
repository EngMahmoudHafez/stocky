<?php

declare(strict_types=1);

namespace Tests\Mysql;

/** Phase 6: the holidays list must load when there are no holidays yet (was a 500: undefined $data). */
class HrHolidayListTest extends MysqlTestCase
{
    public function test_empty_holiday_list_loads(): void
    {
        $this->signIn($this->userWith(['holiday']));

        $this->getJson('/api/holiday?page=1&limit=10&SortField=id&SortType=desc&search=')
            ->assertOk()
            ->assertJson(['holidays' => [], 'totalRows' => 0]);
    }
}
