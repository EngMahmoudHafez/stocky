<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\CatalogAttribute;
use App\Models\Product;
use App\Services\Catalog\ProductSpecs;
use App\Services\CustomerTierPricing;
use Illuminate\Support\Facades\DB;

/**
 * The admin product page (GET get_product_detail_api/{id}): on top of the
 * legacy fields, a variant product's price range, stock as variants ×
 * branches (only the user's branches), its axes, the product's specs and
 * what each price level pays.
 */
class ProductOverviewTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_12_100006_create_product_tier_prices.php'))->up();
        CustomerTierPricing::reset();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 7, 200);
        $second = DB::table('product_variants')->insertGetId([
            'product_id' => $this->item['product'], 'name' => 'أبيض / L', 'code' => 'TEE-WHT-L', 'cost' => 160, 'price' => 220,
            'color' => 'أبيض', 'size' => 'L',
        ]);
        DB::table('product_warehouse')->insert([
            ['product_id' => $this->item['product'], 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => $second, 'qte' => 3, 'manage_stock' => 1],
            ['product_id' => $this->item['product'], 'warehouse_id' => $this->b['other'], 'product_variant_id' => $second, 'qte' => 10, 'manage_stock' => 1],
        ]);
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['min_price' => 150]);
        $vip = (int) DB::table('customer_tiers')->where('name', 'VIP')->value('id');
        DB::table('product_tier_prices')->insert(['customer_tier_id' => $vip, 'product_id' => $this->item['product'], 'product_variant_id' => $second, 'price' => 199]);
    }

    public function test_a_variant_product_has_its_range_stock_matrix_and_levels(): void
    {
        $this->signIn($this->owner());
        $data = $this->withHeader('X-Locale', 'ar')->getJson("/api/get_product_detail_api/{$this->item['product']}")->assertOk()->json();

        $this->assertEquals(['price_min' => 200, 'price_max' => 220, 'cost_min' => 150, 'cost_max' => 160], $data['price_range']);

        $matrix = $data['stock_matrix'];
        $this->assertCount(2, $matrix['warehouses']);
        $this->assertEquals(20, $matrix['total']);
        $rows = collect($matrix['rows'])->keyBy('code');
        $this->assertEquals(13, $rows['TEE-WHT-L']['total']);
        $this->assertEquals(10, $rows['TEE-WHT-L']['qty'][$this->b['other']]);
        $this->assertEquals(10, $matrix['totals'][$this->b['warehouse']]);

        $levels = collect($data['price_levels'])->keyBy('name');
        $vip = collect($levels['VIP']['items'])->keyBy('name');
        $this->assertEqualsWithDelta(199, $vip['أبيض / L']['price'], 0.001);
        $this->assertTrue($vip['أبيض / L']['own']);
        $this->assertEqualsWithDelta(190, $vip['أسود / M']['price'], 0.001); // 200 − 5 %
        $this->assertFalse($vip['أسود / M']['own']);
        $half = collect($levels['نص جملة']['items'])->keyBy('name');
        $this->assertEqualsWithDelta(180, $half['أسود / M']['price'], 0.001); // 200 − 10 %, above the 150 minimum

        // Axes: the built-in colour / size, with each variant's value.
        $this->assertSame(['اللون', 'المقاس'], array_column($data['axes'], 'name'));
        $this->assertSame('أبيض', $data['axes'][0]['values'][(string) collect($data['products_variants_data'])->firstWhere('code', 'TEE-WHT-L')['id']]);
    }

    public function test_a_branch_user_sees_only_their_branches(): void
    {
        $this->signIn($this->branchUser(['products_view'], [$this->b['warehouse']]));
        $matrix = $this->getJson("/api/get_product_detail_api/{$this->item['product']}")->assertOk()->json('stock_matrix');

        $this->assertSame([$this->b['warehouse']], array_column($matrix['warehouses'], 'id'));
        $this->assertEquals(10, $matrix['total']);
    }

    public function test_a_single_product_has_specs_and_one_stock_row(): void
    {
        $this->signIn($this->owner());
        $product = DB::table('products')->insertGetId([
            'type' => 'is_single', 'code' => 'WTR-600', 'name' => 'مياه 600 مل', 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'cost' => 4, 'price' => 6, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 0, 'is_active' => 1,
        ]);
        DB::table('product_warehouse')->insert(['product_id' => $product, 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => null, 'qte' => 48, 'manage_stock' => 1]);
        $volume = CatalogAttribute::create(['name' => 'الحجم', 'type' => 'select', 'unit' => 'مل']);
        app(ProductSpecs::class)->sync(Product::findOrFail($product), [$volume->id => '600']);

        $data = $this->getJson("/api/get_product_detail_api/{$product}")->assertOk()->json();
        $this->assertNull($data['price_range']);
        $this->assertSame([], $data['axes']);
        $this->assertSame([['name' => 'الحجم', 'value' => '600', 'unit' => 'مل']], $data['specs']);
        $this->assertCount(1, $data['stock_matrix']['rows']);
        $this->assertEquals(48, $data['stock_matrix']['total']);
        $this->assertCount(1, $data['price_levels'][0]['items']);
    }
}
