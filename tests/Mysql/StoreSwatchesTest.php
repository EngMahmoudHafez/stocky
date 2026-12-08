<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\StoreSwatches;
use Illuminate\Support\Facades\DB;

/** W2-C: colour swatches + size buttons; sold-out sizes crossed out on the product page. */
class StoreSwatchesTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private int $product;

    private array $v = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $first = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 2); // أسود / M
        $this->product = $first['product'];
        $this->v['أسود/M'] = $first['variant'];
        foreach ([['أسود', 'L', 0], ['أحمر', 'M', 0], ['أحمر', 'L', 0], ['موستردة غريبة', 'M', 1]] as [$color, $size, $qty]) {
            $id = DB::table('product_variants')->insertGetId([
                'product_id' => $this->product, 'name' => "{$color} / {$size}", 'code' => uniqid('V'),
                'cost' => 150, 'price' => 349, 'color' => $color, 'size' => $size,
            ]);
            DB::table('product_warehouse')->insert(['product_id' => $this->product, 'warehouse_id' => $this->b['warehouse'], 'product_variant_id' => $id, 'qte' => $qty, 'manage_stock' => 1]);
            $this->v["{$color}/{$size}"] = $id;
        }
        $this->storeSettings([$this->b['warehouse']]);
    }

    private function page(): string
    {
        return $this->followingRedirects()->get("/online_store/product/{$this->product}")->assertOk()->getContent();
    }

    private function button(string $html, string $attr, string $value): string
    {
        $this->assertMatchesRegularExpression('/<button[^>]*'.preg_quote($attr.'="'.$value.'"', '/').'[^>]*>/u', $html);
        preg_match('/<button[^>]*'.preg_quote($attr.'="'.$value.'"', '/').'[^>]*>/u', $html, $m);

        return $m[0];
    }

    public function test_colours_are_swatches_and_sold_out_sizes_are_crossed_out(): void
    {
        $html = $this->page();

        $black = $this->button($html, 'data-value', 'أسود');
        $this->assertStringContainsString('aria-pressed="true"', $black);
        $this->assertStringContainsString('background-color: #111111', $html);

        // Whole colour sold out: still listed, crossed out.
        $this->assertStringContainsString('is-unavailable', $this->button($html, 'data-value', 'أحمر'));

        // Unknown colour name without an image: a labelled chip.
        $this->assertStringContainsString('pdp-swatch-chip', $this->button($html, 'data-value', 'موستردة غريبة'));

        // Selected colour = black: M can be bought, L is sold out.
        $m = $this->button($html, 'data-value', 'M');
        $l = $this->button($html, 'data-value', 'L');
        $this->assertStringContainsString('aria-disabled="false"', $m);
        $this->assertStringContainsString('aria-pressed="true"', $m);
        $this->assertStringContainsString('is-unavailable', $l);
        $this->assertStringContainsString('aria-disabled="true"', $l);
    }

    public function test_reserved_stock_makes_a_size_unavailable(): void
    {
        $order = $this->pendingOrder((int) DB::table('clients')->value('id'), $this->b['warehouse'], [
            ['product_id' => $this->product, 'product_variant_id' => $this->v['أسود/M'], 'qty' => 2, 'price' => 349],
        ]);
        DB::table('stock_reservations')->insert([
            'online_order_id' => $order->id, 'warehouse_id' => $this->b['warehouse'], 'product_id' => $this->product,
            'product_variant_id' => $this->v['أسود/M'], 'qty' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->page();

        $this->assertStringContainsString('is-unavailable', $this->button($html, 'data-value', 'أسود'));
        // Nothing buyable in black any more → the first buyable colour is selected.
        $this->assertStringContainsString('aria-pressed="true"', $this->button($html, 'data-value', 'موستردة غريبة'));
    }

    public function test_store_colour_map_overrides_and_bad_values_are_dropped(): void
    {
        DB::table('store_settings')->update(['color_swatches' => json_encode(['احمر' => '#FF0000', 'موستردة غريبة' => 'red;background:url(x)'])]);

        $html = $this->page();

        $this->assertStringContainsString('background-color: #ff0000', $html);
        $this->assertStringNotContainsString('url(x)', $html);
        $this->assertStringContainsString('pdp-swatch-chip', $this->button($html, 'data-value', 'موستردة غريبة'));
    }

    public function test_with_overselling_on_nothing_is_crossed_out(): void
    {
        DB::table('store_settings')->update(['allow_overselling' => 1]);

        $html = $this->page();

        $this->assertDoesNotMatchRegularExpression('/<button[^>]*class="[^"]*is-unavailable/u', $html);
        $this->assertStringNotContainsString('id="pdpNotify"', $html);
    }

    public function test_notify_form_shows_for_a_product_without_variants_that_is_out(): void
    {
        $simple = DB::table('products')->insertGetId([
            'type' => 'is_single', 'code' => uniqid('P'), 'name' => 'شنطة', 'Type_barcode' => 'CODE128', 'cost' => 50, 'price' => 99,
            'unit_id' => $this->b['unit'], 'unit_sale_id' => $this->b['unit'], 'unit_purchase_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 0, 'is_active' => 1, 'category_id' => DB::table('categories')->value('id'),
        ]);
        DB::table('product_warehouse')->insert(['product_id' => $simple, 'warehouse_id' => $this->b['warehouse'], 'qte' => 0, 'manage_stock' => 1]);

        $html = $this->followingRedirects()->get("/online_store/product/{$simple}")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<form id="pdpNotify" class="(?![^"]*hidden)[^"]*"/', $html);
    }

    public function test_colour_names_match_loosely(): void
    {
        $this->assertSame('#111111', StoreSwatches::hexFor('الأسود'));
        $this->assertSame('#1f2a44', StoreSwatches::hexFor(' Navy '));
        $this->assertSame('#abcdef', StoreSwatches::hexFor('Ice', ['ice' => '#ABCDEF']));
        $this->assertNull(StoreSwatches::hexFor('Ice', ['ice' => 'javascript:1']));
    }

    public function test_settings_save_keeps_only_valid_colours(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/admin/store/settings', [
            'color_swatches' => json_encode([['name' => 'كحلي', 'hex' => '#112233'], ['name' => 'x', 'hex' => 'expression(1)']]),
        ])->assertOk();

        $this->assertSame(['كحلي' => '#112233'], json_decode((string) DB::table('store_settings')->value('color_swatches'), true));
    }
}
