<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\CustomerTierPricing;
use Illuminate\Support\Facades\DB;

/**
 * POS lookups:
 * - pos/variant-matrix: size × colour grid of one product with branch stock,
 *   the customer's tier price, and the same get_products_pos row the cart adds.
 * - pos/price-check: search + prices (retail / wholesale / tiers) and stock in
 *   every branch the user may see.
 */
class PosLookupTest extends MysqlTestCase
{
    use InventoryHelpers;
    use StoreTestHelpers;

    private array $b;

    private int $product;

    /** @var array<string, int> "colour / size" => variant id */
    private array $v = [];

    protected function setUp(): void
    {
        parent::setUp();
        CustomerTierPricing::reset();
        $this->b = $this->retailBasics();

        $this->product = DB::table('products')->insertGetId([
            'type' => 'is_variant', 'code' => 'TSH100', 'name' => 'تيشيرت بولو', 'Type_barcode' => 'CODE128',
            // A variant product is saved with price 0 on the parent (ProductsController): prices live on the variants.
            'category_id' => $this->b['category'], 'cost' => 0, 'price' => 0, 'wholesale_price' => 0,
            'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 1, 'is_active' => 1,
        ]);
        // Created L before M on purpose: the grid orders sizes S, M, L, XL…
        $stock = [
            ['فحمي', 'L', 0, 4], ['فحمي', 'M', 5, 7], ['أبيض', 'L', 2, 0], ['أبيض', 'M', 3, 1],
        ];
        foreach ($stock as $i => [$color, $size, $here, $there]) {
            $id = DB::table('product_variants')->insertGetId([
                'product_id' => $this->product, 'name' => "{$color} / {$size}", 'code' => 'TSH100-'.$i, 'cost' => 100,
                'price' => $color === 'أبيض' && $size === 'L' ? 220 : 200, 'wholesale' => 150, 'color' => $color, 'size' => $size,
            ]);
            $this->v["{$color} / {$size}"] = $id;
            foreach ([$this->b['warehouse'] => $here, $this->b['other'] => $there] as $warehouse => $qty) {
                DB::table('product_warehouse')->insert([
                    'product_id' => $this->product, 'warehouse_id' => $warehouse, 'product_variant_id' => $id, 'qte' => $qty, 'manage_stock' => 1,
                ]);
            }
        }
    }

