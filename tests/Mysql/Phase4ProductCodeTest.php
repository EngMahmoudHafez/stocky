<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A code (barcode) belongs to one live product or variant across both tables:
 * validated with Arabic messages and backed by unique indexes on the live
 * codes. Soft-deleted rows do not block a code.
 */
class Phase4ProductCodeTest extends MysqlTestCase
{
    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        $this->signIn($this->owner());
        $this->withHeader('X-Locale', 'ar');
    }

    private function single(array $extra = []): array
    {
        return $extra + [
            'name' => 'بنطلون جينز', 'code' => uniqid('J'), 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_single', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'cost' => 200, 'price' => 450, 'stock_alert' => 0, 'is_variant' => 'false', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false', 'warehouses' => json_encode([]),
        ];
    }

    private function withVariants(array $codes, array $extra = []): array
    {
        $variants = array_map(fn ($code) => ['text' => 'لون '.$code, 'code' => $code, 'cost' => 150, 'price' => 350], $codes);

        return $this->single($extra + ['type' => 'is_variant', 'is_variant' => 'true', 'variants' => json_encode($variants, JSON_UNESCAPED_UNICODE)]);
    }

    private function variantCode(): string
    {
        return (string) DB::table('product_variants')->where('id', $this->item['variant'])->value('code');
    }

    private function productCode(): string
    {
        return (string) DB::table('products')->where('id', $this->item['product'])->value('code');
    }

    /** Edit payload for the fixture product with the given variants (id => code, or code for a new one). */
    private function editPayload(array $variants, array $extra = []): array
    {
        $rows = [];
        foreach ($variants as $id => $code) {
            $rows[] = (is_int($id) && $id > 0 ? ['id' => $id, 'product_id' => $this->item['product']] : [])
                + ['text' => 'لون '.$code, 'code' => $code, 'cost' => 150, 'price' => 349];
        }

        return $extra + [
            'code' => $this->productCode(), 'name' => 'تيشيرت قطن', 'category_id' => $this->b['category'], 'tax_method' => '1',
            'discount_method' => '1', 'type' => 'is_variant', 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'],
            'unit_purchase_id' => $this->b['unit'], 'Type_barcode' => 'CODE128', 'TaxNet' => 0, 'stock_alert' => 0,
            'variants' => $rows,
        ];
    }

    private function errors($response): string
    {
        return implode(' | ', array_merge(...array_values($response->json('errors') ?? [[]])));
    }

    public function test_product_code_used_by_another_product_or_any_variant_is_refused_in_arabic(): void
    {
        $response = $this->postJson('/api/products', $this->single(['code' => $this->productCode()]))->assertStatus(422);
        $this->assertStringContainsString('مستخدم لصنف تاني', $this->errors($response));

        $response = $this->postJson('/api/products', $this->single(['code' => strtolower($this->variantCode()).' ']))->assertStatus(422);
        $this->assertStringContainsString('باركود للون/مقاس', $this->errors($response));
    }

    public function test_variant_codes_must_be_new_unique_and_different_from_the_product_code(): void
    {
        $this->postJson('/api/products', $this->withVariants([$this->productCode()]))->assertStatus(422);
        $this->postJson('/api/products', $this->withVariants([$this->variantCode()]))->assertStatus(422);

        $response = $this->postJson('/api/products', $this->withVariants(['RED-1', 'red-1 ']))->assertStatus(422);
        $this->assertStringContainsString('كود متكرر', $this->errors($response));

        $response = $this->postJson('/api/products', $this->withVariants(['SAME-1'], ['code' => 'SAME-1']))->assertStatus(422);
        $this->assertStringContainsString('نفس كود الصنف', $this->errors($response));

        $this->postJson('/api/products', $this->withVariants(['BLUE-1', 'BLUE-2'], ['code' => 'MODEL-1']))->assertOk();
        $this->assertSame(2, DB::table('product_variants')->whereIn('code', ['BLUE-1', 'BLUE-2'])->count());
    }

    public function test_codes_of_deleted_products_and_variants_can_be_reused(): void
    {
        $code = $this->productCode();
        $variantCode = $this->variantCode();
        DB::table('products')->where('id', $this->item['product'])->update(['deleted_at' => now()]);
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['deleted_at' => now()]);

        $this->postJson('/api/products', $this->withVariants([$variantCode], ['code' => $code]))->assertOk();
    }

    public function test_editing_keeps_working_and_checks_other_products(): void
    {
        $this->putJson("/api/products/{$this->item['product']}", $this->editPayload([$this->item['variant'] => $this->variantCode()]))->assertOk();

        $other = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        $otherCode = (string) DB::table('product_variants')->where('id', $other['variant'])->value('code');
        $this->putJson("/api/products/{$this->item['product']}", $this->editPayload([$this->item['variant'] => $otherCode]))->assertStatus(422);
        $this->putJson("/api/products/{$this->item['product']}", $this->editPayload(
            [$this->item['variant'] => $this->variantCode()],
            ['code' => (string) DB::table('products')->where('id', $other['product'])->value('code')]
        ))->assertStatus(422);
    }

    public function test_a_legacy_product_sharing_its_code_with_its_own_variant_stays_editable(): void
    {
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['code' => $this->productCode()]);

        $this->putJson("/api/products/{$this->item['product']}", $this->editPayload([$this->item['variant'] => $this->productCode()]))->assertOk();
    }

    public function test_removing_a_variant_and_reusing_its_code_in_the_same_edit_works(): void
    {
        $code = $this->variantCode();

        $this->putJson("/api/products/{$this->item['product']}", $this->editPayload(['new' => $code]))->assertOk();

        $this->assertNotNull(DB::table('product_variants')->where('id', $this->item['variant'])->value('deleted_at'));
        $this->assertSame(1, DB::table('product_variants')->where('product_id', $this->item['product'])->whereNull('deleted_at')->where('code', $code)->count());
    }

    public function test_swapping_codes_between_own_variants_is_refused_with_a_clear_message(): void
    {
        $second = DB::table('product_variants')->insertGetId([
            'product_id' => $this->item['product'], 'name' => 'أبيض / L', 'code' => uniqid('V'), 'cost' => 150, 'price' => 349,
        ]);
        $a = $this->variantCode();
        $b = (string) DB::table('product_variants')->where('id', $second)->value('code');

        $response = $this->putJson("/api/products/{$this->item['product']}", $this->editPayload([$this->item['variant'] => $b, $second => $a]))->assertStatus(422);
        $this->assertStringContainsString('على خطوتين', $this->errors($response));
    }

    public function test_duplicating_a_product_still_works(): void
    {
        $this->postJson("/api/products/{$this->item['product']}/duplicate")->assertSuccessful();

        $this->assertSame(2, DB::table('products')->where('name', 'تيشيرت قطن')->count());
    }

    public function test_database_refuses_a_second_live_code_but_not_a_deleted_one(): void
    {
        $code = $this->productCode();
        $row = fn (array $attrs) => $attrs + [
            'type' => 'is_single', 'name' => 'نسخة', 'Type_barcode' => 'CODE128', 'cost' => 1, 'price' => 1,
            'category_id' => $this->b['category'], 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'],
            'unit_purchase_id' => $this->b['unit'], 'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 0, 'is_active' => 1,
        ];

        DB::table('products')->insert($row(['code' => $code, 'deleted_at' => now()]));

        $this->expectException(QueryException::class);
        DB::table('products')->insert($row(['code' => strtoupper($code)]));
    }

    public function test_exact_barcode_lookup_uses_an_index(): void
    {
        foreach (['products', 'product_variants'] as $table) {
            $leading = collect(\Illuminate\Support\Facades\Schema::getIndexes($table))->map(fn ($index) => strtolower($index['columns'][0]));
            $this->assertContains('code', $leading->all(), "{$table}.code has no index: barcode lookups scan the table");
            $this->assertContains('active_code', $leading->all(), "{$table}.active_code unique index missing");
        }
    }
}
