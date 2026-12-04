<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * Bug fix (W2-A): a branch-restricted user could create a sale return —
 * stock back in and a refund — on another branch's sale or warehouse.
 */
class SalesReturnBranchTest extends MysqlTestCase
{
    use InventoryHelpers;
    use SalesPosHelpers;

    public function test_a_branch_user_cannot_return_another_branchs_sale(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['other'], $b['unit'], 10);
        $this->signIn($this->owner());
        $this->postJson('/api/sales', $this->salePayload(['warehouse' => $b['other']] + $b, [$this->line($item, $b['unit'], 2)], 698))->assertOk();
        $saleId = $this->lastSaleId();

        $this->signIn($this->branchUser(['Sale_Returns_add'], [$b['warehouse']]));
        $payload = fn (?int $sale, int $warehouse) => [
            'date' => now()->toDateString(), 'client_id' => $b['client'], 'sale_id' => $sale, 'warehouse_id' => $warehouse,
            'statut' => 'received', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($item, $b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ];

        $this->postJson('/api/returns/sale', $payload($saleId, $b['warehouse']))->assertForbidden();
        $this->postJson('/api/returns/sale', $payload(null, $b['other']))->assertForbidden();

        $this->assertSame(0, DB::table('sale_returns')->count());
        $this->assertSame(8.0, $this->stockOf($item['product'], $item['variant'], $b['other']));
    }
}
