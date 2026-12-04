<?php

declare(strict_types=1);

namespace Tests\Mysql;

/**
 * Product helpers behind the product form / products list (Phase 4 – W1-C).
 */
class Phase4FormsProductToolsTest extends MysqlTestCase
{
    public function test_limits_reports_max_input_vars_to_product_editors_only(): void
    {
        $this->retailBasics();

        $this->signIn($this->userWith(['products_edit']));
        $this->getJson('/api/product_tools/limits')->assertOk()
            ->assertJson(['max_input_vars' => (int) ini_get('max_input_vars')]);

        $this->signIn($this->userWith(['Sales_add']));
        $this->getJson('/api/product_tools/limits')->assertForbidden();
    }
}
