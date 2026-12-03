<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Arabic storefront loads an Arabic web font; banners reserve their space. */
class StoreLayoutTest extends MysqlTestCase
{
    use StoreTestHelpers;

    public function test_arabic_homepage_loads_cairo_and_banners_have_dimensions(): void
    {
        $b = $this->retailBasics();
        $this->storeSettings([$b['warehouse']], ['language' => 'ar']);
        DB::table('store_banners')->insert(['title' => 'تخفيضات', 'image' => 'images/brands/no-image.png', 'position' => 'top_left', 'active' => 1]);
        app()->setLocale('ar');

        $html = $this->get('/online_store')->assertOk()->getContent();

        $this->assertStringContainsString('family=Cairo', $html);
        $this->assertStringContainsString("font-family: 'Cairo'", $html);
        $this->assertMatchesRegularExpression('/<img src="[^"]*no-image\.png" width="\d+" height="\d+"/', $html);
    }
}
