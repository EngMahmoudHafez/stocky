<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\StoreImageVariants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** W2-C: resized WebP copies of product photos (GD) and srcset on the storefront. */
class StoreImageVariantsTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! StoreImageVariants::supported()) {
            $this->markTestSkipped('GD without WebP');
        }
        $this->dir = storage_path('framework/testing/store-images-'.uniqid());
        File::ensureDirectoryExists($this->dir);
        $img = imagecreatetruecolor(1000, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 60, 90));
        imagejpeg($img, $this->dir.'/shirt.jpg', 85);
        imagedestroy($img);
        $this->app->instance(StoreImageVariants::class, new StoreImageVariants($this->dir));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_copies_are_made_once_without_upscaling(): void
    {
        $v = app(StoreImageVariants::class);

        $this->assertNull($v->srcset('shirt.jpg'), 'no copies yet → original only');
        $this->assertSame(2, $v->generate('shirt.jpg'));
        $this->assertSame(0, $v->generate('shirt.jpg'), 'second run has nothing to do');

        $this->assertFileExists($this->dir.'/variants/shirt-400.webp');
        $this->assertFileExists($this->dir.'/variants/shirt-800.webp');
        $this->assertFileDoesNotExist($this->dir.'/variants/shirt-1200.webp');
        $this->assertSame(400, getimagesize($this->dir.'/variants/shirt-400.webp')[0]);

        $srcset = $v->srcset('shirt.jpg');
        $this->assertStringContainsString('images/products/variants/shirt-400.webp 400w', $srcset);
        $this->assertStringContainsString('images/products/variants/shirt-800.webp 800w', $srcset);
        // The original stays a candidate (with its real width) for big / retina screens.
        $this->assertStringEndsWith('images/products/shirt.jpg 1000w', $srcset);
    }

    public function test_placeholders_missing_files_and_odd_names_are_ignored(): void
    {
        $v = app(StoreImageVariants::class);

        $this->assertSame(0, $v->generate('no-image.png'));
        $this->assertSame(0, $v->generate('missing.jpg'));
        $this->assertSame(0, $v->generate('../secret.jpg'));
        $this->assertSame(0, $v->generate('https://cdn.example/x.jpg'));
        $this->assertNull($v->srcset('missing.jpg'));
        $this->assertNull($v->srcset(null));
    }

    public function test_command_converts_store_photos_and_the_card_gets_a_srcset(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 3, 250.0, ['image' => 'shirt.jpg']);
        $this->storeSettings([$b['warehouse']]);

        $html = $this->get('/online_store/shop')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('#<img src="[^"]*shirt\.jpg"[^>]*srcset=#', $html);

        $this->artisan('store:image-variants')->assertSuccessful();
        $this->assertFileExists($this->dir.'/variants/shirt-400.webp');

        $html = $this->get('/online_store/shop')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<img src="[^"]*images/products/shirt\.jpg"[^>]*srcset="[^"]*variants/shirt-400\.webp 400w#', $html);

        $page = $this->followingRedirects()->get("/online_store/product/{$item['product']}")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="pdpMainImg"[^>]*srcset="[^"]*variants/shirt-800\.webp 800w#', $page);
        $this->assertSame(1, DB::table('products')->where('image', 'shirt.jpg')->count());
    }
}
