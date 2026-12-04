<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** The price the storefront shows is the price checkout charges and the Sale records. */
class StorePriceTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        // List 200, 10 % product discount, 14 % exclusive product tax → 205.20.
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10, 200, [
            'discount' => 10, 'discount_method' => '1', 'TaxNet' => 14, 'tax_method' => '1',
        ]);
        $this->storeSettings([$this->b['warehouse']]);
    }

    private function line(float $qty = 1): array
    {
        return ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty];
    }

    private function productPage()
    {
        return $this->followingRedirects()->get("/online_store/product/{$this->item['product']}")->assertOk();
    }

    public function test_product_page_variant_and_json_ld_show_one_price(): void
    {
        $page = $this->productPage();
        $product = $page->viewData('product');

        $this->assertEqualsWithDelta(205.20, (float) $product->display_price, 0.001);
        $this->assertEqualsWithDelta(205.20, (float) $product->variants->first()->display_price, 0.001);
        $this->assertSame('205.2', $page->viewData('seo')['jsonld']['offers']['price']);
    }

    public function test_checkout_charges_the_displayed_price(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line(2)])->assertCreated()
            ->assertJson(['subtotal' => 410.40, 'total' => 410.40]);

        $this->assertEqualsWithDelta(205.20, (float) DB::table('online_order_items')->value('price'), 0.001);
    }

    public function test_flash_sale_price_is_displayed_and_charged(): void
    {
        $sale = DB::table('flash_sales')->insertGetId(['name' => 'Black Friday', 'is_active' => 1, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        DB::table('flash_sale_product')->insert(['flash_sale_id' => $sale, 'product_id' => $this->item['product'], 'discount_type' => 'percent', 'discount_value' => 25]);
        // Flash replaces the product discount: 200 × 0.75 × 1.14 = 171.00

        $this->assertEqualsWithDelta(171.00, (float) $this->productPage()->viewData('product')->variants->first()->display_price, 0.001);

        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated()->assertJson(['total' => 171.00]);
    }

    public function test_confirmed_sale_adds_up_without_a_second_discount(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line(2)])->assertCreated();
        $orderId = (int) DB::table('online_orders')->value('id');

        $this->signIn($this->owner());
        $saleId = $this->patchJson("/api/store/orders/{$orderId}", ['status' => 'confirmed'])->assertOk()->json('sale_id');

        $sale = DB::table('sales')->find($saleId);
        $detail = DB::table('sale_details')->where('sale_id', $saleId)->first();
        $this->assertEqualsWithDelta(410.40, (float) $sale->GrandTotal, 0.001);
        $this->assertEqualsWithDelta(410.40, (float) $detail->total, 0.001);
        // Stocky's invoice maths on the detail: (price − discount) × (1 + tax) = the charged unit price.
        $discountNet = $detail->discount_method == '2' ? (float) $detail->discount : (float) $detail->price * (float) $detail->discount / 100;
        $unit = ((float) $detail->price - $discountNet) * (1 + (float) $detail->TaxNet / 100);
        $this->assertEqualsWithDelta(205.20, $unit, 0.01);
        $this->assertEqualsWithDelta((float) $sale->GrandTotal,
            (float) DB::table('sale_details')->where('sale_id', $saleId)->sum('total') - (float) $sale->discount + (float) $sale->TaxNet + (float) $sale->shipping, 0.01);
    }
}
