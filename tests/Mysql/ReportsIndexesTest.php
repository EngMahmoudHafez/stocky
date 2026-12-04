<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\Schema;

/** Date-range reports and lookups have an index to use. */
class ReportsIndexesTest extends MysqlTestCase
{
    public function test_report_and_lookup_columns_are_indexed(): void
    {
        $leading = fn (string $table) => collect(Schema::getIndexes($table))->map(fn ($i) => implode(',', $i['columns']))->all();

        foreach ([
            'sales' => ['date', 'warehouse_id,statut,date', 'client_id'],
            'payment_sales' => ['date'], 'purchases' => ['date'], 'expenses' => ['date'], 'sale_details' => ['sale_id'],
            'products' => ['code'], 'product_variants' => ['code'], 'clients' => ['name', 'phone'],
        ] as $table => $wanted) {
            foreach ($wanted as $columns) {
                $this->assertNotEmpty(
                    array_filter($leading($table), fn ($c) => str_starts_with($c.',', $columns.',')),
                    "{$table}({$columns}) has no index"
                );
            }
        }
    }
}
