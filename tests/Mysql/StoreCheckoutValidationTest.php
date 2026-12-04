<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Clothes are sold by the piece: fractional quantities are rejected. */
class StoreCheckoutValidationTest extends MysqlTestCase
{
    use StoreTestHelpers;

    public function test_fractional_quantity_is_rejected_everywhere(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $this->storeSettings([$b['warehouse']]);
        $customer = $this->storeCustomer();
        $items = [['product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'qty' => 1.5]];

        $this->placeOrder($customer, $items)->assertStatus(422)->assertJsonValidationErrors('items.0.qty');
        $this->actingAs($customer, 'store')->postJson('/online_store/store/checkout-quote', ['items' => $items])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.qty');

        $this->assertSame(0, DB::table('online_orders')->count());
    }
}
