<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\StoreImageVariants;
use Illuminate\Console\Command;

/**
 * W2-C: make the small WebP copies (400/800/1200 px) of online-store product
 * photos that do not have them yet. Scheduled from routes/console.php, so new
 * uploads get copies within the hour; already-made copies are skipped, so a
 * run with nothing to do is cheap. Until a copy exists the storefront just
 * shows the original photo.
 */
class StoreImageVariantsCommand extends Command
{
    protected $signature = 'store:image-variants {--limit=150 : Photos to convert per run}';

    protected $description = 'Create resized WebP copies of storefront product photos (srcset)';

    public function handle(): int
    {
        if (! StoreImageVariants::supported()) {
            $this->warn('GD with WebP support is not available on this server: storefront keeps using the original photos.');

            return self::SUCCESS;
        }
        $variants = app(StoreImageVariants::class);
        $limit = max(1, (int) $this->option('limit'));
        $converted = 0;
        $written = 0;

        Product::query()
            ->whereNull('deleted_at')
            ->where('is_active', 1)
            ->where('hide_from_online_store', 0)
            ->with(['images:id,product_id,image_path,is_main,sort_order', 'variants:id,product_id,image'])
            ->select('id', 'image')
            ->orderByDesc('id')
            ->chunk(200, function ($products) use ($variants, $limit, &$converted, &$written) {
                foreach ($products as $p) {
                    $files = array_merge($p->productGalleryFilenames(), $p->variants->pluck('image')->all());
                    foreach (array_unique(array_filter($files)) as $file) {
                        $made = $variants->generate((string) $file);
                        if ($made > 0) {
                            $written += $made;
                            if (++$converted >= $limit) {
                                return false;
                            }
                        }
                    }
                }
            });

        $this->info("Photos converted: {$converted}, WebP files written: {$written}.");

        return self::SUCCESS;
    }
}
