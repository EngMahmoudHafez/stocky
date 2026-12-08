<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\Catalog\CategoryTemplates;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use Illuminate\Support\Facades\DB;

/**
 * Category templates («قالب المنتج»): the variant attributes and specs a new
 * product in the category starts with. Only a starting point: products keep
 * their own choices.
 */
class CategoryTemplatesTest extends MysqlTestCase
{
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        VariantAxes::reset();
        ProductSpecs::reset();
        CategoryTemplates::reset();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
        $this->withHeader('X-Locale', 'ar');
        $this->migrate();
    }

    private function migrate(): void
    {
        foreach (['100001_create_catalog_attributes', '100003_create_product_spec_values', '100004_create_category_catalog_attributes'] as $file) {
            (require base_path("database/migrations/2026_12_12_{$file}.php"))->up();
        }
    }

    /** Only the template backfill: re-running the others would link the helper's colour / size columns. */
    private function backfillTemplates(): void
    {
        (require base_path('database/migrations/2026_12_12_100004_create_category_catalog_attributes.php'))->up();
    }

    private function builtIn(string $code): int
    {
        return (int) DB::table('catalog_attributes')->where('code', $code)->value('id');
    }

    private function attribute(string $name): int
    {
        return (int) DB::table('catalog_attributes')->insertGetId(['name' => $name, 'type' => 'select', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_categories_screen_saves_and_returns_the_template(): void
    {
        $origin = $this->attribute('بلد المنشأ');
        [$color, $size, $material] = [$this->builtIn('color'), $this->builtIn('size'), $this->builtIn('material')];

        $id = (int) $this->postJson('/api/categories', [
            'name' => 'أحذية', 'code' => 'SHOES', 'axes' => [$size, $color], 'specs' => [$material, $origin],
        ])->assertCreated()->json('category.id');

        $this->assertSame(['axes' => [$size, $color], 'specs' => [$material, $origin]], $this->getJson("/api/categories/{$id}")->assertOk()->json('template'));
        $index = $this->getJson('/api/categories?limit=-1')->assertOk();
        $this->assertSame([$size, $color], collect($index->json('categories'))->firstWhere('id', $id)['template']['axes']);
        $this->assertContains($origin, collect($index->json('catalog_attributes'))->pluck('id')->all());

        // A save without the template fields (older screen) keeps it; an empty one clears it.
        $this->putJson("/api/categories/{$id}", ['name' => 'أحذية رجالي', 'code' => 'SHOES'])->assertOk();
        $this->assertSame([$size, $color], app(CategoryTemplates::class)->forCategory($id)['axes']);
        $this->putJson("/api/categories/{$id}", ['name' => 'أحذية رجالي', 'code' => 'SHOES', 'axes' => [], 'specs' => [$origin]])->assertOk();
        $this->assertSame(['axes' => [], 'specs' => [$origin]], app(CategoryTemplates::class)->forCategory($id));
    }

    public function test_a_template_attribute_is_either_a_variant_attribute_or_a_spec(): void
    {
        $color = $this->builtIn('color');
        $base = ['name' => 'شنط', 'code' => 'BAGS'];

        $response = $this->postJson('/api/categories', $base + ['axes' => [$color], 'specs' => [$color]])->assertStatus(422);
        $this->assertStringContainsString('«اللون» مختارة كخاصية للمتغيرات', $response->json('errors.specs.0'));

        $four = [$color, $this->builtIn('size'), $this->attribute('السعة'), $this->attribute('النكهة')];
        $this->postJson('/api/categories', $base + ['axes' => $four])->assertStatus(422)->assertJsonValidationErrors('axes');
        $this->postJson('/api/categories', $base + ['specs' => [999999]])->assertStatus(422);
        $this->assertFalse(DB::table('categories')->where('code', 'BAGS')->exists());
    }

    public function test_the_product_form_gets_each_categorys_template(): void
    {
        app(CategoryTemplates::class)->save($this->b['category'], ['axes' => [$this->builtIn('color')], 'specs' => [$this->builtIn('material')]]);

        $categories = collect($this->getJson('/api/products/create')->assertOk()->json('categories'))->keyBy('id');

        $this->assertSame(['axes' => [$this->builtIn('color')], 'specs' => [$this->builtIn('material')]], $categories[$this->b['category']]['template']);
    }

    public function test_a_deleted_attribute_leaves_the_templates(): void
    {
        $flavour = $this->attribute('النكهة');
        app(CategoryTemplates::class)->save($this->b['category'], ['axes' => [$flavour], 'specs' => []]);

        $this->deleteJson("/api/catalog_attributes/{$flavour}")->assertOk();

        $this->assertSame(['axes' => [], 'specs' => []], app(CategoryTemplates::class)->forCategory($this->b['category']));
        $this->assertFalse(DB::table('category_catalog_attributes')->where('catalog_attribute_id', $flavour)->exists());
    }

    public function test_products_not_linked_yet_count_by_their_colour_and_size(): void
    {
        DB::table('category_catalog_attributes')->delete();
        [$color, $size] = [$this->builtIn('color'), $this->builtIn('size')];
        $product = fn (?string $colour, ?string $sizeValue) => tap(
            $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0, 100, ['category_id' => $this->b['category']]),
            fn ($item) => DB::table('product_variants')->where('id', $item['variant'])->update(['color' => $colour, 'size' => $sizeValue])
        )['product'];
        // One product linked to colour only, two unlinked with colour and size columns.
        DB::table('product_catalog_attributes')->insert(['product_id' => $product('أحمر', null), 'catalog_attribute_id' => $color, 'role' => 'axis', 'position' => 0]);
        $product('أسود', 'M');
        $product('أبيض', 'L');

        $this->backfillTemplates();

        $this->assertSame([$color, $size], app(CategoryTemplates::class)->forCategory($this->b['category'])['axes']);
    }

    public function test_existing_categories_start_from_what_most_of_their_products_use(): void
    {
        DB::table('category_catalog_attributes')->delete();
        [$color, $size, $material] = [$this->builtIn('color'), $this->builtIn('size'), $this->builtIn('material')];
        $flavour = $this->attribute('النكهة');
        $link = function (int $product, array $axes, array $specs) {
            foreach ($axes as $position => $attribute) {
                DB::table('product_catalog_attributes')->insert(['product_id' => $product, 'catalog_attribute_id' => $attribute, 'role' => 'axis', 'position' => $position]);
            }
            foreach ($specs as $position => $attribute) {
                $value = DB::table('catalog_attribute_values')->insertGetId(['catalog_attribute_id' => $attribute, 'value' => uniqid('v')]);
                DB::table('product_spec_values')->insert(['product_id' => $product, 'catalog_attribute_id' => $attribute, 'catalog_attribute_value_id' => $value, 'position' => $position]);
            }
        };
        $product = fn () => $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0, 100, ['category_id' => $this->b['category']])['product'];
        // Colour on all three, size on two: both are the category's; flavour on one is not.
        $link($product(), [$color, $size], [$material]);
        $link($product(), [$color, $size], [$material]);
        $link($product(), [$color, $flavour], []);

        $this->backfillTemplates();

        $this->assertSame(['axes' => [$color, $size], 'specs' => [$material]], app(CategoryTemplates::class)->forCategory($this->b['category']));

        // A category split evenly between two attributes gets neither.
        $other = (int) DB::table('categories')->insertGetId(['name' => 'متنوع', 'code' => 'MIX']);
        $mixed = fn () => $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0, 100, ['category_id' => $other])['product'];
        $link($mixed(), [$color], []);
        $link($mixed(), [$flavour], []);
        $this->backfillTemplates();
        $this->assertSame(['axes' => [], 'specs' => []], app(CategoryTemplates::class)->forCategory($other));

        // Running again leaves a template the shop changed alone.
        app(CategoryTemplates::class)->save($this->b['category'], ['axes' => [$flavour], 'specs' => []]);
        $this->backfillTemplates();
        $this->assertSame(['axes' => [$flavour], 'specs' => []], app(CategoryTemplates::class)->forCategory($this->b['category']));
    }
}
