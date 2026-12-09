<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\Product;
use App\Services\CheckoutService;
use App\Services\CustomerTierPricing;
use App\Services\DiscountApproval;
use Illuminate\Support\Facades\DB;

/**
 * Price levels (شرائح الأسعار): an item's own price per level (else the
 * level's formula), and a branch level for customers without their own.
 * The POS, sale form, price check, online store and product form agree.
 */
class PriceLevelsTest extends MysqlTestCase
{
    use InventoryHelpers;
    use SalesPosHelpers;
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_12_100006_create_product_tier_prices.php'))->up();
        CustomerTierPricing::reset();
        DiscountApproval::reset();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20, 200);
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['wholesale' => 150, 'min_price' => 120]);
        $this->withHeader('X-Locale', 'ar');
    }

    private function tier(string $name): int
    {
        return (int) DB::table('customer_tiers')->where('name', $name)->value('id');
    }

    private function itemPrice(string $tier, float $price, ?int $variantId = null): void
    {
        DB::table('product_tier_prices')->insert([
            'customer_tier_id' => $this->tier($tier), 'product_id' => $this->item['product'],
            'product_variant_id' => $variantId ?? $this->item['variant'], 'price' => $price,
        ]);
    }

    private function cashier()
    {
        $user = $this->branchUser(['Pos_view', 'Sales_add'], [$this->b['warehouse']]);
        DB::table('roles')->where('id', $user->role_id)->update(['max_line_discount_pct' => 0, 'max_invoice_discount_pct' => 0]);

        return $this->signIn($user);
    }

    private function pos(float $price)
    {
        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1, $price)], $price,
            [$this->cardPayment($this->b, $price)]));
    }

    private function productPayload(string $code, array $extra = []): array
    {
        return $extra + [
            'name' => 'مياه معدنية', 'code' => $code, 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_single', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'stock_alert' => 0, 'is_variant' => 'false', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false', 'warehouses' => json_encode([]),
            'cost' => 4, 'price' => 10, 'min_price' => 6,
        ];
    }

    private function errors($response): string
    {
        return json_encode($response->json('errors'), JSON_UNESCAPED_UNICODE);
    }

    public function test_the_items_own_level_price_replaces_the_formula_at_the_pos(): void
    {
        $this->itemPrice('نص جملة', 170); // formula would be 200 − 10 % = 180
        $this->cashier();
        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $this->tier('نص جملة')]);

        $this->pos(170)->assertOk();
        $this->pos(160)->assertStatus(422); // below the level price is a price change

        // Sale form: same rule.
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 170)], 170))->assertOk();
    }

    public function test_the_minimum_price_still_wins_over_an_items_level_price(): void
    {
        $this->itemPrice('VIP', 100); // saved directly (the form refuses it): sold at the 120 minimum
        $this->cashier();
        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $this->tier('VIP')]);

        $this->pos(120)->assertOk();
        $this->pos(100)->assertStatus(422);
    }

    public function test_price_check_and_line_payloads_carry_the_items_level_prices(): void
    {
        $this->itemPrice('جملة', 140);
        $this->signIn($this->owner());

        $tiers = collect($this->getJson("/api/pos/price-check/{$this->item['product']}?warehouse_id={$this->b['warehouse']}&variant_id={$this->item['variant']}")
            ->assertOk()->json('prices.tiers'))->keyBy('id');
        $this->assertEqualsWithDelta(140, $tiers[$this->tier('جملة')]['price'], 0.001);
        $this->assertEqualsWithDelta(180, $tiers[$this->tier('نص جملة')]['price'], 0.001); // formula

        $detail = $this->getJson("/api/show_product_data/{$this->item['product']}/{$this->item['variant']}/{$this->b['warehouse']}")->assertOk()->json();
        $this->assertEqualsWithDelta(140, $detail['tier_prices'][$this->tier('جملة')], 0.001);

        $rows = $this->getJson("/api/get_Products_by_warehouse/{$this->b['warehouse']}?stock=1&is_sale=1")->assertOk()->json();
        $row = collect($rows)->firstWhere('product_variant_id', $this->item['variant']);
        $this->assertEqualsWithDelta(140, $row['tier_prices'][$this->tier('جملة')], 0.001);
    }

    public function test_an_items_level_price_scales_with_the_sale_unit(): void
    {
        // Sold by the carton of 12: the browser's level price and the server's agree.
        $carton = DB::table('units')->insertGetId(['name' => 'كرتونة', 'ShortName' => 'ك', 'base_unit' => $this->b['unit'], 'operator' => '*', 'operator_value' => 12]);
        DB::table('products')->where('id', $this->item['product'])->update(['unit_sale_id' => $carton]);
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['price' => 20, 'wholesale' => 0, 'min_price' => 0]);
        DB::table('product_warehouse')->where('product_variant_id', $this->item['variant'])->update(['qte' => 240]);
        $this->itemPrice('جملة', 15); // per piece
        $this->cashier();
        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $this->tier('جملة')]);

        $rows = $this->getJson("/api/pos/get_products_pos?warehouse_id={$this->b['warehouse']}&stock=1&product_service=1&product_combo=1")->assertOk()->json('products');
        $shown = collect($rows)->firstWhere('product_variant_id', $this->item['variant'])['tier_prices'][$this->tier('جملة')];
        $this->assertEqualsWithDelta(180, $shown, 0.001); // 15 × 12

        $line = $this->line($this->item, $carton, 1, $shown);
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$line], $shown, [$this->cardPayment($this->b, $shown)]))->assertOk();
    }

    public function test_a_branch_level_applies_to_customers_without_their_own(): void
    {
        DB::table('warehouses')->where('id', $this->b['warehouse'])->update(['customer_tier_id' => $this->tier('VIP')]); // 190
        $this->cashier();

        $this->pos(190)->assertOk();
        $this->getJson("/api/customer-tiers/client/{$this->b['client']}?warehouse_id={$this->b['warehouse']}")->assertOk()
            ->assertJsonPath('tier.name', 'VIP')->assertJsonPath('tier.source', 'branch');
        $this->getJson("/api/customer-tiers/client/0?warehouse_id={$this->b['warehouse']}")->assertOk()
            ->assertJsonPath('tier.name', 'VIP');

        // The customer's own level wins.
        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $this->tier('نص جملة')]); // 180
        $this->pos(190)->assertStatus(422);
        $this->pos(180)->assertOk();
        $this->getJson("/api/customer-tiers/client/{$this->b['client']}?warehouse_id={$this->b['warehouse']}")->assertOk()
            ->assertJsonPath('tier.source', 'client');
    }

    public function test_another_branch_keeps_normal_prices(): void
    {
        $other = DB::table('warehouses')->insertGetId(['name' => 'فرع تاني', 'customer_tier_id' => $this->tier('VIP')]);
        $this->cashier();

        $this->pos(190)->assertStatus(422);
        $this->getJson("/api/customer-tiers/client/{$this->b['client']}?warehouse_id={$this->b['warehouse']}")->assertOk()
            ->assertJsonPath('tier', null);
        $this->assertNotNull($other);
    }

    public function test_the_warehouse_form_sets_the_branch_level_with_the_settings_permission(): void
    {
        $this->signIn($this->owner());
        $this->putJson("/api/warehouses/{$this->b['warehouse']}", ['name' => 'فرع الزرقا', 'customer_tier_id' => $this->tier('جملة')])->assertOk();
        $this->assertSame($this->tier('جملة'), (int) DB::table('warehouses')->where('id', $this->b['warehouse'])->value('customer_tier_id'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'warehouse.customer_tier')->count());

        // Without the field (an older form): unchanged. Null: cleared.
        $this->putJson("/api/warehouses/{$this->b['warehouse']}", ['name' => 'فرع الزرقا'])->assertOk();
        $this->assertSame($this->tier('جملة'), (int) DB::table('warehouses')->where('id', $this->b['warehouse'])->value('customer_tier_id'));
        $this->putJson("/api/warehouses/{$this->b['warehouse']}", ['name' => 'فرع الزرقا', 'customer_tier_id' => null])->assertOk();
        $this->assertNull(DB::table('warehouses')->where('id', $this->b['warehouse'])->value('customer_tier_id'));

        // Warehouse rights without the settings right: the field is ignored.
        $this->signIn($this->userWith(['warehouse']));
        $this->putJson("/api/warehouses/{$this->b['warehouse']}", ['name' => 'فرع الزرقا', 'customer_tier_id' => $this->tier('جملة')])->assertOk();
        $this->assertNull(DB::table('warehouses')->where('id', $this->b['warehouse'])->value('customer_tier_id'));
    }

    public function test_the_product_form_saves_level_prices_and_refuses_one_below_the_minimum(): void
    {
        $this->signIn($this->owner());
        $vip = $this->tier('VIP');
        $wholesale = $this->tier('جملة');

        $low = $this->postJson('/api/products', $this->productPayload('W-1', ['tier_prices' => json_encode([['tier_id' => $vip, 'price' => 5]])]))
            ->assertStatus(422);
        $this->assertStringContainsString('أقل من أقل سعر بيع', $this->errors($low));

        $this->postJson('/api/products', $this->productPayload('W-1', ['tier_prices' => json_encode([
            ['tier_id' => $vip, 'price' => 9.5], ['tier_id' => $wholesale, 'price' => 7], ['tier_id' => $this->tier('قطاعي'), 'price' => ''],
        ])]))->assertOk();
        $product = (int) DB::table('products')->where('code', 'W-1')->value('id');
        $this->assertEquals([$vip => 9.5, $wholesale => 7.0], DB::table('product_tier_prices')->where('product_id', $product)
            ->pluck('price', 'customer_tier_id')->map(fn ($p) => (float) $p)->all());

        $edit = $this->getJson("/api/products/{$product}/edit")->assertOk()->json('product.tier_prices');
        $this->assertCount(2, $edit);

        // Clearing one price on edit removes it; a form without the field leaves them.
        $this->putJson("/api/products/{$product}", $this->productPayload('W-1', ['tier_prices' => json_encode([['tier_id' => $vip, 'price' => 9]])]))->assertOk();
        $this->assertEquals([$vip => 9.0], DB::table('product_tier_prices')->where('product_id', $product)
            ->pluck('price', 'customer_tier_id')->map(fn ($p) => (float) $p)->all());
        $this->putJson("/api/products/{$product}", $this->productPayload('W-1'))->assertOk();
        $this->assertSame(1, DB::table('product_tier_prices')->where('product_id', $product)->count());

        // A stopped level's saved price (hidden on the form) does not block raising the minimum price.
        DB::table('customer_tiers')->where('id', $vip)->update(['is_active' => 0]);
        $this->putJson("/api/products/{$product}", $this->productPayload('W-1', ['min_price' => 9.5, 'tier_prices' => json_encode([['tier_id' => $vip, 'price' => 9]])]))->assertOk();
        $this->assertEqualsWithDelta(9, (float) DB::table('product_tier_prices')->where('product_id', $product)->value('price'), 0.001);
    }

    public function test_variant_level_prices_follow_their_variant(): void
    {
        $this->signIn($this->owner());
        $vip = $this->tier('VIP');
        $variants = [
            ['text' => 'أحمر', 'code' => 'CUP-RED', 'cost' => 2, 'price' => 5, 'wholesale' => 0, 'color' => 'أحمر', 'size' => null],
            ['text' => 'أزرق', 'code' => 'CUP-BLU', 'cost' => 2, 'price' => 8, 'wholesale' => 0, 'color' => 'أزرق', 'size' => null],
        ];
        $this->postJson('/api/products', $this->productPayload('CUP', [
            'type' => 'is_variant', 'is_variant' => 'true', 'name' => 'كوباية', 'min_price' => 0,
            'variants' => json_encode($variants, JSON_UNESCAPED_UNICODE),
            'tier_prices' => json_encode([
                ['tier_id' => $vip, 'price' => 4.5, 'variant_name' => 'أحمر'],
                ['tier_id' => $vip, 'price' => 7, 'variant_name' => 'أزرق'],
            ], JSON_UNESCAPED_UNICODE),
        ]))->assertOk();
        $product = (int) DB::table('products')->where('code', 'CUP')->value('id');
        $red = (int) DB::table('product_variants')->where('code', 'CUP-RED')->value('id');
        $blue = (int) DB::table('product_variants')->where('code', 'CUP-BLU')->value('id');
        $this->assertEquals([$red => 4.5, $blue => 7.0], DB::table('product_tier_prices')->where('product_id', $product)
            ->pluck('price', 'product_variant_id')->map(fn ($p) => (float) $p)->all());

        // Duplicating copies them onto the copy's variants.
        $copy = (int) $this->postJson("/api/products/{$product}/duplicate")->assertOk()->json('id');
        $this->assertSame(2, DB::table('product_tier_prices')->where('product_id', $copy)->whereNotIn('product_variant_id', [$red, $blue])->count());

        // Removing a variant on edit drops its price; deleting the product drops the rest.
        $edit = $this->getJson("/api/products/{$product}/edit")->assertOk()->json('product');
        $kept = collect($edit['ProductVariant'])->where('code', 'CUP-RED')->values()->all();
        $this->putJson("/api/products/{$product}", $this->productPayload('CUP', [
            'type' => 'is_variant', 'is_variant' => 'true', 'name' => 'كوباية', 'min_price' => 0, 'variants' => $kept,
        ]))->assertOk();
        $this->assertSame([$red], DB::table('product_tier_prices')->where('product_id', $product)->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all());

        $this->deleteJson("/api/products/{$product}")->assertOk();
        $this->assertSame(0, DB::table('product_tier_prices')->where('product_id', $product)->count());
    }

    public function test_deleting_a_level_clears_its_item_prices_and_branches(): void
    {
        $this->itemPrice('VIP', 150);
        DB::table('warehouses')->where('id', $this->b['warehouse'])->update(['customer_tier_id' => $this->tier('VIP')]);
        $this->signIn($this->owner());

        $this->deleteJson('/api/customer-tiers/'.$this->tier('VIP'))->assertOk();
        $this->assertSame(0, DB::table('product_tier_prices')->count());
        $this->assertNull(DB::table('warehouses')->where('id', $this->b['warehouse'])->value('customer_tier_id'));
    }

    public function test_the_online_store_charges_the_items_level_price(): void
    {
        $this->itemPrice('نص جملة', 170);
        $this->storeSettings([$this->b['warehouse']]);
        $customer = $this->storeCustomer();
        DB::table('clients')->where('id', $customer->client_id)->update(['customer_tier_id' => $this->tier('نص جملة')]);
        // A branch level does not apply online.
        DB::table('warehouses')->where('id', $this->b['warehouse'])->update(['customer_tier_id' => $this->tier('جملة')]);

        $this->actingAs($customer, 'store');
        $product = Product::with('variants')->find($this->item['product']);
        app(CheckoutService::class)->applyDisplayPrices([$product]);
        $this->assertEqualsWithDelta(170, (float) $product->variants->first()->display_price, 0.001);

        $this->placeOrder($customer, [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2]])
            ->assertCreated()->assertJson(['subtotal' => 340, 'total' => 340]);
    }
}
