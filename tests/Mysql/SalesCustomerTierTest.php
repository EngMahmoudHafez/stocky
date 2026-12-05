<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\Product;
use App\Services\CheckoutService;
use App\Services\CustomerTierPricing;
use App\Services\DiscountApproval;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-A: customer price tiers (شرائح الأسعار). A customer with a tier
 * may be sold at the tier price in the POS / sale form without the price-edit
 * permission and without it counting as the cashier's discount, and pays it
 * in the online store (display = checkout). Customers without a tier: unchanged.
 */
class SalesCustomerTierTest extends MysqlTestCase
{
    use InventoryHelpers;
    use SalesPosHelpers;
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        CustomerTierPricing::reset();
        DiscountApproval::reset();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20, 200);
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['wholesale' => 150, 'min_price' => 120]);
    }

    private function tier(string $name): int
    {
        return (int) DB::table('customer_tiers')->where('name', $name)->value('id');
    }

    private function giveTier(int $clientId, ?string $name): void
    {
        DB::table('clients')->where('id', $clientId)->update(['customer_tier_id' => $name ? $this->tier($name) : null]);
    }

    private function cashier()
    {
        // No price-edit permission: only catalogue (and tier) prices are accepted.
        $user = $this->branchUser(['Pos_view', 'Sales_add'], [$this->b['warehouse']]);
        DB::table('roles')->where('id', $user->role_id)->update(['max_line_discount_pct' => 0, 'max_invoice_discount_pct' => 0]);

        return $this->signIn($user);
    }

    private function pos(float $price)
    {
        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1, $price)], $price,
            [$this->cardPayment($this->b, $price)]));
    }

    public function test_seeded_tiers_exist_and_nobody_has_one(): void
    {
        $names = DB::table('customer_tiers')->orderBy('sort_order')->pluck('name')->all();
        $this->assertSame(['قطاعي', 'نص جملة', 'جملة', 'VIP'], $names);
        $this->assertSame(0, DB::table('clients')->whereNotNull('customer_tier_id')->count());
    }

    public function test_pos_accepts_the_tier_price_without_price_edit_or_approval(): void
    {
        $this->cashier();
        $this->giveTier($this->b['client'], 'نص جملة'); // retail 200 − 10 % = 180

        $this->pos(180)->assertOk();
        $this->assertEquals(180, DB::table('sale_details')->value('price'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'discount.%')->count());

        // Below the tier price is still a price change.
        $this->pos(170)->assertStatus(422);
    }

    public function test_customer_without_a_tier_is_unchanged(): void
    {
        $this->cashier();

        $this->pos(180)->assertStatus(422)->assertJsonValidationErrors('details'); // no price-edit permission
        $this->pos(200)->assertOk();
        $this->pos(150)->assertOk(); // wholesale stays a catalogue price, as before
    }

    public function test_wholesale_tier_with_percent_and_minimum_price(): void
    {
        $this->cashier();
        DB::table('customer_tiers')->where('id', $this->tier('جملة'))->update(['discount_pct' => 30]); // 150 − 30 % = 105 → min 120
        $this->giveTier($this->b['client'], 'جملة');

        $this->pos(120)->assertOk();
    }

    public function test_sale_form_accepts_the_tier_price(): void
    {
        $this->cashier();
        $this->giveTier($this->b['client'], 'VIP'); // 200 − 5 % = 190

        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 190)], 190))->assertOk();
    }

    public function test_inactive_or_deleted_tier_gives_normal_prices(): void
    {
        $this->cashier();
        $this->giveTier($this->b['client'], 'نص جملة');
        DB::table('customer_tiers')->where('id', $this->tier('نص جملة'))->update(['is_active' => 0]);

        $this->pos(180)->assertStatus(422);
    }

    public function test_client_form_assigns_the_tier_and_pos_reads_it(): void
    {
        $this->signIn($this->owner());
        $client = DB::table('clients')->where('id', $this->b['client'])->first();
        $this->putJson("/api/clients/{$client->id}", ['name' => $client->name, 'customer_tier_id' => $this->tier('جملة')])->assertOk();

        $this->assertSame($this->tier('جملة'), (int) DB::table('clients')->where('id', $client->id)->value('customer_tier_id'));
        $this->getJson("/api/customer-tiers/client/{$client->id}")->assertOk()
            ->assertJsonPath('tier.name', 'جملة')->assertJsonPath('tier.price_type', 'wholesale');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'client.tier_change')->count());

        // An older form without the field leaves the tier alone.
        $this->putJson("/api/clients/{$client->id}", ['name' => $client->name])->assertOk();
        $this->assertSame($this->tier('جملة'), (int) DB::table('clients')->where('id', $client->id)->value('customer_tier_id'));

        $this->putJson("/api/clients/{$client->id}", ['name' => $client->name, 'customer_tier_id' => null])->assertOk();
        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('customer_tier_id'));
    }

    public function test_tiers_are_managed_with_the_settings_permission(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/customer-tiers', ['name' => 'موزعين', 'price_type' => 'wholesale', 'discount_pct' => 5])->assertOk();
        $id = (int) DB::table('customer_tiers')->where('name', 'موزعين')->value('id');
        $this->putJson("/api/customer-tiers/{$id}", ['name' => 'موزعين', 'price_type' => 'wholesale', 'discount_pct' => 8])->assertOk();
        $this->assertEquals(8, DB::table('customer_tiers')->where('id', $id)->value('discount_pct'));

        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $id]);
        $this->deleteJson("/api/customer-tiers/{$id}")->assertOk();
        $this->assertNull(DB::table('clients')->where('id', $this->b['client'])->value('customer_tier_id'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'customer_tier.update')->count());

        $this->signIn($this->userWith(['Pos_view']));
        $this->getJson('/api/customer-tiers')->assertOk()->assertJsonCount(4, 'tiers');
        $this->postJson('/api/customer-tiers', ['name' => 'x', 'price_type' => 'retail'])->assertForbidden();
    }

    public function test_store_customer_with_a_tier_sees_and_pays_the_tier_price(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $customer = $this->storeCustomer();
        $this->giveTier((int) $customer->client_id, 'نص جملة'); // 180

        $this->actingAs($customer, 'store');
        $product = Product::with('variants')->find($this->item['product']);
        app(CheckoutService::class)->applyDisplayPrices([$product]);
        $this->assertEqualsWithDelta(180, (float) $product->variants->first()->display_price, 0.001);

        $this->placeOrder($customer, [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2]])
            ->assertCreated()->assertJson(['subtotal' => 360, 'total' => 360]);
        $this->assertEqualsWithDelta(180, (float) DB::table('online_order_items')->value('price'), 0.001);
    }

    public function test_store_checkout_quote_returns_the_tier_price_per_line(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $customer = $this->storeCustomer();
        $this->giveTier((int) $customer->client_id, 'نص جملة'); // 180

        $this->actingAs($customer, 'store')->postJson('/online_store/store/checkout-quote', ['items' => [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2],
        ]])->assertOk()
            ->assertJsonPath('subtotal', 360)
            ->assertJsonPath('lines.0.key', $this->item['product'].':'.$this->item['variant'])
            ->assertJsonPath('lines.0.product_variant_id', $this->item['variant'])
            ->assertJsonPath('lines.0.price', 180)
            ->assertJsonPath('lines.0.line_total', 360);
    }

    public function test_store_checkout_quote_returns_the_list_price_per_line_for_a_guest(): void
    {
        $this->storeSettings([$this->b['warehouse']], ['guest_checkout_enabled' => 1]);

        $this->postJson('/online_store/store/checkout-quote', ['items' => [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2],
        ]])->assertOk()
            ->assertJsonPath('subtotal', 400)
            ->assertJsonPath('lines.0.key', $this->item['product'].':'.$this->item['variant'])
            ->assertJsonPath('lines.0.price', 200)
            ->assertJsonPath('lines.0.line_total', 400);
    }

    public function test_store_guest_and_customer_without_tier_pay_list_price(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $product = Product::with('variants')->find($this->item['product']);
        app(CheckoutService::class)->applyDisplayPrices([$product]);
        $this->assertEqualsWithDelta(200, (float) $product->variants->first()->display_price, 0.001);

        $this->placeOrder($this->storeCustomer(), [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1]])
            ->assertCreated()->assertJson(['subtotal' => 200]);
    }

    public function test_store_tier_never_raises_a_lower_public_price(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        DB::table('products')->where('id', $this->item['product'])->update(['discount' => 20, 'discount_method' => '1']); // public 160
        $customer = $this->storeCustomer();
        $this->giveTier((int) $customer->client_id, 'VIP'); // 190 > 160

        $this->actingAs($customer, 'store');
        $this->assertEqualsWithDelta(160, app(CheckoutService::class)->unitPrice(Product::find($this->item['product']), 200)['final'], 0.001);
    }

    public function test_pos_product_discount_still_applies_on_top_of_the_tier_price(): void
    {
        // Current behaviour, pinned: in the POS the tier price becomes the unit
        // price and the product's own discount is taken off it (180 - 20 % = 144).
        // The online store instead charges the lower of the two (see below).
        $this->cashier();
        DB::table('products')->where('id', $this->item['product'])->update(['discount' => 20, 'discount_method' => '1']);
        $this->giveTier($this->b['client'], 'نص جملة'); // 180

        $line = $this->line($this->item, $this->b['unit'], 1, 180, [
            'discount' => 20, 'discount_Method' => '1', 'DiscountNet' => 36, 'Net_price' => 144, 'subtotal' => 144,
        ]);
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$line], 144, [$this->cardPayment($this->b, 144)]))->assertOk();

        $this->assertEquals(180, DB::table('sale_details')->value('price'));
        $this->assertEqualsWithDelta(144, (float) DB::table('sales')->value('GrandTotal'), 0.001);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'discount.%')->count());
    }

    public function test_confirmed_tier_store_order_becomes_a_sale_with_the_order_total(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $customer = $this->storeCustomer();
        $this->giveTier((int) $customer->client_id, 'نص جملة'); // 180

        $this->placeOrder($customer, [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2]])
            ->assertCreated();
        $order = DB::table('online_orders')->orderByDesc('id')->first();
        $this->assertNotNull($order);
        $this->assertEqualsWithDelta(360, (float) $order->total, 0.001);

        $this->signIn($this->owner());
        $saleId = $this->patchJson("/api/store/orders/{$order->id}", ['status' => 'confirmed'])->assertOk()->json('sale_id');

        $sale = DB::table('sales')->where('id', $saleId)->first();
        $this->assertEqualsWithDelta((float) $order->total, (float) $sale->GrandTotal, 0.001);
        // The sale keeps the list price and the tier saving as a per-unit discount.
        $detail = DB::table('sale_details')->where('sale_id', $saleId)->first();
        $this->assertEqualsWithDelta(180, (float) $detail->price - (float) $detail->discount, 0.001);
        $this->assertEqualsWithDelta(360, (float) $detail->total, 0.001);
    }
}
