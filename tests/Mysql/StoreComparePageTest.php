<?php

declare(strict_types=1);

namespace Tests\Mysql;

/** Phase 6: the compare page must open with an empty list ("Clear all" redirects there). */
class StoreComparePageTest extends MysqlTestCase
{
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $b = $this->retailBasics();
        $this->stockedVariant($b['warehouse'], $b['unit'], 5, 200.0);
        $this->storeSettings([$b['warehouse']], ['currency_code' => 'ج.م']);
    }

    public function test_compare_page_opens_with_no_products(): void
    {
        $this->get('/online_store/compare')->assertOk();
        $this->get('/online_store/compare?ids=')->assertOk();
        $this->get('/online_store/compare?ids=99999')->assertOk();
    }
}
