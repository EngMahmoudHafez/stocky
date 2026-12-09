<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\Catalog\CategoryTemplates;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use Illuminate\Support\Facades\DB;

/**
 * Online-store filters on the shop's attributes. One variant has to match
 * all the variant filters (and be in stock when the store hides sold-out
 * items); older products not linked yet match by their columns.
 */
class StoreFiltersTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        VariantAxes::reset();
        ProductSpecs::reset();
        CategoryTemplates::reset();
        $this->b = $this->retailBasics();
        foreach (['100001_create_catalog_attributes', '100003_create_product_spec_values'] as $file) {
            (require base_path("database/migrations/2026_12_12_{$file}.php"))->up();
        }
    }

    private function builtIn(string $code): int
    {
        return (int) DB::table('catalog_attributes')->where('code', $code)->value('id');
    }

    private function attribute(string $name, ?string $unit = null, bool $filterable = true): int
    {
        return (int) DB::table('catalog_attributes')->insertGetId([
            'name' => $name, 'type' => 'select', 'unit' => $unit, 'is_filterable' => $filterable, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function valueId(int $attribute, string $value): int
    {
        return (int) (DB::table('catalog_attribute_values')->where('catalog_attribute_id', $attribute)->where('value', $value)->value('id')
            ?? DB::table('catalog_attribute_values')->insertGetId(['catalog_attribute_id' => $attribute, 'value' => $value]));
    }

    /** A product with one variant per entry: [colour, size, qty, linked?]. */
    private function product(string $name, array $variants, string $type = 'is_variant'): int
    {
        $product = DB::table('products')->insertGetId([
            'type' => $type, 'code' => uniqid('P'), 'name' => $name, 'Type_barcode' => 'CODE128', 'category_id' => $this->b['category'],
            'cost' => 10, 'price' => 20, 'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => $type === 'is_variant' ? 1 : 0, 'is_active' => 1,
        ]);
        foreach ($variants as [$colour, $size, $qty, $linked]) {
            $variant = DB::table('product_variants')->insertGetId([
                'product_id' => $product, 'name' => "{$colour} / {$size}", 'code' => uniqid('V'), 'cost' => 10, 'price' => 20,
                'color' => $linked ? null : $colour, 'size' => $linked ? null : $size,
            ]);
            if ($linked) {
                foreach (['color' => $colour, 'size' => $size] as $code => $value) {
                    DB::table('product_variant_attribute_values')->insert([
                        'product_variant_id' => $variant, 'catalog_attribute_id' => $this->builtIn($code), 'catalog_attribute_value_id' => $this->valueId($this->builtIn($code), $value),
                    ]);
                }
            }
            DB::table('product_warehouse')->insert(['product_id' => $product, 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => $variant, 'qte' => $qty, 'manage_stock' => 1]);
        }
        if (! $variants) {
            DB::table('product_warehouse')->insert(['product_id' => $product, 'warehouse_id' => $this->b['warehouse'], 'qte' => 5, 'manage_stock' => 1]);
        }

        return $product;
    }

    private function spec(int $product, int $attribute, string $value): void
    {
        DB::table('product_spec_values')->insert([
            'product_id' => $product, 'catalog_attribute_id' => $attribute, 'catalog_attribute_value_id' => $this->valueId($attribute, $value),
        ]);
    }

    private function shop(array $query): string
    {
        return $this->get('/online_store/shop?'.http_build_query($query))->assertOk()->getContent();
    }

    /** The values the shop offers for one filter (the first matching select). */
    private function offered(string $html, string $param): array
    {
        if (! preg_match('/<select[^>]*data-store-filter="'.preg_quote($param, '/').'"[^>]*>(.*?)<\/select>/su', $html, $select)) {
            return [];
        }
        preg_match_all('/<option value="([^"]+)"/u', $select[1], $values);

        return $values[1];
    }

    public function test_one_variant_must_match_colour_and_size_for_linked_and_older_products(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $this->product('بلوزة قديمة', [['أحمر', 'M', 5, false], ['أزرق', 'L', 5, false]]);
        $this->product('بلوزة جديدة', [['أحمر', 'L', 5, true]]);

        $both = $this->shop(['color' => 'أحمر']);
        $this->assertStringContainsString('بلوزة قديمة', $both);
        $this->assertStringContainsString('بلوزة جديدة', $both);

        $redLarge = $this->shop(['color' => 'أحمر', 'size' => 'L']);
        $this->assertStringNotContainsString('بلوزة قديمة', $redLarge);
        $this->assertStringContainsString('بلوزة جديدة', $redLarge);
    }

    public function test_the_matching_variant_must_be_in_stock_when_the_store_hides_sold_out_items(): void
    {
        $this->storeSettings([$this->b['warehouse']], ['hide_out_of_stock' => 1]);
        $this->product('قميص كتان', [['أحمر', 'M', 0, true], ['أزرق', 'M', 4, true]]);

        $this->assertStringNotContainsString('قميص كتان', $this->shop(['color' => 'أحمر']));
        $this->assertStringContainsString('قميص كتان', $this->shop(['color' => 'أزرق']));

        DB::table('store_settings')->update(['hide_out_of_stock' => 0]);
        $this->assertStringContainsString('قميص كتان', $this->shop(['color' => 'أحمر']));
    }

    public function test_only_values_something_in_stock_carries_are_offered_when_the_store_hides_sold_out_items(): void
    {
        $this->storeSettings([$this->b['warehouse']], ['hide_out_of_stock' => 1]);
        $storage = $this->attribute('السعة التخزينية', 'جيجا');
        $soldOut = $this->product('فلاشة خلصانة', [], 'is_single');
        DB::table('product_warehouse')->where('product_id', $soldOut)->update(['qte' => 0]);
        $this->spec($soldOut, $storage, '128');
        $this->spec($this->product('فلاشة متوفرة', [], 'is_single'), $storage, '16');
        $this->product('قميص كتان', [['أحمر', 'M', 0, true], ['أزرق', 'L', 4, true]]);

        $html = $this->shop([]);
        $this->assertSame(['16'], $this->offered($html, "attr[{$storage}]"));
        $this->assertSame(['أزرق'], $this->offered($html, 'color'));
        $this->assertSame(['L'], $this->offered($html, 'size'));

        // A value picked earlier stays selected in its list after it sells out.
        $html = $this->shop(['attr' => [$storage => '128']]);
        $this->assertEqualsCanonicalizing(['16', '128'], $this->offered($html, "attr[{$storage}]"));
        $this->assertMatchesRegularExpression('/<option value="128" selected/u', $html);

        DB::table('store_settings')->update(['hide_out_of_stock' => 0]);
        $html = $this->shop([]);
        $this->assertEqualsCanonicalizing(['16', '128'], $this->offered($html, "attr[{$storage}]"));
        $this->assertEqualsCanonicalizing(['أحمر', 'أزرق'], $this->offered($html, 'color'));
    }

    public function test_a_spec_and_a_variant_attribute_filter_one_product_together(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $cotton = $this->product('تيشيرت قطن', [['أحمر', 'M', 3, true]]);
        $this->spec($cotton, $this->builtIn('material'), 'قطن');
        $linen = $this->product('تيشيرت كتان', [['أحمر', 'M', 3, true]]);
        $this->spec($linen, $this->builtIn('material'), 'كتان');
        // Older product: material only in the column.
        $old = $this->product('تيشيرت قطن قديم', [['أحمر', 'S', 3, false]]);
        DB::table('products')->where('id', $old)->update(['material' => 'قطن']);

        $html = $this->shop(['material' => 'قطن', 'color' => 'أحمر']);

        $this->assertStringContainsString('تيشيرت قطن', $html);
        $this->assertStringContainsString('تيشيرت قطن قديم', $html);
        $this->assertStringNotContainsString('تيشيرت كتان', $html);
    }

    public function test_a_shop_attribute_filters_single_products_and_is_offered_with_its_unit(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $storage = $this->attribute('السعة التخزينية', 'جيجا');
        $this->spec($this->product('فلاشة كبيرة', [], 'is_single'), $storage, '128');
        $this->spec($this->product('فلاشة صغيرة', [], 'is_single'), $storage, '16');

        $html = $this->shop(['attr' => [$storage => '128']]);

        $this->assertStringContainsString('فلاشة كبيرة', $html);
        $this->assertStringNotContainsString('فلاشة صغيرة', $html);
        $this->assertStringContainsString("data-store-filter=\"attr[{$storage}]\"", $html);
        $this->assertStringContainsString('128 جيجا', $html);
        // The sort form carries the filter on with its attribute id.
        $this->assertMatchesRegularExpression('/type="hidden" name="attr\['.$storage.'\]" value="128"/', $html);
    }

    public function test_attributes_that_are_not_filterable_are_neither_offered_nor_applied(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $hidden = $this->attribute('رقم الموديل', null, false);
        $this->spec($this->product('سماعة', [], 'is_single'), $hidden, 'X1');
        $this->product('شاحن', [], 'is_single');

        $html = $this->shop(['attr' => [$hidden => 'X1']]);

        $this->assertStringContainsString('شاحن', $html);
        $this->assertStringNotContainsString("data-store-filter=\"attr[{$hidden}]\"", $html);
    }

    public function test_broken_filter_urls_still_open_the_shop(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $this->product('بلوزة', [['أحمر', 'M', 5, true]]);

        foreach (['attr=x', 'attr[1][]=x', 'color[]=x', 'attr[abc]=x', 'size='.str_repeat('L', 300)] as $query) {
            $this->get('/online_store/shop?'.$query)->assertOk();
        }
    }

    public function test_options_follow_the_open_category(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $storage = $this->attribute('السعة التخزينية', 'جيجا');
        $phones = (int) DB::table('categories')->insertGetId(['name' => 'موبايلات', 'code' => 'PH']);
        $phone = $this->product('موبايل', [], 'is_single');
        DB::table('products')->where('id', $phone)->update(['category_id' => $phones]);
        $this->spec($phone, $storage, '256');
        $this->product('بلوزة', [['أحمر', 'M', 5, true]]);

        $clothes = $this->followingRedirects()->get("/online_store/shop?category={$this->b['category']}")->assertOk()->getContent();
        $this->assertStringNotContainsString("data-store-filter=\"attr[{$storage}]\"", $clothes);
        $this->assertStringContainsString('data-store-filter="color"', $clothes);

        $mobiles = $this->followingRedirects()->get("/online_store/shop?category={$phones}")->assertOk()->getContent();
        $this->assertStringContainsString("data-store-filter=\"attr[{$storage}]\"", $mobiles);
        $this->assertStringNotContainsString('data-store-filter="color"', $mobiles);
    }
}
