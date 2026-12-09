<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Imports\ProductImport;
use App\Services\Catalog\VariantAxes;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic product attributes: the shop defines attributes («السعة»، «النكهة»)
 * and a variant product varies by up to three of them. Variant names come
 * from the values, color/size keep being written for the built-in two, and
 * older color/size-only requests still link to the built-in attributes.
 */
class CatalogAttributesTest extends MysqlTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        VariantAxes::reset();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
        $this->withHeader('X-Locale', 'ar');
        // The migration's built-in attributes (the test schema starts from the dump).
        $this->runMigration();
    }

    private function runMigration(): void
    {
        (require base_path('database/migrations/2026_12_12_100001_create_catalog_attributes.php'))->up();
    }

    private function builtIn(string $code): int
    {
        return (int) DB::table('catalog_attributes')->where('code', $code)->value('id');
    }

    private function attribute(string $name, array $values = [], string $type = 'select'): int
    {
        $this->postJson('/api/catalog_attributes', [
            'name' => $name, 'type' => $type, 'values' => array_map(fn ($v) => ['value' => $v], $values),
        ])->assertOk();

        return (int) DB::table('catalog_attributes')->where('name', $name)->value('id');
    }

    private function product(array $axes, array $variants, array $extra = []): array
    {
        return $extra + [
            'name' => 'عصير طبيعي', 'code' => uniqid('P'), 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'brand_id' => null, 'type' => 'is_variant', 'tax_method' => '1', 'discount_method' => '2', 'TaxNet' => 0,
            'discount' => 0, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'stock_alert' => 0, 'is_variant' => 'true', 'is_imei' => 'false', 'not_selling' => 'false',
            'is_active' => 'true', 'note' => '', 'points' => 0, 'has_guarantee' => 'false', 'warehouses' => json_encode([]),
            'axes' => json_encode($axes),
            'variants' => json_encode($variants, JSON_UNESCAPED_UNICODE),
        ];
    }

    private function row(string $code, array $options, float $price = 50): array
    {
        return ['text' => '', 'code' => $code, 'cost' => 20, 'price' => $price, 'wholesale' => 40, 'options' => $options];
    }

    private function variants(int $productId)
    {
        return DB::table('product_variants')->where('product_id', $productId)->whereNull('deleted_at')->orderBy('id')->get();
    }

    private function links(int $variantId): array
    {
        return DB::table('product_variant_attribute_values as l')
            ->join('catalog_attribute_values as v', 'v.id', '=', 'l.catalog_attribute_value_id')
            ->where('l.product_variant_id', $variantId)->pluck('v.value', 'l.catalog_attribute_id')->all();
    }

    private function errors($response): string
    {
        return implode(' | ', array_merge(...array_values($response->json('errors') ?? [[]])));
    }

    public function test_a_non_clothing_product_varies_by_the_shops_own_attributes(): void
    {
        $flavour = $this->attribute('النكهة', ['مانجو']);
        $volume = $this->attribute('الحجم', ['250 مل', '1 لتر']);

        // «فراولة» is new: typed in the product form, created on save.
        $this->postJson('/api/products', $this->product([$flavour, $volume], [
            $this->row('JU-MAN-250', [$flavour => 'مانجو', $volume => '250 مل'], 25),
            $this->row('JU-STR-1L', [$flavour => 'فراولة', $volume => '1 لتر'], 60),
        ]))->assertOk();

        $productId = (int) DB::table('product_variants')->where('code', 'JU-MAN-250')->value('product_id');
        $variants = $this->variants($productId);
        $this->assertSame(['مانجو / 250 مل', 'فراولة / 1 لتر'], $variants->pluck('name')->all());
        $this->assertNull($variants[0]->color);
        $this->assertNull($variants[0]->size);
        $this->assertSame([$flavour => 'مانجو', $volume => '250 مل'], $this->links($variants[0]->id));
        $this->assertTrue(DB::table('catalog_attribute_values')->where('catalog_attribute_id', $flavour)->where('value', 'فراولة')->exists());

        $edit = $this->getJson("/api/products/{$productId}/edit")->assertOk();
        $this->assertSame([$flavour, $volume], $edit->json('product.axes'));
        $this->assertSame('فراولة', $edit->json('product.ProductVariant.1.options.'.$flavour));
        $this->assertNotEmpty(collect($edit->json('catalog_attributes'))->firstWhere('id', $flavour));
    }

    public function test_built_in_colour_and_size_axes_still_fill_the_old_columns(): void
    {
        $color = $this->builtIn('color');
        $size = $this->builtIn('size');
        $this->postJson('/api/products', $this->product([$color, $size], [
            $this->row('TS-BLK-M', [$color => 'أسود', $size => 'M']),
        ]))->assertOk();

        $variant = DB::table('product_variants')->where('code', 'TS-BLK-M')->first();
        $this->assertSame(['أسود / M', 'أسود', 'M'], [$variant->name, $variant->color, $variant->size]);
        $this->assertSame('#111111', DB::table('catalog_attribute_values')->where('catalog_attribute_id', $color)->where('value', 'أسود')->value('hex'));
    }

    public function test_older_colour_size_requests_link_to_the_built_in_attributes(): void
    {
        $payload = $this->product([], [
            ['text' => '', 'code' => 'OLD-RED-L', 'cost' => 20, 'price' => 50, 'color' => 'أحمر', 'size' => 'L'],
        ]);
        unset($payload['axes']);
        $this->postJson('/api/products', $payload)->assertOk();

        $variant = DB::table('product_variants')->where('code', 'OLD-RED-L')->first();
        $this->assertSame('أحمر / L', $variant->name);
        $this->assertSame([$this->builtIn('color') => 'أحمر', $this->builtIn('size') => 'L'], $this->links($variant->id));
        $this->assertSame(2, DB::table('product_catalog_attributes')->where('product_id', $variant->product_id)->count());
    }

    public function test_editing_changes_values_adds_and_removes_variants(): void
    {
        $capacity = $this->attribute('السعة', ['128 جيجا', '256 جيجا']);
        $this->postJson('/api/products', $this->product([$capacity], [
            $this->row('PH-128', [$capacity => '128 جيجا'], 900),
            $this->row('PH-256', [$capacity => '256 جيجا'], 1100),
        ]))->assertOk();
        $productId = (int) DB::table('product_variants')->where('code', 'PH-128')->value('product_id');
        [$first, $second] = $this->variants($productId)->all();

        $color = $this->builtIn('color');
        $edit = $this->product([$capacity, $color], [
            ['id' => $first->id, 'product_id' => $productId] + $this->row('PH-128', [$capacity => '128 جيجا', $color => 'أزرق'], 950),
            $this->row('PH-512', [$capacity => '512 جيجا', $color => 'أسود'], 1400),
        ], ['code' => DB::table('products')->where('id', $productId)->value('code')]);
        $edit['variants'] = json_decode($edit['variants'], true); // the edit form sends an array
        $this->putJson("/api/products/{$productId}", $edit)->assertOk();

        $variants = $this->variants($productId);
        $this->assertSame(['128 جيجا / أزرق', '512 جيجا / أسود'], $variants->pluck('name')->all());
        $this->assertSame('أزرق', $variants[0]->color);
        $this->assertNotNull(DB::table('product_variants')->where('id', $second->id)->value('deleted_at'));
        $this->assertEquals([$capacity => '512 جيجا', $color => 'أسود'], $this->links($variants[1]->id));
        $this->assertSame([$capacity, $color], DB::table('product_catalog_attributes')->where('product_id', $productId)
            ->orderBy('position')->pluck('catalog_attribute_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_missing_or_repeated_values_and_too_many_axes_are_refused_in_arabic(): void
    {
        $a = $this->attribute('أ');
        $b = $this->attribute('ب');
        $c = $this->attribute('ج');
        $d = $this->attribute('د');

        $response = $this->postJson('/api/products', $this->product([$a], [$this->row('X-1', [$a => ' '])]))->assertStatus(422);
        $this->assertStringContainsString('اكتب قيمة «أ»', $this->errors($response));

        $response = $this->postJson('/api/products', $this->product([$a], [
            $this->row('X-1', [$a => 'واحد']), $this->row('X-2', [$a => 'واحد']),
        ]))->assertStatus(422);
        $this->assertStringContainsString('نفس قيم', $this->errors($response));

        $response = $this->postJson('/api/products', $this->product([$a, $b, $c, $d], [
            $this->row('X-1', [$a => '1', $b => '1', $c => '1', $d => '1']),
        ]))->assertStatus(422);
        $this->assertStringContainsString('أقصى عدد', $this->errors($response));
        $this->assertFalse(DB::table('product_variants')->where('code', 'X-1')->exists());
    }

    public function test_renaming_a_value_renames_its_variants_and_used_things_cannot_be_deleted(): void
    {
        $flavour = $this->attribute('الطعم', ['ليمون']);
        $this->postJson('/api/products', $this->product([$flavour], [$this->row('SD-LEM', [$flavour => 'ليمون'])]))->assertOk();
        $valueId = (int) DB::table('catalog_attribute_values')->where('catalog_attribute_id', $flavour)->value('id');

        $this->putJson("/api/catalog_attributes/{$flavour}", [
            'name' => 'الطعم', 'type' => 'select', 'values' => [['id' => $valueId, 'value' => 'ليمون نعناع']],
        ])->assertOk();
        $this->assertSame('ليمون نعناع', DB::table('product_variants')->where('code', 'SD-LEM')->value('name'));

        $response = $this->putJson("/api/catalog_attributes/{$flavour}", ['name' => 'الطعم', 'type' => 'select', 'values' => []])->assertStatus(422);
        $this->assertStringContainsString('ليمون نعناع', $this->errors($response));
        $this->deleteJson("/api/catalog_attributes/{$flavour}")->assertStatus(422);
        $this->deleteJson('/api/catalog_attributes/'.$this->builtIn('color'))->assertStatus(422);

        $unused = $this->attribute('مؤقت', ['x']);
        $this->deleteJson("/api/catalog_attributes/{$unused}")->assertOk();
        $this->assertSoftDeleted('catalog_attributes', ['id' => $unused]);
    }

    public function test_duplicating_copies_attribute_values_and_variant_prices(): void
    {
        $weight = $this->attribute('الوزن', ['500 جرام']);
        $this->postJson('/api/products', $this->product([$weight], [$this->row('RI-500', [$weight => '500 جرام'], 30)]))->assertOk();
        $productId = (int) DB::table('product_variants')->where('code', 'RI-500')->value('product_id');

        $copyId = (int) $this->postJson("/api/products/{$productId}/duplicate")->assertOk()->json('id');
        $copy = $this->variants($copyId)->first();
        $this->assertSame(40.0, (float) $copy->wholesale);
        $this->assertSame([$weight => '500 جرام'], $this->links($copy->id));
        $this->assertTrue(DB::table('product_catalog_attributes')->where('product_id', $copyId)->where('catalog_attribute_id', $weight)->exists());
    }

    public function test_backfill_links_existing_colour_size_variants_once(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        DB::table('products')->where('id', $item['product'])->update(['type' => 'is_variant']);
        DB::table('product_variants')->where('id', $item['variant'])->update(['color' => 'كحلي', 'size' => 'XL']);

        $this->runMigration();
        $this->runMigration();

        $this->assertSame([$this->builtIn('color') => 'كحلي', $this->builtIn('size') => 'XL'], $this->links($item['variant']));
        $this->assertSame(1, DB::table('catalog_attribute_values')->where('value', 'كحلي')->count());
    }

    public function test_an_unlinked_colour_size_product_opens_on_the_built_in_attributes(): void
    {
        // e.g. synced from WooCommerce after the migration: columns set, no links yet.
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        DB::table('products')->where('id', $item['product'])->update(['type' => 'is_variant']);
        DB::table('product_variants')->where('id', $item['variant'])->update(['color' => 'كحلي', 'size' => 'XL']);

        $axes = app(VariantAxes::class)->forProduct($item['product']);

        $this->assertSame([$this->builtIn('color'), $this->builtIn('size')], $axes['axes']);
        $this->assertSame([$this->builtIn('color') => 'كحلي', $this->builtIn('size') => 'XL'], $axes['options'][$item['variant']]);

        // A name-only variant product stays name-only.
        DB::table('product_variants')->where('id', $item['variant'])->update(['color' => null, 'size' => null]);
        $this->assertSame([], app(VariantAxes::class)->forProduct($item['product'])['axes']);
    }

    public function test_attributes_screen_needs_product_permissions(): void
    {
        $this->signIn($this->userWith(['products_view']));
        $this->getJson('/api/catalog_attributes')->assertOk()->assertJsonPath('max_axes', 3);
        $this->postJson('/api/catalog_attributes', ['name' => 'س', 'type' => 'select'])->assertForbidden();

        $this->signIn($this->userWith(['Sales_view']));
        $this->getJson('/api/catalog_attributes')->assertForbidden();
    }

    public function test_pos_grid_uses_the_two_attributes_and_lists_one_attribute_products(): void
    {
        $flavour = $this->attribute('النكهة', ['فانيليا', 'شوكولاتة']);
        $volume = $this->attribute('الحجم', ['صغير', 'كبير']);
        $this->postJson('/api/products', $this->product([$flavour, $volume], [
            $this->row('IC-V-S', [$flavour => 'فانيليا', $volume => 'صغير']),
            $this->row('IC-V-L', [$flavour => 'فانيليا', $volume => 'كبير']),
            $this->row('IC-C-S', [$flavour => 'شوكولاتة', $volume => 'صغير']),
        ]))->assertOk();
        $productId = (int) DB::table('product_variants')->where('code', 'IC-V-S')->value('product_id');
        $this->signIn($this->owner(['Sales_pos']));

        $json = $this->getJson("/api/pos/variant-matrix/{$productId}?warehouse_id={$this->b['warehouse']}")->assertOk()->json();
        $this->assertSame('matrix', $json['layout']);
        $this->assertSame(['فانيليا', 'شوكولاتة'], $json['colors']);
        $this->assertSame(['صغير', 'كبير'], $json['sizes']);
        $this->assertSame(['النكهة', 'الحجم'], [$json['row_label'], $json['col_label']]);

        $weight = $this->attribute('الوزن');
        $this->postJson('/api/products', $this->product([$weight], [
            $this->row('NUT-250', [$weight => '250 جرام']), $this->row('NUT-500', [$weight => '500 جرام']),
        ]))->assertOk();
        $single = (int) DB::table('product_variants')->where('code', 'NUT-250')->value('product_id');
        $json = $this->getJson("/api/pos/variant-matrix/{$single}?warehouse_id={$this->b['warehouse']}")->assertOk()->json();
        $this->assertSame('list', $json['layout']);
        $this->assertSame(['250 جرام', '500 جرام'], collect($json['variants'])->pluck('name')->all());
    }

    public function test_a_client_without_axes_keeps_the_links(): void
    {
        $capacity = $this->attribute('السعة');
        $this->postJson('/api/products', $this->product([$capacity], [$this->row('TB-64', [$capacity => '64 جيجا'])]))->assertOk();
        $variant = DB::table('product_variants')->where('code', 'TB-64')->first();

        $edit = $this->product([], [['id' => $variant->id, 'product_id' => $variant->product_id, 'text' => $variant->name,
            'code' => 'TB-64', 'cost' => 20, 'price' => 70]], ['code' => DB::table('products')->where('id', $variant->product_id)->value('code')]);
        unset($edit['axes']);
        $edit['variants'] = json_decode($edit['variants'], true);
        $this->putJson("/api/products/{$variant->product_id}", $edit)->assertOk();

        $this->assertSame([$capacity => '64 جيجا'], $this->links($variant->id));
        $this->assertSame(70.0, (float) DB::table('product_variants')->where('id', $variant->id)->value('price'));
    }

    public function test_colour_size_import_links_the_built_in_attributes(): void
    {
        $result = ProductImport::importColorSize([[
            'product_name' => 'شورت', 'product_code' => 'SH-1', 'category' => 'ملابس', 'unit' => DB::table('units')->where('id', $this->b['unit'])->value('name'),
            'color' => 'زيتي', 'size' => 'L', 'variant_code' => 'SH-1-ZL', 'cost' => 50, 'price' => 120,
        ]]);
        $this->assertSame(1, $result['variants'] ?? null, json_encode($result, JSON_UNESCAPED_UNICODE));

        $variant = DB::table('product_variants')->where('code', 'SH-1-ZL')->first();
        $this->assertSame([$this->builtIn('color') => 'زيتي', $this->builtIn('size') => 'L'], $this->links($variant->id));
    }
}
