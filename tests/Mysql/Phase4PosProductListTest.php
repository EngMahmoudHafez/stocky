<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * pos/get_products_pos used to run two queries per stock row (variant lookup
 * + lazy productVariant), thousands for a full clothing catalogue. The
 * rewrite must keep the JSON identical (oracle: LegacyPosProductList, the
 * old code verbatim) and run a constant number of queries.
 */
class Phase4PosProductListTest extends MysqlTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        DB::table('settings')->update(['enable_multi_pack_selling' => 1]);
        $this->signIn($this->owner());
    }

    /** A catalogue of $models variant products (3 variants each) plus singles, a combo, a service, packs, units, taxes and discounts. */
    private function catalogue(int $models): void
    {
        $dozen = DB::table('units')->insertGetId(['name' => 'دستة', 'ShortName' => 'دستة', 'base_unit' => $this->b['unit'], 'operator' => '*', 'operator_value' => 12]);
        $gram = DB::table('units')->insertGetId(['name' => 'جرام', 'ShortName' => 'جم', 'base_unit' => $this->b['unit'], 'operator' => '/', 'operator_value' => 1000]);

        for ($i = 0; $i < $models; $i++) {
            $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 4 + $i, 300 + $i, [
                'name' => "تيشيرت {$i}", 'image' => "shirt{$i}.jpg,back{$i}.jpg",
                'discount' => $i % 3 === 0 ? 10 : 0, 'discount_method' => $i % 2 ? '1' : '2',
                'TaxNet' => $i % 4 === 0 ? 14 : 0, 'tax_method' => $i % 8 === 0 ? '2' : '1',
                'wholesale_price' => $i % 5 === 0 ? 250 : 0, 'min_price' => $i % 6 === 0 ? 200 : 0,
            ]);
            foreach (['L', 'XL'] as $n => $size) {
                $variant = DB::table('product_variants')->insertGetId([
                    'product_id' => $item['product'], 'name' => "أبيض / {$size}", 'code' => uniqid('V'), 'cost' => 150,
                    'price' => 310 + $n, 'color' => 'أبيض', 'size' => $size,
                    'image' => $n === 0 ? "white{$i}.jpg" : 'no-image.png',
                    'wholesale' => $n === 0 ? 280 : 0, 'min_price' => $n === 1 ? 220 : 0,
                ]);
                DB::table('product_warehouse')->insert(['product_id' => $item['product'], 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => $variant, 'qte' => $n * 2, 'manage_stock' => 1]);
                if ($n === 0) {
                    DB::table('product_packs')->insert(['product_id' => $item['product'], 'product_variant_id' => $variant, 'name' => 'باكت 3', 'multiplier' => 3, 'price' => 900, 'is_active' => 1, 'is_default' => 1]);
                }
            }
        }

        $box = $this->singleProduct('شراب دستة', ['unit_sale_id' => $dozen, 'discount' => 5, 'discount_method' => '2'], 36);
        DB::table('product_packs')->insert(['product_id' => $box, 'product_variant_id' => null, 'name' => 'كرتونة', 'multiplier' => 10, 'price' => 400, 'is_active' => 1, 'is_default' => 0]);
        $this->singleProduct('خيط بالجرام', ['unit_sale_id' => $gram, 'TaxNet' => 5, 'tax_method' => '2'], 2.5);
        $this->singleProduct('طقم كومبو', ['type' => 'is_combo'], 3);
        $this->singleProduct('تقصير بنطلون', ['type' => 'is_service', 'unit_id' => null, 'unit_sale_id' => null, 'unit_purchase_id' => null], 0, 0);
        $this->singleProduct('موقوف', ['not_selling' => 1], 5);
    }

    private function singleProduct(string $name, array $attrs, float $qty, int $manage = 1): int
    {
        $id = DB::table('products')->insertGetId($attrs + [
            'type' => 'is_single', 'code' => uniqid('S'), 'name' => $name, 'Type_barcode' => 'CODE128', 'cost' => 20, 'price' => 60,
            'category_id' => $this->b['category'], 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 0, 'is_active' => 1, 'wholesale_price' => 0, 'min_price' => 0,
        ]);
        DB::table('product_warehouse')->insert(['product_id' => $id, 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => null, 'qte' => $qty, 'manage_stock' => $manage]);

        return $id;
    }

    private function filters(): array
    {
        $base = ['warehouse_id' => $this->b['warehouse']];

        return [
            $base + ['stock' => '1', 'product_service' => '1', 'product_combo' => '1'],
            $base + ['stock' => '1', 'product_service' => '0', 'product_combo' => '0'],
            $base + ['stock' => '0', 'product_service' => '0'],
            $base + ['stock' => '1', 'product_service' => '1', 'product_combo' => '1', 'category_id' => $this->b['category']],
        ];
    }

    public function test_output_is_identical_to_the_old_implementation(): void
    {
        $this->catalogue(4);

        foreach ($this->filters() as $params) {
            $response = $this->getJson('/api/pos/get_products_pos?'.http_build_query($params))->assertOk();
            $expected = LegacyPosProductList::build(Request::create('/api/pos/get_products_pos', 'GET', $params));
            $expected['server_time'] = $response->json('server_time');

            // Compare the bytes the POS receives.
            $this->assertNotEmpty($expected['products']);
            $this->assertSame(response()->json($expected)->getContent(), $response->getContent(), 'Different output for '.http_build_query($params));
        }
    }

    public function test_query_count_does_not_grow_with_the_catalogue(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/pos/get_products_pos?'.http_build_query($this->filters()[0]))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->catalogue(2);
        $count(); // warm-up: per-request caches (settings, permissions)
        $small = $count();
        $this->catalogue(20);
        $large = $count();

        $this->assertSame($small, $large, "Queries: {$small} for a small catalogue, {$large} for a large one.");
    }

    public function test_stock_row_of_a_deleted_variant_no_longer_breaks_the_list(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3);
        $this->catalogue(1);
        DB::table('product_variants')->where('id', $item['variant'])->update(['deleted_at' => now()]);

        $products = $this->getJson('/api/pos/get_products_pos?'.http_build_query($this->filters()[0]))->assertOk()->json('products');

        $this->assertNull(collect($products)->firstWhere('product_variant_id', $item['variant']));
        $this->assertNotEmpty($products);
    }
}
