<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * Bulk price update from the products list: one server code path for the
 * preview and the apply, prices of variant products live on each variant,
 * single products on the product; a row whose new price falls below its
 * minimum selling price is refused with a message, the others are applied.
 */
class Phase4FormsBulkPriceTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private int $jeans;

    private int $shirts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->jeans = DB::table('categories')->insertGetId(['name' => 'بناطيل', 'code' => 'JN']);
        $this->shirts = DB::table('categories')->insertGetId(['name' => 'قمصان', 'code' => 'SH']);
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'category_id' => $this->jeans,
            'price' => ['mode' => 'percent', 'value' => 10],
            'cost' => ['mode' => 'keep'],
            'rounding' => '5',
        ];
    }

    public function test_preview_lists_variant_rows_and_single_products_of_the_filter_only(): void
    {
        $v = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3, 300, ['category_id' => $this->jeans, 'name' => 'جينز سليم']);
        $s = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->jeans, 'name' => 'حزام جلد', 'price' => 101]);
        $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->shirts, 'name' => 'قميص']);
        $this->signIn($this->owner());

        $res = $this->postJson('/api/product_tools/bulk_prices/preview', $this->body())->assertOk();
        $rows = collect($res->json('rows'))->keyBy('key');

        $this->assertCount(2, $rows);
        $this->assertSame(330.0, (float) $rows["v:{$v['variant']}"]['new_price']);   // 300 +10%
        $this->assertSame(110.0, (float) $rows["p:{$s['product']}"]['new_price']);   // 111.1 → nearest 5
        $this->assertSame(150.0, (float) $rows["v:{$v['variant']}"]['new_cost']);    // kept
        // Preview never writes.
        $this->assertSame(300.0, (float) DB::table('product_variants')->where('id', $v['variant'])->value('price'));
    }

    public function test_apply_updates_only_the_confirmed_rows_on_the_right_table(): void
    {
        $v = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3, 300, ['category_id' => $this->jeans]);
        $s = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->jeans, 'price' => 100]);
        $skipped = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->jeans, 'price' => 200]);
        $this->signIn($this->owner());

        $res = $this->postJson('/api/product_tools/bulk_prices/apply', $this->body([
            'price' => ['mode' => 'set', 'value' => 250],
            'cost' => ['mode' => 'amount', 'value' => -10],
            'rounding' => 'none',
            'keys' => ["v:{$v['variant']}", "p:{$s['product']}"],
        ]))->assertOk();

        $this->assertSame(2, $res->json('updated'));
        $this->assertSame(250.0, (float) DB::table('product_variants')->where('id', $v['variant'])->value('price'));
        $this->assertSame(140.0, (float) DB::table('product_variants')->where('id', $v['variant'])->value('cost'));
        $this->assertSame(250.0, (float) DB::table('products')->where('id', $s['product'])->value('price'));
        $this->assertSame(10.0, (float) DB::table('products')->where('id', $s['product'])->value('cost'));
        // Not confirmed in the preview → untouched.
        $this->assertSame(200.0, (float) DB::table('products')->where('id', $skipped['product'])->value('price'));
        // The variant product's own price is not a selling price: untouched.
        $this->assertSame(300.0, (float) DB::table('products')->where('id', $v['product'])->value('price'));
    }

    public function test_row_below_min_price_is_refused_with_a_message_and_others_apply(): void
    {
        $v = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3, 300, ['category_id' => $this->jeans, 'name' => 'جينز']);
        DB::table('product_variants')->where('id', $v['variant'])->update(['min_price' => 280]);
        $s = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->jeans, 'price' => 100, 'min_price' => 50]);
        $this->signIn($this->owner());

        $body = $this->body(['price' => ['mode' => 'percent', 'value' => -20], 'rounding' => 'none']);
        $preview = collect($this->postJson('/api/product_tools/bulk_prices/preview', $body)->assertOk()->json('rows'))->keyBy('key');
        $this->assertNotEmpty($preview["v:{$v['variant']}"]['error']);
        $this->assertNull($preview["p:{$s['product']}"]['error']);

        $res = $this->postJson('/api/product_tools/bulk_prices/apply', $body + ['keys' => ["v:{$v['variant']}", "p:{$s['product']}"]])->assertOk();
        $this->assertSame(1, $res->json('updated'));
        $this->assertCount(1, $res->json('rejected'));
        $this->assertSame("v:{$v['variant']}", $res->json('rejected.0.key'));
        $this->assertNotEmpty($res->json('rejected.0.error'));

        $this->assertSame(300.0, (float) DB::table('product_variants')->where('id', $v['variant'])->value('price'));
        $this->assertSame(80.0, (float) DB::table('products')->where('id', $s['product'])->value('price'));
    }

    public function test_negative_results_are_refused(): void
    {
        $s = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->jeans, 'price' => 100]);
        $this->signIn($this->owner());

        $res = $this->postJson('/api/product_tools/bulk_prices/apply', $this->body([
            'price' => ['mode' => 'amount', 'value' => -150], 'rounding' => 'none', 'keys' => ["p:{$s['product']}"],
        ]))->assertOk();
        $this->assertSame(0, $res->json('updated'));
        $this->assertSame(100.0, (float) DB::table('products')->where('id', $s['product'])->value('price'));
    }

    public function test_search_and_brand_filters(): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'العراقي']);
        $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->shirts, 'name' => 'قميص كتان', 'brand_id' => $brand]);
        $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 3, ['category_id' => $this->shirts, 'name' => 'قميص بولو']);
        $v = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3, 300, ['category_id' => $this->jeans]);
        DB::table('product_variants')->where('id', $v['variant'])->update(['code' => 'JN-BLK-32']);
        $this->signIn($this->owner());

        $rows = $this->postJson('/api/product_tools/bulk_prices/preview', $this->body(['category_id' => null, 'brand_id' => $brand]))->assertOk()->json('rows');
        $this->assertCount(1, $rows);

        $rows = $this->postJson('/api/product_tools/bulk_prices/preview', $this->body(['category_id' => null, 'search' => 'JN-BLK']))->assertOk()->json('rows');
        $this->assertSame(["v:{$v['variant']}"], array_column($rows, 'key'));
    }

    public function test_requires_products_edit_and_valid_input(): void
    {
        $this->signIn($this->userWith(['products_view']));
        $this->postJson('/api/product_tools/bulk_prices/preview', $this->body())->assertForbidden();
        $this->postJson('/api/product_tools/bulk_prices/apply', $this->body(['keys' => ['p:1']]))->assertForbidden();

        $this->signIn($this->userWith(['products_edit']));
        $this->postJson('/api/product_tools/bulk_prices/preview', $this->body(['price' => ['mode' => 'double', 'value' => 1]]))->assertStatus(422);
        $this->postJson('/api/product_tools/bulk_prices/preview', $this->body(['price' => ['mode' => 'keep'], 'cost' => ['mode' => 'keep']]))->assertStatus(422);
        $this->postJson('/api/product_tools/bulk_prices/apply', $this->body())->assertStatus(422); // keys required
    }
}
