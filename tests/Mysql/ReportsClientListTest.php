<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Customer list and customer report: same totals, query count independent of page size. */
class ReportsClientListTest extends FinanceTestCase
{
    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 100);
        $this->signIn($this->owner());
    }

    private function clientWithHistory(int $n): int
    {
        $client = DB::table('clients')->insertGetId(['name' => "عميل {$n}", 'code' => 100 + $n, 'email' => "c{$n}@example.test", 'phone' => "0100{$n}"]);
        $b = ['client' => $client] + $this->b;
        $sale = $this->sale($b, [[$this->item['product'], $this->item['variant'], 2, 100]], ['paid_amount' => 50]);
        $this->saleReturn($b, $sale, [[$this->item['product'], $this->item['variant'], 1, 100]], ['paid_amount' => 100]);

        return $client;
    }

    private function queries(string $url): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $json = $this->getJson($url)->assertOk()->json();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$json, $count];
    }

    public function test_customer_list_totals_and_query_count(): void
    {
        $id = $this->clientWithHistory(1);
        $this->queries('/api/clients?limit=1'); // warm per-request caches (settings, permissions)
        [$json, $few] = $this->queries('/api/clients?limit=50&SortField=id&SortType=desc');
        $row = collect($json['clients'])->firstWhere('id', $id);
        $this->assertEquals(200, $row['total_amount']);
        $this->assertEquals(150, $row['due']);
        $this->assertEquals(0, $row['return_Due']);

        foreach (range(2, 8) as $n) {
            $this->clientWithHistory($n);
        }
        [, $many] = $this->queries('/api/clients?limit=50&SortField=id&SortType=desc');
        $this->assertSame($few, $many, 'customer list issues queries per customer');
    }

    public function test_customer_report_totals_and_query_count(): void
    {
        $id = $this->clientWithHistory(1);
        $this->queries('/api/clients?limit=1'); // warm per-request caches (settings, permissions)
        [$json, $few] = $this->queries('/api/report/client?limit=50&SortField=id&SortType=desc');
        $row = collect($json['report'])->firstWhere('id', $id);
        $this->assertEquals(1, $row['total_sales']);
        $this->assertEquals(200, $row['total_amount']);
        $this->assertEquals(150, $row['due']);

        foreach (range(2, 8) as $n) {
            $this->clientWithHistory($n);
        }
        [, $many] = $this->queries('/api/report/client?limit=50&SortField=id&SortType=desc');
        $this->assertSame($few, $many, 'customer report issues queries per customer');
    }
}
