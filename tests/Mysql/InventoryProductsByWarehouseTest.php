<?php

declare(strict_types=1);

namespace Tests\Mysql;

class InventoryProductsByWarehouseTest extends MysqlTestCase
{
    use InventoryHelpers;

    public function test_branch_user_only_lists_stock_of_its_own_branches(): void
    {
        $b = $this->retailBasics();
        $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $this->stockedVariant($b['other'], $b['unit'], 7);
        $this->signIn($this->branchUser(['Sales_add'], [$b['warehouse']]));

        $this->getJson("/api/get_Products_by_warehouse/{$b['other']}?stock=1&product_service=0")->assertForbidden();
        $this->getJson("/api/get_Products_by_warehouse/{$b['warehouse']}?stock=1&product_service=0")->assertOk()->assertJsonCount(1);
    }
}
