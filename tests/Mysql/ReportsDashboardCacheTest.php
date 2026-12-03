<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** The dashboard overview is polled: within a minute the same user/warehouse/period is served from cache. */
class ReportsDashboardCacheTest extends FinanceTestCase
{
    public function test_a_repeated_overview_request_does_not_rerun_the_report_queries(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $count = function (string $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();

            return count(DB::getQueryLog());
        };

        $first = $count('/api/dashboard/overview?period=week');
        $second = $count('/api/dashboard/overview?period=week');
        $other = $count('/api/dashboard/overview?period=month');

        $this->assertLessThan($first, $second);
        $this->assertGreaterThan($second, $other);
    }
}
