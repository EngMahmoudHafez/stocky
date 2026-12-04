<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\StoreUrls;
use Illuminate\Support\Facades\DB;

/** W2-C: readable product/category URLs, 301s from old URLs, canonical + hreflang, sitemap. */
class StoreSeoUrlsTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5, 200.0, ['category_id' => $this->b['category'], 'name' => 'تيشيرت أوفر سايز']);
        $this->product = $this->item['product'];
        $this->storeSettings([$this->b['warehouse']], ['language' => 'ar']);
    }

    private function productPath(string $param): string
    {
        return '/online_store/product/'.rawurlencode($param);
    }

    public function test_slug_keeps_arabic_and_drops_punctuation_and_diacritics(): void
    {
        $this->assertSame('تيشيرت-أوفر-سايز', StoreUrls::slug('تيشيرت  أوفر / سايز!'));
        $this->assertSame('قميص-كتان', StoreUrls::slug('قَمِيص كـتان'));
        $this->assertSame('linen-shirt-navy-42', StoreUrls::slug('Linen Shirt – Navy (42)'));
        $this->assertSame('', StoreUrls::slug(' !!! '));
        $this->assertSame((string) $this->product, StoreUrls::productParam((object) ['id' => $this->product, 'name' => '***']));
    }

    public function test_old_product_url_redirects_permanently_to_the_slug_url(): void
    {
        $slugPath = $this->productPath($this->product.'-تيشيرت-أوفر-سايز');

        $this->get("/online_store/product/{$this->product}")->assertStatus(301)->assertRedirect($slugPath);
        $html = $this->get($slugPath)->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url($slugPath).'"', $html);

        // Outdated slug (product renamed) and the query string survives.
        $this->get($this->productPath($this->product.'-اسم-قديم').'?lang=en')->assertStatus(301)->assertRedirect($slugPath.'?lang=en');
    }

    public function test_product_cards_link_to_the_slug_url(): void
    {
        $html = $this->get('/online_store/shop')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('store.product.show', $this->product.'-تيشيرت-أوفر-سايز').'"', $html);
        $this->assertStringNotContainsString('href="'.url("/online_store/product/{$this->product}").'"', $html);
    }

    public function test_category_has_its_own_url_and_shop_filter_links_redirect_to_it(): void
    {
        $other = DB::table('categories')->insertGetId(['name' => 'بناطيل', 'code' => 'PN']);
        $otherItem = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5, 300.0, ['category_id' => $other, 'name' => 'بنطلون جينز']);
        $catUrl = route('store.category.show', $this->b['category'].'-تيشيرتات');

        $this->get("/online_store/shop?category={$this->b['category']}&sort=price_asc")
            ->assertStatus(301)->assertRedirect($catUrl.'?sort=price_asc');
        $this->get('/online_store/category/'.$this->b['category'])->assertStatus(301)->assertRedirect($catUrl);
        $this->get('/online_store/category/999999-x')->assertNotFound();

        $res = $this->get($catUrl)->assertOk();
        $ids = collect($res->viewData('products')->items())->pluck('id')->all();
        $this->assertSame([$this->product], $ids);
        $this->assertNotContains($otherItem['product'], $ids);
        $this->assertStringContainsString('<link rel="canonical" href="'.$catUrl.'"', $res->getContent());
        $this->assertStringContainsString('<title>تيشيرتات', $res->getContent());
        // The switcher keeps the category URL clean (no internal ?category=).
        $this->assertStringContainsString('href="'.$catUrl.'?lang=en" hreflang="en"', $res->getContent());
    }

    public function test_hreflang_alternates_and_canonical_follow_the_page_language(): void
    {
        $slugUrl = url($this->productPath($this->product.'-تيشيرت-أوفر-سايز'));

        $ar = $this->get($slugUrl)->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="ar"', $ar);
        $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="'.$slugUrl.'"', $ar);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en" href="'.$slugUrl.'?lang=en"', $ar);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.$slugUrl.'"', $ar);
        $this->assertStringContainsString('<link rel="canonical" href="'.$slugUrl.'"', $ar);
        // Language switcher points at this page in the other language, not at a bouncing /lang route.
        $this->assertStringContainsString('href="'.$slugUrl.'?lang=en" hreflang="en"', $ar);

        $en = $this->get($slugUrl.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en"', $en);
        $this->assertStringContainsString('<link rel="canonical" href="'.$slugUrl.'?lang=en"', $en);
    }

    public function test_sitemap_lists_slug_urls_categories_and_language_alternates(): void
    {
        $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
        $productLoc = url($this->productPath($this->product.'-تيشيرت-أوفر-سايز'));
        $catLoc = url('/online_store/category/'.rawurlencode($this->b['category'].'-تيشيرتات'));

        $this->assertStringContainsString('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml);
        $this->assertStringContainsString('<loc>'.$productLoc.'</loc>', $xml);
        $this->assertStringContainsString('<loc>'.$catLoc.'</loc>', $xml);
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="en" href="'.$productLoc.'?lang=en"/>', $xml);
        $this->assertStringNotContainsString('<loc>'.url("/online_store/product/{$this->product}").'</loc>', $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
    }
}
