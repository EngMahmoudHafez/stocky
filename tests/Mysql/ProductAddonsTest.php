<?php

namespace Tests\Mysql;

use App\Services\Catalog\ProductAddons;
use Illuminate\Support\Facades\DB;

/**
 * Business-type add-ons («نوع النشاط»): which specialist product fields the
 * shop sees. Visibility only; a shop that never chose sees everything it did
 * before.
 */
class ProductAddonsTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
    }

    public function test_a_shop_that_never_chose_keeps_every_field(): void
    {
        DB::table('settings')->update(['product_addons' => null, 'pharmacy_mode' => 0, 'vehicle_fitment_enabled' => 0]);

        $this->assertSame(['clothing' => true, 'electronics' => true, 'pharmacy' => false, 'auto_parts' => false], ProductAddons::all());
    }

    public function test_the_settings_screen_saves_and_returns_the_choice(): void
    {
        $settings = $this->getJson('/api/get_Settings_data')->assertOk()->json('settings');
        $this->assertSame(['clothing' => true, 'electronics' => true, 'pharmacy' => false, 'auto_parts' => false], $settings['product_addons']);

        // The screen sends the whole form back, like System Settings does.
        $id = (int) DB::table('settings')->value('id');
        $form = array_map(fn ($v) => is_array($v) ? json_encode($v) : ($v ?? 'null'), $settings);
        $this->putJson("/api/settings/{$id}", [
            'product_addons' => json_encode(['clothing' => false, 'electronics' => true, 'junk' => true]),
            'pharmacy_mode' => 1,
        ] + $form)->assertOk();

        $this->assertSame(['clothing' => false, 'electronics' => true], json_decode(DB::table('settings')->value('product_addons'), true));
        $this->assertSame(['clothing' => false, 'electronics' => true, 'pharmacy' => true, 'auto_parts' => false], ProductAddons::all());

        // A save from an older screen that doesn't send the field keeps it.
        $this->putJson("/api/settings/{$id}", array_diff_key($form, ['product_addons' => 1]))->assertOk();
        $this->assertSame(['clothing' => false, 'electronics' => true], json_decode(DB::table('settings')->value('product_addons'), true));
    }

    public function test_the_product_form_gets_the_add_ons(): void
    {
        DB::table('settings')->update(['product_addons' => json_encode(['electronics' => false])]);

        $this->getJson('/api/products/create')->assertOk()
            ->assertJsonPath('product_addons.clothing', true)
            ->assertJsonPath('product_addons.electronics', false);
    }

    public function test_the_store_size_guide_follows_the_clothing_add_on(): void
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $guide = DB::table('size_guides')->insertGetId([
            'name' => 'مقاسات', 'status' => 1, 'columns' => json_encode(['المقاس']), 'rows' => json_encode([['S']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->where('id', $item['product'])->update(['size_guide_id' => $guide]);
        $this->storeSettings([$this->b['warehouse']]);
        $page = fn () => $this->followingRedirects()->get("/online_store/product/{$item['product']}")->assertOk();

        $page()->assertSee('pdpSizeGuideBtn', false);

        DB::table('settings')->update(['product_addons' => json_encode(['clothing' => false])]);
        $page()->assertDontSee('pdpSizeGuideBtn', false);
    }
}
