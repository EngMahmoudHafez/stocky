<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * A barcode per selling pack (box, carton): saved with the product, unique
 * like any item code, and found by the POS list, the F10 price check and the
 * sale form scan, which starts the line on that pack.
 */
class PackBarcodesTest extends MysqlTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        (require base_path('database/migrations/2026_12_12_100005_add_barcode_to_product_packs.php'))->up();
        DB::table('settings')->update(['enable_multi_pack_selling' => 1]);
        $this->signIn($this->owner());
        $this->withHeader('X-Locale', 'ar');
    }

    private function payload(string $code, array $packs, array $extra = []): array
    {
        return $extra + [
            'name' => 'مياه معدنية', 'code' => $code, 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_single', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'stock_alert' => 0, 'is_variant' => 'false', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false', 'warehouses' => json_encode([]),
            'cost' => 4, 'price' => 6,
            'packs' => json_encode($packs, JSON_UNESCAPED_UNICODE),
        ];
    }

    private function packs(array $cartons): array
    {
        $rows = [['id' => null, 'name' => 'قطعة', 'barcode' => 'IGNORED', 'multiplier' => 1, 'price' => 6, 'is_active' => true, 'is_default' => true]];
        foreach ($cartons as $name => [$barcode, $multiplier, $price]) {
            $rows[] = ['id' => null, 'name' => $name, 'barcode' => $barcode, 'multiplier' => $multiplier, 'price' => $price, 'is_active' => true, 'is_default' => false];
        }

        return $rows;
    }

    private function create(string $code, array $cartons): int
    {
        $this->postJson('/api/products', $this->payload($code, $this->packs($cartons)))->assertOk();

        return (int) DB::table('products')->where('code', $code)->whereNull('deleted_at')->value('id');
    }

    private function stock(int $product, float $qty): void
    {
        DB::table('product_warehouse')->updateOrInsert(
            ['product_id' => $product, 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => null],
            ['qte' => $qty, 'manage_stock' => 1, 'deleted_at' => null],
        );
    }

    private function errors($response): string
    {
        return implode(' | ', array_merge(...array_values($response->json('errors') ?? [[]])));
    }

    public function test_a_carton_barcode_is_saved_and_the_default_pack_has_none(): void
    {
        $product = $this->create('WTR-1', ['شرنك 6' => ['WTR-6', 6, 33], 'كرتونة' => ['WTR-24', 24, 120]]);

        $packs = DB::table('product_packs')->where('product_id', $product)->whereNull('deleted_at')->orderBy('multiplier')->get();
        $this->assertSame([null, 'WTR-6', 'WTR-24'], $packs->pluck('barcode')->all());

        $edit = $this->getJson("/api/products/{$product}/edit")->assertOk()->json('product.packs');
        $this->assertEqualsCanonicalizing([null, 'WTR-6', 'WTR-24'], array_column($edit, 'barcode'));
    }

    public function test_pack_barcodes_are_unique_like_any_item_code(): void
    {
        $this->create('WTR-1', ['كرتونة' => ['WTR-24', 24, 120]]);

        $own = $this->postJson('/api/products', $this->payload('JUC-1', $this->packs(['كرتونة' => ['JUC-1', 12, 90]])))->assertStatus(422);
        $this->assertStringContainsString('نفس كود الصنف', $this->errors($own));

        $repeated = $this->postJson('/api/products', $this->payload('JUC-1', $this->packs(['علبة' => ['JUC-X', 6, 50], 'كرتونة' => ['juc-x', 12, 90]])))->assertStatus(422);
        $this->assertStringContainsString('متكرر', $this->errors($repeated));

        foreach (['WTR-1', 'WTR-24'] as $taken) {
            $clash = $this->postJson('/api/products', $this->payload('JUC-1', $this->packs(['كرتونة' => [$taken, 12, 90]])))->assertStatus(422);
            $this->assertStringContainsString("{$taken} مستخدم", $this->errors($clash));
        }

        // …and an item code may not be another product's carton barcode.
        $code = $this->postJson('/api/products', $this->payload('WTR-24', $this->packs([])))->assertStatus(422);
        $this->assertStringContainsString('لعبوة', $this->errors($code));

        $this->assertSame(1, DB::table('products')->whereNull('deleted_at')->count());
    }

    public function test_two_packs_swap_barcodes_and_a_deleted_product_frees_them(): void
    {
        $product = $this->create('WTR-1', ['شرنك 6' => ['AAA', 6, 33], 'كرتونة' => ['BBB', 24, 120]]);
        $ids = DB::table('product_packs')->where('product_id', $product)->where('is_default', 0)->orderBy('multiplier')->pluck('id')->all();

        $packs = $this->packs(['شرنك 6' => ['BBB', 6, 33], 'كرتونة' => ['AAA', 24, 120]]);
        $packs[0]['id'] = (int) DB::table('product_packs')->where('product_id', $product)->where('is_default', 1)->value('id');
        [$packs[1]['id'], $packs[2]['id']] = $ids;
        $this->putJson("/api/products/{$product}", $this->payload('WTR-1', $packs))->assertOk();

        $this->assertSame(['BBB', 'AAA'], DB::table('product_packs')->whereIn('id', $ids)->orderBy('multiplier')->pluck('barcode')->all());

        $this->deleteJson("/api/products/{$product}")->assertOk();
        $this->create('WTR-2', ['كرتونة' => ['AAA', 24, 120]]);
    }

    public function test_the_pos_price_check_and_sale_form_find_the_carton(): void
    {
        $product = $this->create('WTR-1', ['كرتونة' => ['WTR-24', 24, 120]]);
        $this->stock($product, 100);

        $tile = collect($this->getJson("/api/pos/get_products_pos?warehouse_id={$this->b['warehouse']}&stock=1&product_service=1&product_combo=1")
            ->assertOk()->json('products'))->firstWhere('id', $product);
        $this->assertSame('WTR-24', collect($tile['packs'])->firstWhere('is_default', false)['barcode']);

        $check = $this->getJson('/api/pos/price-check?q=WTR-24')->assertOk()->json('results.0');
        $this->assertSame($product, $check['product_id']);
        $this->assertStringContainsString('كرتونة', $check['name']);
        $this->assertEquals(120, $check['price']);

        $rows = $this->getJson("/api/get_Products_by_warehouse/{$this->b['warehouse']}?stock=1&is_sale=1&product_service=1&product_combo=1&search=WTR-24&limit=10")
            ->assertOk()->json();
        $this->assertCount(1, $rows);
        $carton = (int) DB::table('product_packs')->where('barcode', 'WTR-24')->value('id');
        $this->assertSame($carton, $rows[0]['scan_pack_id']);

        // Other forms (purchases…) don't scan pack barcodes.
        $this->assertSame([], $this->getJson("/api/get_Products_by_warehouse/{$this->b['warehouse']}?stock=1&search=WTR-24&limit=10")->assertOk()->json());
    }

    public function test_a_variant_product_keeps_a_carton_barcode_per_variant(): void
    {
        $variants = [
            ['text' => 'أحمر', 'code' => 'CUP-RED', 'cost' => 2, 'price' => 5, 'wholesale' => 0, 'color' => 'أحمر', 'size' => null],
            ['text' => 'أزرق', 'code' => 'CUP-BLU', 'cost' => 2, 'price' => 5, 'wholesale' => 0, 'color' => 'أزرق', 'size' => null],
        ];
        $packs = fn (string $barcode) => [
            ['id' => null, 'name' => 'قطعة', 'multiplier' => 1, 'price' => 5, 'is_active' => true, 'is_default' => true, 'variant_name' => 'أحمر'],
            ['id' => null, 'name' => 'كرتونة', 'barcode' => $barcode, 'multiplier' => 12, 'price' => 55, 'is_active' => true, 'is_default' => false, 'variant_name' => 'أحمر'],
        ];
        $payload = fn (string $barcode) => $this->payload('CUP', $packs($barcode), [
            'type' => 'is_variant', 'is_variant' => 'true', 'name' => 'كوباية',
            'variants' => json_encode($variants, JSON_UNESCAPED_UNICODE),
        ]);

        $clash = $this->postJson('/api/products', $payload('CUP-BLU'))->assertStatus(422);
        $this->assertStringContainsString('نفس كود الصنف أو كود متغير', $this->errors($clash));

        $this->postJson('/api/products', $payload('CUP-RED-12'))->assertOk();
        $product = (int) DB::table('products')->where('code', 'CUP')->value('id');
        $red = (int) DB::table('product_variants')->where('code', 'CUP-RED')->value('id');
        $this->assertSame('CUP-RED-12', DB::table('product_packs')->where('product_id', $product)->where('product_variant_id', $red)->where('is_default', 0)->value('barcode'));

        // Saving the product again (as the form does) keeps it.
        $edit = $this->getJson("/api/products/{$product}/edit")->assertOk()->json('product');
        $again = $this->payload('CUP', $edit['packs'], [
            'type' => 'is_variant', 'is_variant' => 'true', 'name' => 'كوباية',
            // the edit form sends the variants as an array
            'variants' => array_map(fn ($v) => $v + ['id' => (int) DB::table('product_variants')->where('code', $v['code'])->value('id'), 'product_id' => $product], $variants),
        ]);
        $this->putJson("/api/products/{$product}", $again)->assertOk();
        $this->assertSame('CUP-RED-12', DB::table('product_packs')->where('product_id', $product)->where('product_variant_id', $red)->where('is_default', 0)->whereNull('deleted_at')->value('barcode'));
    }

    public function test_feature_off_leaves_pack_barcodes_out_of_scans(): void
    {
        $product = $this->create('WTR-1', ['كرتونة' => ['WTR-24', 24, 120]]);
        $this->stock($product, 100);
        DB::table('settings')->update(['enable_multi_pack_selling' => 0]);

        $this->assertSame([], $this->getJson('/api/pos/price-check?q=WTR-24')->assertOk()->json('results'));
        $this->assertSame([], $this->getJson("/api/get_Products_by_warehouse/{$this->b['warehouse']}?stock=1&is_sale=1&search=WTR-24&limit=10")->assertOk()->json());
    }
}
