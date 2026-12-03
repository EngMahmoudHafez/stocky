<?php

declare(strict_types=1);

namespace Tests\Mysql;

/** Task 13: the sales list sorts only by known columns and defaults to newest first. */
class SalesIndexSortTest extends MysqlTestCase
{
    use SalesPosHelpers;

    public function test_missing_or_unknown_sort_params_do_not_crash(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 10);
        $this->signIn($this->owner());
        $this->postJson('/api/sales', $this->salePayload($b, [$this->line($item, $b['unit'], 1)], 349))->assertOk();
        $this->postJson('/api/sales', $this->salePayload($b, [$this->line($item, $b['unit'], 2)], 698))->assertOk();

        $newest = $this->getJson('/api/sales?limit=10')->assertOk()->json('sales');
        $this->assertSame([698.0, 349.0], array_map(fn ($s) => (float) $s['GrandTotal'], $newest));

        $this->getJson('/api/sales?limit=10&SortField=id;drop table sales&SortType=sideways')->assertOk();
        $asc = $this->getJson('/api/sales?limit=10&SortField=GrandTotal&SortType=asc')->assertOk()->json('sales');
        $this->assertSame([349.0, 698.0], array_map(fn ($s) => (float) $s['GrandTotal'], $asc));
    }
}
