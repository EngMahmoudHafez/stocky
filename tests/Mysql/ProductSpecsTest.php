<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Imports\ProductImport;
use App\Models\Product;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use Illuminate\Support\Facades\DB;

/**
 * Product specs («المواصفات»): one value per attribute for the whole product.
 * «الخامة» / «الموسم» are built-in specs that keep the material / season
 * columns filled; older requests that only send those columns still link.
 */
class ProductSpecsTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        VariantAxes::reset();
        ProductSpecs::reset();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
        $this->withHeader('X-Locale', 'ar');
        $this->migrate();
    }

    private function migrate(): void
    {
        (require base_path('database/migrations/2026_12_12_100001_create_catalog_attributes.php'))->up();
        (require base_path('database/migrations/2026_12_12_100003_create_product_spec_values.php'))->up();
    }

    private function builtIn(string $code): int
    {
        return (int) DB::table('catalog_attributes')->where('code', $code)->value('id');
    }

    private function attribute(string $name, array $values = [], ?string $unit = null): int
    {
        $this->postJson('/api/catalog_attributes', [
            'name' => $name, 'type' => 'select', 'unit' => $unit, 'values' => array_map(fn ($v) => ['value' => $v], $values),
        ])->assertOk();

        return (int) DB::table('catalog_attributes')->where('name', $name)->value('id');
    }

    /** A single (no variants) product with the given specs; null sends no specs key (older clients). */
    private function payload(?array $specs, array $extra = []): array
    {
        $payload = $extra + [
            'name' => 'شاحن سريع', 'code' => uniqid('P'), 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_single', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'stock_alert' => 0, 'is_variant' => 'false', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false', 'warehouses' => json_encode([]),
            'cost' => 100, 'price' => 150,
        ];
        if ($specs !== null) {
            $payload['specs'] = json_encode(array_map(fn ($id, $value) => ['attribute_id' => $id, 'value' => $value], array_keys($specs), $specs), JSON_UNESCAPED_UNICODE);
        }

        return $payload;
    }

    private function create(?array $specs, array $extra = []): int
    {
        $payload = $this->payload($specs, $extra);
        $this->postJson('/api/products', $payload)->assertOk();

        return (int) DB::table('products')->where('code', $payload['code'])->value('id');
    }

    private function specs(int $productId): array
    {
        return DB::table('product_spec_values as s')->join('catalog_attribute_values as v', 'v.id', '=', 's.catalog_attribute_value_id')
            ->where('s.product_id', $productId)->orderBy('s.position')->pluck('v.value', 's.catalog_attribute_id')->all();
    }

    public function test_a_product_gets_the_shops_specs_and_material_fills_the_column(): void
    {
        $origin = $this->attribute('بلد المنشأ', ['الصين']);
        $material = $this->builtIn('material');

        // «بلاستيك» is new: typed in the product form, created on save.
        $id = $this->create([$origin => 'الصين', $material => 'بلاستيك']);

        $this->assertSame([$origin => 'الصين', $material => 'بلاستيك'], $this->specs($id));
        $this->assertSame(['بلاستيك', null], [DB::table('products')->where('id', $id)->value('material'), DB::table('products')->where('id', $id)->value('season')]);
        $this->assertTrue(DB::table('catalog_attribute_values')->where('catalog_attribute_id', $material)->where('value', 'بلاستيك')->exists());

        $this->getJson("/api/products/{$id}/edit")->assertOk()
            ->assertJsonPath('product.specs', [['attribute_id' => $origin, 'value' => 'الصين'], ['attribute_id' => $material, 'value' => 'بلاستيك']]);
    }

    public function test_editing_replaces_the_specs_and_clears_a_removed_material(): void
    {
        $origin = $this->attribute('بلد المنشأ');
        $id = $this->create([$this->builtIn('material') => 'قطن', $origin => 'مصر']);
        $code = DB::table('products')->where('id', $id)->value('code');

        $this->putJson("/api/products/{$id}", $this->payload([$origin => 'تركيا', $this->builtIn('season') => 'شتوي 2026'], ['code' => $code]))->assertOk();

        $this->assertSame([$origin => 'تركيا', $this->builtIn('season') => 'شتوي 2026'], $this->specs($id));
        $product = DB::table('products')->where('id', $id)->first();
        $this->assertSame([null, 'شتوي 2026'], [$product->material, $product->season]);
    }

    public function test_older_requests_with_material_and_season_link_the_built_in_specs(): void
    {
        $id = $this->create(null, ['material' => 'جلد', 'season' => 'صيفي']);

        $this->assertSame([$this->builtIn('material') => 'جلد', $this->builtIn('season') => 'صيفي'], $this->specs($id));
    }

    public function test_a_variant_attribute_cannot_also_be_a_spec(): void
    {
        $color = $this->builtIn('color');
        $payload = $this->payload([$color => 'أسود'], [
            'type' => 'is_variant', 'is_variant' => 'true', 'axes' => json_encode([$color]),
            'variants' => json_encode([['text' => '', 'code' => 'SP-RED', 'cost' => 1, 'price' => 2, 'options' => [$color => 'أحمر']]], JSON_UNESCAPED_UNICODE),
        ]);

        $response = $this->postJson('/api/products', $payload)->assertStatus(422);
        $this->assertStringContainsString('«اللون» مختارة كخاصية للمتغيرات', $response->json('errors.specs.0'));
    }

    public function test_used_spec_values_and_attributes_cannot_be_deleted_and_renames_reach_the_column(): void
    {
        $origin = $this->attribute('بلد المنشأ', ['الصين', 'فيتنام']);
        $id = $this->create([$origin => 'الصين', $this->builtIn('material') => 'قطن']);

        $index = collect($this->getJson('/api/catalog_attributes')->assertOk()->json('attributes'))->keyBy('id');
        $this->assertSame(1, $index[$origin]['products_count']);
        $this->assertSame(1, collect($index[$origin]['values'])->firstWhere('value', 'الصين')['variants_count']);

        $this->deleteJson("/api/catalog_attributes/{$origin}")->assertStatus(422);
        $values = DB::table('catalog_attribute_values')->where('catalog_attribute_id', $origin)->orderBy('sort_order')->get();
        $this->putJson("/api/catalog_attributes/{$origin}", [
            'name' => 'بلد المنشأ', 'type' => 'select', 'values' => [['id' => $values[1]->id, 'value' => 'فيتنام']],
        ])->assertStatus(422);

        // Renaming «قطن» renames the products' material column too.
        $material = $this->builtIn('material');
        $cotton = DB::table('catalog_attribute_values')->where('catalog_attribute_id', $material)->where('value', 'قطن')->value('id');
        $this->putJson("/api/catalog_attributes/{$material}", [
            'name' => 'الخامة', 'type' => 'select', 'values' => [['id' => $cotton, 'value' => 'قطن مصري']],
        ])->assertOk();
        $this->assertSame('قطن مصري', DB::table('products')->where('id', $id)->value('material'));
    }

    public function test_duplicating_copies_the_specs(): void
    {
        $origin = $this->attribute('بلد المنشأ');
        $id = $this->create([$origin => 'الهند']);

        $copyId = (int) $this->postJson("/api/products/{$id}/duplicate")->assertOk()->json('id');

        $this->assertSame([$origin => 'الهند'], $this->specs($copyId));
    }

    public function test_backfill_links_material_and_season_once(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        DB::table('products')->where('id', $item['product'])->update(['material' => 'كتان', 'season' => '']);

        $this->migrate();
        $this->migrate();

        $this->assertSame([$this->builtIn('material') => 'كتان'], $this->specs($item['product']));
        $this->assertSame(1, DB::table('catalog_attribute_values')->where('value', 'كتان')->count());
    }

    public function test_unlinked_material_shows_in_the_form(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        DB::table('products')->where('id', $item['product'])->update(['material' => 'صوف']);

        $this->assertSame([['attribute_id' => $this->builtIn('material'), 'value' => 'صوف']], app(ProductSpecs::class)->forProduct($item['product']));
    }

    public function test_the_online_product_page_lists_the_specs(): void
    {
        $storage = $this->attribute('السعة التخزينية', [], 'جيجا');
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3);
        app(ProductSpecs::class)->sync(Product::findOrFail($item['product']), [$storage => '128']);
        $this->storeSettings([$this->b['warehouse']]);

        $this->followingRedirects()->get("/online_store/product/{$item['product']}")->assertOk()
            ->assertSee('السعة التخزينية')->assertSee('128 جيجا');
    }

    public function test_import_links_material_and_season(): void
    {
        $result = ProductImport::importColorSize([[
            'product_name' => 'قميص كتان', 'product_code' => 'IMP-LIN', 'category' => 'قمصان', 'unit' => DB::table('units')->where('id', $this->b['unit'])->value('name'),
            'material' => 'كتان', 'season' => 'صيفي', 'color' => 'أبيض', 'size' => 'M', 'variant_code' => 'IMP-LIN-M', 'cost' => 100, 'price' => 200,
        ]]);
        $this->assertSame(1, $result['variants'] ?? null, json_encode($result, JSON_UNESCAPED_UNICODE));

        $id = (int) DB::table('products')->where('code', 'IMP-LIN')->value('id');
        $this->assertSame([$this->builtIn('material') => 'كتان', $this->builtIn('season') => 'صيفي'], $this->specs($id));
    }
}