    private function tier(string $name, string $type, float $pct): int
    {
        return DB::table('customer_tiers')->insertGetId([
            'name' => $name, 'price_type' => $type, 'discount_pct' => $pct, 'is_active' => 1, 'sort_order' => 90,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function matrix(?int $clientId = null, ?int $warehouseId = null)
    {
        return $this->getJson('/api/pos/variant-matrix/'.$this->product.'?'.http_build_query(array_filter([
            'warehouse_id' => $warehouseId ?? $this->b['warehouse'], 'client_id' => $clientId,
        ])));
    }

    private function cell(array $json, string $key): array
    {
        return collect($json['variants'])->firstWhere('id', $this->v[$key]);
    }

    public function test_matrix_has_colour_rows_size_columns_branch_stock_and_tier_price(): void
    {
        $this->signIn($this->owner());
        DB::table('clients')->where('id', $this->b['client'])->update(['customer_tier_id' => $this->tier('نص جملة اختبار', 'retail', 10)]);

        $json = $this->matrix($this->b['client'])->assertOk()->json();

        $this->assertSame('matrix', $json['layout']);
        $this->assertSame(['فحمي', 'أبيض'], $json['colors']);
        $this->assertSame(['M', 'L'], $json['sizes']);
        $this->assertFalse($json['allow_overselling']);
        $this->assertSame('نص جملة اختبار', $json['tier']['name']);
        $this->assertSame('قطعة', $json['product']['unit']);

        $blackM = $this->cell($json, 'فحمي / M');
        $this->assertSame(['فحمي', 'M'], [$blackM['color'], $blackM['size']]);
        $this->assertEquals(5, $blackM['stock'], 'Stock of this branch only.');
        $this->assertEquals(180, $blackM['price'], 'Retail 200 − 10 % tier.');
        $this->assertEquals(200, $blackM['retail_price']);
        $this->assertEquals(150, $blackM['wholesale_price']);
        $this->assertTrue($blackM['tier_applied']);
        $this->assertTrue($blackM['sellable']);

        $blackL = $this->cell($json, 'فحمي / L');
        $this->assertEquals(0, $blackL['stock']);
        $this->assertFalse($blackL['sellable'], 'Sold out and overselling off: the POS would not add it.');
        $this->assertNull($blackL['row']);

        // The cart payload is exactly the POS grid row (same prices, stock, packs).
        $grid = collect($this->getJson('/api/pos/get_products_pos?'.http_build_query([
            'warehouse_id' => $this->b['warehouse'], 'stock' => '1', 'product_service' => '1', 'product_combo' => '1', 'category_id' => '', 'brand_id' => '',
        ]))->assertOk()->json('products'))->firstWhere('product_variant_id', $this->v['فحمي / M']);
        $this->assertSame($grid, $blackM['row']);
        $this->assertEquals(200, $blackM['row']['Unit_price'], 'The row keeps the retail price: the cart applies the tier itself.');
    }

    public function test_matrix_without_a_tier_shows_retail_and_sells_sold_out_pieces_when_overselling_is_on(): void
    {
        $this->signIn($this->owner());
        DB::table('pos_settings')->update(['allow_overselling' => 1]);

        $json = $this->matrix($this->b['client'])->assertOk()->json();

        $this->assertNull($json['tier']);
        $this->assertTrue($json['allow_overselling']);
        $blackL = $this->cell($json, 'فحمي / L');
        $this->assertEquals(200, $blackL['price']);
        $this->assertFalse($blackL['tier_applied']);
        $this->assertTrue($blackL['sellable']);
        $this->assertSame($this->v['فحمي / L'], $blackL['row']['product_variant_id']);
    }

    public function test_matrix_reads_axes_from_names_and_falls_back_to_a_flat_list(): void
    {
        $this->signIn($this->owner());
        DB::table('product_variants')->where('product_id', $this->product)->update(['color' => null, 'size' => null]);

        $json = $this->matrix()->assertOk()->json();
        $this->assertSame('matrix', $json['layout'], 'Parsed from "colour / size" names.');
        $this->assertSame(['M', 'L'], $json['sizes']);

        DB::table('product_variants')->where('id', $this->v['أبيض / L'])->update(['name' => 'أبيض طويل']);
        $json = $this->matrix()->assertOk()->json();
        $this->assertSame('list', $json['layout']);
        $this->assertSame([], $json['colors']);
        $this->assertCount(4, $json['variants']);
    }

    public function test_lookups_need_the_pos_permission(): void
    {
        $this->signIn($this->userWith(['Sales_view'], ['is_all_warehouses' => 1]));

        $this->matrix()->assertForbidden();
        $this->getJson('/api/pos/price-check?q=TSH')->assertForbidden();
        $this->getJson('/api/pos/price-check/'.$this->product)->assertForbidden();
    }

    public function test_matrix_is_limited_to_the_cashiers_branches(): void
    {
        $this->signIn($this->branchUser(['Pos_view'], [$this->b['warehouse']]));

        $this->matrix()->assertOk();
        $this->matrix(null, $this->b['other'])->assertForbidden();
    }

    public function test_price_check_search_finds_by_barcode_and_by_name(): void
    {
        $this->signIn($this->owner());

        $byCode = $this->getJson('/api/pos/price-check?q=TSH100-1')->assertOk()->json('results');
        $this->assertSame($this->v['فحمي / M'], $byCode[0]['variant_id'], 'Exact barcode first.');

        $byName = $this->getJson('/api/pos/price-check?q='.urlencode('بولو'))->assertOk()->json('results');
        $this->assertSame($this->product, $byName[0]['product_id']);
        $this->assertNull($byName[0]['variant_id']);
        $this->assertFalse($byName[0]['exact']);
        $this->assertEquals([200, 220], [$byName[0]['price'], $byName[0]['price_max']], 'Variants\' range, not the parent\'s 0.');
        $this->assertTrue($byCode[0]['exact']);
        $this->assertLessThanOrEqual(10, count($byName));

        $this->assertSame([], $this->getJson('/api/pos/price-check?q=')->assertOk()->json('results'));
    }

    public function test_price_check_shows_prices_tiers_and_stock_in_every_branch(): void
    {
        $this->signIn($this->owner());
        $this->tier('جملة اختبار', 'wholesale', 0);

        $json = $this->getJson('/api/pos/price-check/'.$this->product.'?variant_id='.$this->v['فحمي / M'])->assertOk()->json();

        $this->assertSame('[فحمي / M]تيشيرت بولو', $json['product']['name']);
        $this->assertEquals(200, $json['prices']['retail']);
        $this->assertEquals(150, $json['prices']['wholesale']);
        $this->assertEquals(150, collect($json['prices']['tiers'])->firstWhere('name', 'جملة اختبار')['price']);
        $this->assertArrayNotHasKey('cost', $json['prices']);

        $stock = collect($json['stock'])->pluck('qty', 'warehouse_id');
        $this->assertEquals(5, $stock[$this->b['warehouse']]);
        $this->assertEquals(7, $stock[$this->b['other']]);
        $this->assertEquals(12, $json['total_stock']);

        // Whole product: all variants summed per branch.
        $all = $this->getJson('/api/pos/price-check/'.$this->product)->assertOk()->json();
        $this->assertEquals(10, collect($all['stock'])->firstWhere('warehouse_id', $this->b['warehouse'])['qty']);
        $this->assertEquals(12, collect($all['stock'])->firstWhere('warehouse_id', $this->b['other'])['qty']);
        $this->assertCount(4, $all['variants']);
        $this->assertEquals(['min' => 200, 'max' => 220], $all['prices']['retail_range']);
        $this->assertEquals(200, $all['prices']['retail']);
        $this->assertEquals(150, $all['prices']['wholesale']);
        $tier = collect($all['prices']['tiers'])->firstWhere('name', 'جملة اختبار');
        $this->assertEquals([150, 150], [$tier['price'], $tier['price_max']]);
    }

    public function test_price_check_shows_only_the_branches_the_user_may_see(): void
    {
        $this->signIn($this->branchUser(['Pos_view'], [$this->b['warehouse']]));

        $json = $this->getJson('/api/pos/price-check/'.$this->product.'?variant_id='.$this->v['فحمي / M'])->assertOk()->json();

        $this->assertSame([$this->b['warehouse']], collect($json['stock'])->pluck('warehouse_id')->all());
        $this->assertEquals(5, $json['total_stock']);
    }

    public function test_price_check_subtracts_online_reservations_unless_overselling_is_on(): void
    {
        $this->signIn($this->owner());
        $variant = $this->v['فحمي / M'];
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->product, 'product_variant_id' => $variant, 'qty' => 2, 'price' => 200],
        ]);
        DB::table('stock_reservations')->insert([
            'online_order_id' => $order->id, 'warehouse_id' => $this->b['warehouse'], 'product_id' => $this->product,
            'product_variant_id' => $variant, 'qty' => 2, 'expires_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $here = fn () => collect($this->getJson('/api/pos/price-check/'.$this->product.'?variant_id='.$variant)->assertOk()->json('stock'))
            ->firstWhere('warehouse_id', $this->b['warehouse'])['qty'];

        $this->assertEquals(3, $here(), '5 on hand − 2 held for an online order.');
        $this->assertEquals(3, $this->cell($this->matrix()->json(), 'فحمي / M')['stock'], 'Same rule as the POS grid.');

        DB::table('pos_settings')->update(['allow_overselling' => 1]);
        $this->assertEquals(5, $here());
    }
}
