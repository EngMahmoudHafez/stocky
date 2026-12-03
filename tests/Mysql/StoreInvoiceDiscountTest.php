<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\OnlineOrder;
use App\Services\OnlineOrderInvoiceService;

/** A coupon order's invoice is consistent: total = subtotal − discount + tax + shipping. */
class StoreInvoiceDiscountTest extends MysqlTestCase
{
    public function test_coupon_discount_is_part_of_the_total_check(): void
    {
        $method = new \ReflectionMethod(OnlineOrderInvoiceService::class, 'validateConsistency');
        $method->setAccessible(true);
        $svc = app(OnlineOrderInvoiceService::class);
        $customer = ['name' => 'عميل', 'email' => 'c@example.test', 'phone' => '0100', 'address' => 'x', 'city' => 'x', 'state' => null, 'zip' => null, 'country' => 'EG'];

        // 1000 − 100 coupon + 0 tax + 65 shipping = 965
        $problems = $method->invoke($svc, 1000.0, 100.0, 0.0, 65.0, 965.0, 1000.0, $customer);
        $this->assertNotContains('total_mismatch', $problems);

        $problems = $method->invoke($svc, 1000.0, 0.0, 0.0, 65.0, 965.0, 1000.0, $customer);
        $this->assertContains('total_mismatch', $problems);
    }
}
