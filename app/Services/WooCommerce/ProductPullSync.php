<?php

namespace App\Services\WooCommerce;

use App\Models\Brand as PosBrand;
use App\Models\Category;
use App\Models\Category as PosCategory;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Services\WooCommerce\Concerns\WooBrandImages;
use App\Services\WooCommerce\Concerns\WooSyncCore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Product pull: WooCommerce products and variations into Stocky, with the local
 * category / brand / unit / warehouse defaults they need.
 *
 * Moved verbatim from SyncService, which builds this class with its Client and
 * delegates to it, so every caller keeps using SyncService.
 */
class ProductPullSync
{
    use WooBrandImages;
    use WooSyncCore;

    // ---------------------------------------------------------------------
    // Pull products (Woo -> POS)
    // ---------------------------------------------------------------------
    public function syncProducts(?callable $progress = null): array
    {
        // Backward compatible alias
        return $this->pullProducts(false, $progress);
    }

    private function ensureDefaultCategoryId(): int
    {
        $id = (int) (Category::whereNull('deleted_at')->min('id') ?? 0);

        return $id > 0 ? $id : 1;
    }

    /**
     * Ensure a Woo category exists locally (create/restore + link by woocommerce_id).
     * Used by Woo -> Stocky product pull to satisfy "auto-create missing" requirement.
     */
    private function ensureLocalCategoryFromWoo(int $wooCatId, ?array $inline = null): ?PosCategory
    {
        static $cache = [];
        if ($wooCatId <= 0) {
            return null;
        }
        if (isset($cache[$wooCatId]) && $cache[$wooCatId] instanceof PosCategory) {
            return $cache[$wooCatId];
        }

        // Prefer existing mapping (including soft-deleted; we restore it).
        $cat = PosCategory::withTrashed()->where('woocommerce_id', $wooCatId)->first();
        if ($cat) {
            if ($cat->deleted_at !== null) {
                $cat->deleted_at = null;
                $cat->save();
            }
            $cache[$wooCatId] = $cat;

            return $cat;
        }

        $name = '';
        if (is_array($inline)) {
            $name = trim((string) ($inline['name'] ?? ''));
        }

        // Fetch from Woo if not provided inline.
        if ($name === '') {
            try {
                $res = $this->client->getNoRetry('products/categories/'.$wooCatId, [], 20, 5);
                if ($res->successful()) {
                    $body = $res->json();
                    if (is_array($body)) {
                        $name = trim((string) ($body['name'] ?? ''));
                    }
                }
            } catch (Throwable $e) {
            }
        }

        if ($name === '') {
            return null;
        }

        try {
            DB::transaction(function () use ($wooCatId, $name, &$cat) {
                // Link by woocommerce_id, else by exact name.
                $cat = PosCategory::withTrashed()->firstOrNew(['woocommerce_id' => $wooCatId]);
                if (! $cat->exists) {
                    $cat = PosCategory::withTrashed()->where('name', $name)->first() ?? $cat;
                }

                $cat->name = $name;
                $cat->woocommerce_id = $wooCatId;
                $cat->code = $cat->code ?? ('CAT-'.$wooCatId);
                $cat->deleted_at = null;
                $cat->save();
            }, 3);
        } catch (Throwable $e) {
            $this->log('products.pull', 'warning', 'Failed creating missing category from Woo', [
                'woocommerce_category_id' => $wooCatId,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($cat) {
            $cache[$wooCatId] = $cat;
        }

        return $cat;
    }

    /**
     * Ensure a Woo brand exists locally (create/restore + link by woocommerce_id).
     * Used by Woo -> Stocky product pull to satisfy "auto-create missing" requirement.
     */
    private function ensureLocalBrandFromWoo(int $wooBrandId, ?array $inline = null): ?PosBrand
    {
        static $cache = [];
        if ($wooBrandId <= 0) {
            return null;
        }
        if (isset($cache[$wooBrandId]) && $cache[$wooBrandId] instanceof PosBrand) {
            return $cache[$wooBrandId];
        }

        $brand = PosBrand::withTrashed()->where('woocommerce_id', $wooBrandId)->first();
        if ($brand) {
            if ($brand->deleted_at !== null) {
                $brand->deleted_at = null;
                $brand->save();
            }
            $cache[$wooBrandId] = $brand;

            return $brand;
        }

        $name = '';
        $description = '';
        $imageSrc = '';
        if (is_array($inline)) {
            $name = trim((string) ($inline['name'] ?? ''));
            $description = (string) ($inline['description'] ?? '');
            $img = $inline['image'] ?? null;
            if (is_array($img)) {
                $imageSrc = (string) ($img['src'] ?? '');
            }
        }

        if ($name === '') {
            try {
                $res = $this->client->getNoRetry('products/brands/'.$wooBrandId, [], 20, 5);
                if ($res->successful()) {
                    $body = $res->json();
                    if (is_array($body)) {
                        $name = trim((string) ($body['name'] ?? ''));
                        $description = (string) ($body['description'] ?? $description);
                        $img = $body['image'] ?? null;
                        if (is_array($img)) {
                            $imageSrc = (string) ($img['src'] ?? $imageSrc);
                        }
                    }
                }
            } catch (Throwable $e) {
            }
        }

        if ($name === '') {
            return null;
        }

        try {
            DB::transaction(function () use ($wooBrandId, $name, $description, $imageSrc, &$brand) {
                $brand = PosBrand::withTrashed()->firstOrNew(['woocommerce_id' => $wooBrandId]);
                if (! $brand->exists) {
                    $brand = PosBrand::withTrashed()->where('name', $name)->first() ?? $brand;
                }

                $brand->name = $name;
                $brand->description = (string) $description;
                $brand->woocommerce_id = $wooBrandId;
                $brand->deleted_at = null;

                // Best-effort: download and store brand image if we have a source.
                if (trim($imageSrc) !== '') {
                    $filename = $this->downloadBrandImage((string) $imageSrc, $wooBrandId);
                    if ($filename !== null) {
                        $brand->image = $filename;
                    }
                }

                // If Woo has no image, always keep a placeholder instead of NULL.
                // (Prevents broken images in UI and matches product placeholder behavior.)
                $currentImage = trim((string) ($brand->image ?? ''));
                if ($currentImage === '') {
                    $brand->image = 'no-image.png';
                }

                $brand->save();
            }, 3);
        } catch (Throwable $e) {
            $this->log('products.pull', 'warning', 'Failed creating missing brand from Woo', [
                'woocommerce_brand_id' => $wooBrandId,
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($brand) {
            $cache[$wooBrandId] = $brand;
        }

        return $brand;
    }

    private function ensureDefaultUnitId(): int
    {
        try {
            $id = (int) (Unit::whereNull('deleted_at')->min('id') ?? 0);

            return $id > 0 ? $id : 1;
        } catch (Throwable $e) {
            return 1;
        }
    }

    private function ensureDefaultWarehouseId(): int
    {
        try {
            $settings = Setting::whereNull('deleted_at')->first();
            $candidate = $settings ? (int) ($settings->warehouse_id ?? 0) : 0;
            if ($candidate > 0 && Warehouse::where('id', $candidate)->whereNull('deleted_at')->exists()) {
                return $candidate;
            }
            $id = (int) (Warehouse::whereNull('deleted_at')->min('id') ?? 0);

            return $id > 0 ? $id : 1;
        } catch (Throwable $e) {
            return 1;
        }
    }

    /**
     * Ensure the given product exists in product_warehouse for ALL warehouses.
     *
     * - Creates missing rows with qte=0, manage_stock=1 (non-variant row: product_variant_id = null)
     * - Revives soft-deleted rows (sets deleted_at=null, qte=0)
     *
     * This is required so newly pulled products are immediately available across all warehouses.
     */
    private function ensureProductInAllWarehouses(int $productId): void
    {
        if ($productId <= 0) {
            return;
        }

        try {
            $warehouseIds = Warehouse::whereNull('deleted_at')
                ->pluck('id')
                ->map(fn ($v) => (int) $v)
                ->filter(fn ($v) => $v > 0)
                ->values()
                ->all();

            if (empty($warehouseIds)) {
                return;
            }

            $rows = DB::table('product_warehouse')
                ->where('product_id', $productId)
                ->whereNull('product_variant_id')
                ->whereIn('warehouse_id', $warehouseIds)
                ->get(['warehouse_id', 'deleted_at']);

            $existingActive = [];
            $existingDeleted = [];
            foreach ($rows as $r) {
                $wid = (int) ($r->warehouse_id ?? 0);
                if ($wid <= 0) {
                    continue;
                }
                if (! empty($r->deleted_at)) {
                    $existingDeleted[$wid] = true;
                } else {
                    $existingActive[$wid] = true;
                }
            }

            $now = now();

            $toInsert = [];
            foreach ($warehouseIds as $wid) {
                if (isset($existingActive[$wid]) || isset($existingDeleted[$wid])) {
                    continue;
                }
                $toInsert[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $wid,
                    'product_variant_id' => null,
                    'qte' => 0,
                    'manage_stock' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ];
            }
            if (! empty($toInsert)) {
                DB::table('product_warehouse')->insert($toInsert);
            }

            if (! empty($existingDeleted)) {
                DB::table('product_warehouse')
                    ->where('product_id', $productId)
                    ->whereNull('product_variant_id')
                    ->whereIn('warehouse_id', array_keys($existingDeleted))
                    ->update([
                        'deleted_at' => null,
                        'qte' => 0,
                        'manage_stock' => 1,
                        'updated_at' => $now,
                    ]);
            }
        } catch (Throwable $e) {
            // best-effort
        }
    }

    /**
     * Ensure the given product VARIANT exists in product_warehouse for ALL warehouses.
     *
     * Creates missing rows with qte=0, manage_stock=1 for the variant (product_variant_id = $variantId).
     */
    private function ensureVariantInAllWarehouses(int $productId, int $variantId): void
    {
        if ($productId <= 0 || $variantId <= 0) {
            return;
        }

        try {
            $warehouseIds = Warehouse::whereNull('deleted_at')
                ->pluck('id')
                ->map(fn ($v) => (int) $v)
                ->filter(fn ($v) => $v > 0)
                ->values()
                ->all();

            if (empty($warehouseIds)) {
                return;
            }

            $rows = DB::table('product_warehouse')
                ->where('product_id', $productId)
                ->where('product_variant_id', $variantId)
                ->whereIn('warehouse_id', $warehouseIds)
                ->get(['warehouse_id', 'deleted_at']);

            $existingActive = [];
            $existingDeleted = [];
            foreach ($rows as $r) {
                $wid = (int) ($r->warehouse_id ?? 0);
                if ($wid <= 0) {
                    continue;
                }
                if (! empty($r->deleted_at)) {
                    $existingDeleted[$wid] = true;
                } else {
                    $existingActive[$wid] = true;
                }
            }

            $now = now();

            $toInsert = [];
            foreach ($warehouseIds as $wid) {
                if (isset($existingActive[$wid]) || isset($existingDeleted[$wid])) {
                    continue;
                }
                $toInsert[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $wid,
                    'product_variant_id' => $variantId,
                    'qte' => 0,
                    'manage_stock' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ];
            }
            if (! empty($toInsert)) {
                DB::table('product_warehouse')->insert($toInsert);
            }

            if (! empty($existingDeleted)) {
                DB::table('product_warehouse')
                    ->where('product_id', $productId)
                    ->where('product_variant_id', $variantId)
                    ->whereIn('warehouse_id', array_keys($existingDeleted))
                    ->update([
                        'deleted_at' => null,
                        'qte' => 0,
                        'manage_stock' => 1,
                        'updated_at' => $now,
                    ]);
            }
        } catch (Throwable $e) {
            // best-effort
        }
    }

    /**
     * Woo -> Stocky: pull variations for a variable product into product_variants and product_warehouse.
     */
    private function pullWooVariationsIntoStocky(Product $product, int $wooProductId, int $defaultWarehouseId, ?callable $shouldCancel = null): void
    {
        if ($wooProductId <= 0 || (int) $product->id <= 0) {
            return;
        }

        $page = 1;
        $per = 100;
        $cap = (int) env('WOO_PULL_VARIATIONS_PAGE_CAP', 50);
        $cap = max(1, min(500, $cap));

        while ($page <= $cap) {
            if ($shouldCancel) {
                $shouldCancel();
            }

            $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                'page' => $page,
                'per_page' => $per,
                'status' => 'any',
                'orderby' => 'id',
                'order' => 'asc',
                'context' => 'edit',
            ], 30, 5);

            if (! $res->successful()) {
                // Fallback for stores that block context=edit
                $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                    'page' => $page,
                    'per_page' => $per,
                    'status' => 'any',
                    'orderby' => 'id',
                    'order' => 'asc',
                ], 30, 5);
            }

            if (! $res->successful()) {
                $this->log('variants.pull', 'warning', 'Failed fetching Woo variations', [
                    'woocommerce_id' => $wooProductId,
                    'status' => $res->status(),
                    'body' => $res->body(),
                    'page' => $page,
                ]);
                break;
            }

            $items = $res->json();
            if (! is_array($items) || empty($items)) {
                break;
            }

            foreach ($items as $v) {
                if (! is_array($v)) {
                    continue;
                }
                $varWooId = (int) ($v['id'] ?? 0);
                if ($varWooId <= 0) {
                    continue;
                }

                $sku = trim((string) ($v['sku'] ?? ''));
                if ($sku === '') {
                    $sku = (string) ($product->code ?? '').'-'.$varWooId;
                }

                // Build a readable variant name from attributes options (e.g. "Red / XL")
                $optParts = [];
                $attrs = $v['attributes'] ?? [];
                if (is_array($attrs)) {
                    foreach ($attrs as $a) {
                        if (! is_array($a)) {
                            continue;
                        }
                        $opt = trim((string) ($a['option'] ?? ''));
                        if ($opt !== '') {
                            $optParts[] = $opt;
                        }
                    }
                }
                $variantName = trim(implode(' / ', $optParts));
                if ($variantName === '') {
                    $variantName = 'Variant '.$varWooId;
                }

                $price = $v['regular_price'] ?? ($v['price'] ?? null);
                $priceF = ($price !== null && $price !== '' && is_numeric($price)) ? (float) $price : 0.0;

                DB::transaction(function () use ($product, $varWooId, $sku, $variantName, $priceF, $defaultWarehouseId, $v) {
                    // Find existing local variant by Woo variation id, else by code within the product.
                    $pv = ProductVariant::whereNull('deleted_at')
                        ->where('product_id', (int) $product->id)
                        ->where(function ($q) use ($varWooId, $sku) {
                            $q->where('woocommerce_variation_id', $varWooId);
                            if ($sku !== '') {
                                $q->orWhere('code', $sku);
                            }
                        })
                        ->first();

                    if (! $pv) {
                        $pv = new ProductVariant;
                        $pv->product_id = (int) $product->id;
                    }

                    $pv->woocommerce_variation_id = $varWooId;
                    $pv->name = $variantName;
                    $pv->code = $sku;

                    // Barcode (GTIN / UPC / EAN / ISBN) from Woo variation Global Unique ID (WooCommerce 9.2+).
                    if (array_key_exists('global_unique_id', $v)) {
                        $vGtin = trim((string) ($v['global_unique_id'] ?? ''));
                        $pv->gtin = $vGtin !== '' ? $vGtin : null;
                    }

                    $pv->price = $priceF;
                    // Keep cost aligned to price (same policy as product pull)
                    $pv->cost = $priceF;
                    // Keep variant image default unless you implement per-variation image pull
                    if (empty($pv->image)) {
                        $pv->image = 'no-image.png';
                    }
                    $pv->save();

                    // Dimensions fallback (Woo variations -> Stocky product)
                    // Many Woo stores leave parent dimensions empty and set them on variations.
                    // Stocky stores dimensions on the product record, so fill missing fields from the first variation that provides them.
                    $vdims = $v['dimensions'] ?? null;
                    if (is_array($vdims)) {
                        $lenRaw = trim((string) ($vdims['length'] ?? ''));
                        $widRaw = trim((string) ($vdims['width'] ?? ''));
                        $heiRaw = trim((string) ($vdims['height'] ?? ''));

                        $len = ($lenRaw !== '' && is_numeric($lenRaw)) ? (float) $lenRaw : null;
                        $wid = ($widRaw !== '' && is_numeric($widRaw)) ? (float) $widRaw : null;
                        $hei = ($heiRaw !== '' && is_numeric($heiRaw)) ? (float) $heiRaw : null;

                        $dirty = false;
                        $curLen = $product->length;
                        $curWid = $product->width;
                        $curHei = $product->height;

                        // Treat 0 as "unset" (common when UI/DB defaulted to 0).
                        $lenEmpty = ($curLen === null) || (is_numeric($curLen) && (float) $curLen == 0.0);
                        $widEmpty = ($curWid === null) || (is_numeric($curWid) && (float) $curWid == 0.0);
                        $heiEmpty = ($curHei === null) || (is_numeric($curHei) && (float) $curHei == 0.0);

                        if ($lenEmpty && $len !== null) {
                            $product->length = $len;
                            $dirty = true;
                        }
                        if ($widEmpty && $wid !== null) {
                            $product->width = $wid;
                            $dirty = true;
                        }
                        if ($heiEmpty && $hei !== null) {
                            $product->height = $hei;
                            $dirty = true;
                        }

                        if ($dirty) {
                            $product->save();
                        }
                    }

                    // Ensure variant exists across ALL warehouses
                    $this->ensureVariantInAllWarehouses((int) $product->id, (int) $pv->id);

                    // Apply stock qty to DEFAULT warehouse (if Woo provides it)
                    $qty = $v['stock_quantity'] ?? null;
                    if ($qty !== null && $qty !== '' && is_numeric($qty)) {
                        // WooCommerce's quantity becomes the balance: the difference is
                        // moved through StockService (locked + logged).
                        app(StockService::class)->setBalance((int) $defaultWarehouseId, (int) $product->id, (int) $pv->id,
                            (float) $qty, 'woocommerce_sync', (int) $product->id, ['reason' => 'WooCommerce stock pull']);
                    }
                }, 3);
            }

            if (count($items) < $per) {
                break;
            }
            $page++;
        }
    }

    private function downloadWooProductImage(string $url, int $wooId): ?string
    {
        try {
            $url = trim($url);
            if ($url === '') {
                return null;
            }

            // Handle scheme-relative urls like //example.com/img.jpg
            if (str_starts_with($url, '//')) {
                $url = 'https:'.$url;
            }

            $res = Http::timeout(30)
                ->connectTimeout(5)
                ->withHeaders([
                    'User-Agent' => 'StockyWooSync/1.0',
                    'Accept' => '*/*',
                ])
                ->get($url);

            if (! $res->successful()) {
                $this->log('products.pull', 'warning', 'Failed downloading product image', [
                    'woocommerce_id' => $wooId,
                    'url' => $url,
                    'status' => $res->status(),
                    'content_type' => (string) ($res->header('Content-Type') ?? ''),
                ]);

                return null;
            }

            $body = $res->body();
            if ($body === '') {
                $this->log('products.pull', 'warning', 'Empty body when downloading product image', [
                    'woocommerce_id' => $wooId,
                    'url' => $url,
                    'status' => $res->status(),
                ]);

                return null;
            }

            // Determine extension from Content-Type (preferred), fall back to url path.
            $ext = 'jpg';
            $ct = strtolower((string) ($res->header('Content-Type') ?? ''));
            if (str_contains($ct, 'png')) {
                $ext = 'png';
            } elseif (str_contains($ct, 'webp')) {
                $ext = 'webp';
            } elseif (str_contains($ct, 'gif')) {
                $ext = 'gif';
            } elseif (str_contains($ct, 'jpeg') || str_contains($ct, 'jpg')) {
                $ext = 'jpg';
            } else {
                $path = parse_url($url, PHP_URL_PATH);
                $guess = is_string($path) ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
                if (in_array($guess, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                    $ext = $guess === 'jpeg' ? 'jpg' : $guess;
                }
            }

            $dir = public_path('images/products');
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (! is_dir($dir)) {
                $this->log('products.pull', 'warning', 'Product images directory missing/unwritable', [
                    'woocommerce_id' => $wooId,
                    'dir' => $dir,
                ]);

                return null;
            }

            $filename = 'woo_product_'.$wooId.'_'.uniqid().'.'.$ext;
            $filePath = $dir.DIRECTORY_SEPARATOR.$filename;
            if (file_put_contents($filePath, $body) === false) {
                $this->log('products.pull', 'warning', 'Failed saving downloaded product image', [
                    'woocommerce_id' => $wooId,
                    'path' => $filePath,
                    'url' => $url,
                ]);

                return null;
            }

            return $filename;
        } catch (Throwable $e) {
            $this->log('products.pull', 'warning', 'Product image download exception: '.$e->getMessage(), [
                'woocommerce_id' => $wooId,
                'url' => $url,
            ]);

            return null;
        }
    }

    /**
     * Extract a "cost" value from a WooCommerce product payload.
     *
     * WooCommerce core does not have a standard cost field, so we try common plugin/meta keys.
     */
    private function extractWooProductCost(array $wp): ?float
    {
        // Some plugins expose direct fields
        $directKeys = ['cost', 'cost_price', 'purchase_price', 'cog_cost', 'cogs_cost'];
        foreach ($directKeys as $k) {
            if (array_key_exists($k, $wp)) {
                $v = $wp[$k];
                if ($v === null || $v === '') {
                    continue;
                }
                if (is_numeric($v)) {
                    return (float) $v;
                }
                if (is_string($v)) {
                    $v2 = trim(str_replace([',', ' '], ['', ''], $v));
                    if ($v2 !== '' && is_numeric($v2)) {
                        return (float) $v2;
                    }
                }
            }
        }

        // Meta data array: [{id,key,value}, ...]
        $meta = $wp['meta_data'] ?? null;
        if (! is_array($meta) || empty($meta)) {
            return null;
        }

        // Common meta keys used by cost-of-goods plugins
        $metaKeys = [
            '_wc_cog_cost',           // WooCommerce Cost of Goods (varies)
            '_wc_cog_product_cost',   // alternative
            '_alg_wc_cog_cost',       // Algolia/Booster COG
            '_cog_cost',              // generic
            '_cogs_cost',             // generic
            '_cost',                  // generic
            'cost',                   // generic
            'cost_price',             // generic
            '_wcfm_product_cost',     // WCFM
            '_product_cost',          // generic
            '_purchase_price',        // generic
        ];

        foreach ($meta as $m) {
            if (! is_array($m)) {
                continue;
            }
            $key = (string) ($m['key'] ?? '');
            if ($key === '') {
                continue;
            }
            if (! in_array($key, $metaKeys, true)) {
                continue;
            }
            $val = $m['value'] ?? null;
            if ($val === null || $val === '') {
                continue;
            }
            if (is_numeric($val)) {
                return (float) $val;
            }
            if (is_string($val)) {
                $v2 = trim(str_replace([',', ' '], ['', ''], $val));
                if ($v2 !== '' && is_numeric($v2)) {
                    return (float) $v2;
                }
            }
        }

        return null;
    }

    /**
     * Pull WooCommerce products into Stocky.
     *
     * - Maps by woocommerce_id first, then SKU(code)
     * - Creates missing products with safe defaults
     * - Best-effort maps category (Woo categories -> local categories by woocommerce_id)
     * - Best-effort maps brand (Woo product_brand -> local brands by woocommerce_id)
     * - Best-effort downloads the first Woo image into public/images/products
     * - Creates/updates product_warehouse qty for default warehouse when stock_quantity is provided
     */
    public function pullProducts(
        bool $onlyUnsynced = false,
        ?callable $progress = null,
        ?callable $shouldCancel = null,
        ?int $maxProducts = null,
        int $startPage = 1,
        int $startIndex = 0
    ): array {
        $created = 0;
        $updated = 0;
        $errors = 0;
        $processed = 0;
        $skipped = 0;

        $page = max(1, $startPage);
        $perPage = 50;
        $defaultCategoryId = $this->ensureDefaultCategoryId();
        $defaultUnitId = $this->ensureDefaultUnitId();
        $defaultWarehouseId = $this->ensureDefaultWarehouseId();
        $indexInPage = max(0, $startIndex);
        $done = false;
        $remoteTotal = null;

        while (true) {
            if ($shouldCancel) {
                $shouldCancel();
            }

            $res = $this->client->getNoRetry('products', [
                'page' => $page,
                'per_page' => $perPage,
                'status' => 'any',
                'orderby' => 'id',
                'order' => 'asc',
            ], 30, 5);

            if (! $res->successful()) {
                $this->log('products.pull', 'error', 'Failed fetching products page', [
                    'page' => $page,
                    'status' => $res->status(),
                    'body' => $res->body(),
                ]);
                break;
            }

            if ($remoteTotal === null) {
                $hdr = $res->header('x-wp-total');
                if ($hdr !== null && $hdr !== '') {
                    $remoteTotal = (int) $hdr;
                }
            }

            $items = $res->json();
            if (! is_array($items) || empty($items)) {
                $done = true;
                break;
            }

            $countItems = count($items);
            for ($i = $indexInPage; $i < $countItems; $i++) {
                $wp = $items[$i];
                if ($maxProducts !== null && $processed >= $maxProducts) {
                    // stop mid-page; resume from same page at this index next run
                    $done = false;
                    $indexInPage = $i;
                    break 2;
                }

                $processed++;
                $wooId = (int) ($wp['id'] ?? 0);
                $sku = trim((string) ($wp['sku'] ?? ''));
                $name = trim((string) ($wp['name'] ?? ''));
                $type = (string) ($wp['type'] ?? 'simple');

                if ($wooId <= 0 || $name === '') {
                    $skipped++;

                    continue;
                }

                // We keep initial pull conservative: skip variations (handled via local variants in Stocky)
                if ($type === 'variation') {
                    $skipped++;

                    continue;
                }

                if ($onlyUnsynced) {
                    $exists = Product::whereNull('deleted_at')
                        ->where(function ($q) use ($wooId, $sku) {
                            $q->where('woocommerce_id', $wooId);
                            if ($sku !== '') {
                                $q->orWhere('code', $sku);
                            }
                        })
                        ->exists();
                    if ($exists) {
                        $skipped++;

                        continue;
                    }
                }

                try {
                    $localProductId = 0;
                    $isVariable = ($type === 'variable');

                    DB::transaction(function () use (
                        $wp, $wooId, $sku, $name,
                        &$created, &$updated,
                        $defaultCategoryId, $defaultUnitId, $defaultWarehouseId,
                        &$localProductId, $isVariable
                    ) {
                        $product = Product::whereNull('deleted_at')->where('woocommerce_id', $wooId)->first();
                        if (! $product && $sku !== '') {
                            $product = Product::whereNull('deleted_at')->where('code', $sku)->first();
                        }
                        $isNew = false;
                        if (! $product) {
                            $isNew = true;
                            $product = new Product;
                            $product->Type_barcode = 'CODE128';
                            $product->type = $isVariable ? 'is_variant' : 'is_single';
                            $product->is_variant = $isVariable ? 1 : 0;
                            $product->is_active = 1;
                            $product->stock_alert = 0;
                            $product->tax_method = '1';
                            $product->TaxNet = 0;
                            $product->unit_id = $defaultUnitId;
                            $product->unit_sale_id = $defaultUnitId;
                            $product->unit_purchase_id = $defaultUnitId;
                            $product->category_id = $defaultCategoryId;
                            $product->cost = 0;
                        } else {
                            // Keep variant flag aligned with Woo type on update as well.
                            $product->type = $isVariable ? 'is_variant' : 'is_single';
                            $product->is_variant = $isVariable ? 1 : 0;
                        }

                        $product->woocommerce_id = $wooId;
                        $product->name = $name;
                        $product->code = $sku !== '' ? $sku : ('WC-'.$wooId);

                        // Barcode (GTIN / UPC / EAN / ISBN) from Woo Global Unique ID (WooCommerce 9.2+).
                        // Only touch when Woo actually returns the field, so older stores don't wipe it.
                        if (array_key_exists('global_unique_id', $wp)) {
                            $gtinVal = trim((string) ($wp['global_unique_id'] ?? ''));
                            $product->gtin = $gtinVal !== '' ? $gtinVal : null;
                        }

                        $price = $wp['regular_price'] ?? ($wp['price'] ?? null);
                        if ($price !== null && $price !== '') {
                            $product->price = (float) $price;
                        } elseif ($isNew) {
                            $product->price = 0;
                        }

                        // Discount sync (Woo sale price -> Stocky fixed discount)
                        // Stocky encoding: discount_method "2" = fixed amount.
                        // Compute: discount = regular_price - sale_price (clamped to >= 0).
                        $product->discount_method = '2';
                        $saleRaw = trim((string) ($wp['sale_price'] ?? ''));
                        if ($saleRaw !== '' && is_numeric($saleRaw)) {
                            $base = (float) ($product->price ?? 0);
                            $sale = (float) $saleRaw;
                            $disc = $base - $sale;
                            $product->discount = ($disc > 0) ? round($disc, 2) : 0;
                        } else {
                            // No sale price => clear local discount to keep in sync
                            $product->discount = 0;
                        }

                        // Requirement: wholesale price must always match retail price
                        // (keep consistent for both new and updated products)
                        $product->wholesale_price = (float) ($product->price ?? 0);

                        // Requirement: cost must always match retail price
                        // (overrides any Woo "cost of goods" meta)
                        $product->cost = (float) ($product->price ?? 0);

                        // Weight sync (Woo -> Stocky)
                        // WooCommerce sends weight as a string (can be empty). Always overwrite local weight (including clearing it).
                        $wooWeightRaw = trim((string) ($wp['weight'] ?? ''));
                        $product->weight = ($wooWeightRaw !== '' && is_numeric($wooWeightRaw)) ? (float) $wooWeightRaw : null;

                        // Dimensions sync (Woo -> Stocky)
                        // Woo usually sends: { dimensions: { length, width, height } } (strings),
                        // but some stores/plugins may flatten to top-level keys.
                        // If Woo provides any dimensions container/keys, overwrite local values (including clearing).
                        $dims = $wp['dimensions'] ?? null;
                        $hasAnyDimsKey = is_array($dims) || array_key_exists('length', $wp) || array_key_exists('width', $wp) || array_key_exists('height', $wp);
                        if ($hasAnyDimsKey) {
                            $lenRaw = trim((string) (is_array($dims) ? ($dims['length'] ?? '') : ($wp['length'] ?? '')));
                            $widRaw = trim((string) (is_array($dims) ? ($dims['width'] ?? '') : ($wp['width'] ?? '')));
                            $heiRaw = trim((string) (is_array($dims) ? ($dims['height'] ?? '') : ($wp['height'] ?? '')));
                            $product->length = ($lenRaw !== '' && is_numeric($lenRaw)) ? (float) $lenRaw : null;
                            $product->width = ($widRaw !== '' && is_numeric($widRaw)) ? (float) $widRaw : null;
                            $product->height = ($heiRaw !== '' && is_numeric($heiRaw)) ? (float) $heiRaw : null;
                        }

                        // Description sync (Woo -> Stocky)
                        // Prefer full description, fallback to short description.
                        // Always overwrite local note (including clearing it) to keep in sync.
                        $descHtml = (string) ($wp['description'] ?? ($wp['short_description'] ?? ''));
                        $descPlain = trim(strip_tags($descHtml));
                        $product->note = $descPlain !== '' ? $descPlain : null;

                        // Category mapping (first Woo category)
                        $cats = $wp['categories'] ?? [];
                        if (is_array($cats) && ! empty($cats)) {
                            $first = $cats[0];
                            $wooCatId = is_array($first) ? (int) ($first['id'] ?? 0) : (int) $first;
                            if ($wooCatId > 0) {
                                $inline = is_array($first) ? $first : null;
                                $localCat = $this->ensureLocalCategoryFromWoo($wooCatId, $inline);
                                if ($localCat) {
                                    $product->category_id = (int) $localCat->id;
                                }
                            }
                        }

                        // Brand mapping (first Woo brand)
                        $brands = $wp['brands'] ?? [];
                        if (is_array($brands) && ! empty($brands)) {
                            $firstB = $brands[0];
                            $wooBrandId = is_array($firstB) ? (int) ($firstB['id'] ?? 0) : (int) $firstB;
                            if ($wooBrandId > 0) {
                                $inlineB = is_array($firstB) ? $firstB : null;
                                $localBrand = $this->ensureLocalBrandFromWoo($wooBrandId, $inlineB);
                                if ($localBrand) {
                                    $product->brand_id = (int) $localBrand->id;
                                }
                            }
                        }

                        // Image (first Woo image) -> download
                        $src = '';
                        $images = $wp['images'] ?? null;
                        if (is_array($images) && ! empty($images)) {
                            $img0 = $images[0];
                            if (is_array($img0)) {
                                $src = (string) ($img0['src'] ?? ($img0['url'] ?? ''));
                            } elseif (is_string($img0)) {
                                $src = $img0;
                            }
                        }
                        // Some Woo versions/plugins expose a featured url separately.
                        if ($src === '') {
                            $src = (string) ($wp['featured_src'] ?? '');
                        }
                        // Fallback: some payloads may use `image` instead of `images`.
                        if ($src === '') {
                            $img = $wp['image'] ?? null;
                            if (is_array($img)) {
                                // Variation schema uses array-of-image; keep generic.
                                if (isset($img['src'])) {
                                    $src = (string) ($img['src'] ?? ($img['url'] ?? ''));
                                } elseif (isset($img[0]) && is_array($img[0])) {
                                    $src = (string) ($img[0]['src'] ?? ($img[0]['url'] ?? ''));
                                }
                            }
                        }

                        if ($src !== '') {
                            $filename = $this->downloadWooProductImage($src, $wooId);
                            // If download fails, treat as missing image.
                            $product->image = $filename ?: 'no-image.png';
                        } else {
                            // Woo has no image => force placeholder.
                            $product->image = 'no-image.png';
                        }

                        $product->save();
                        $localProductId = (int) $product->id;

                        // Ensure product is linked to ALL warehouses (qty defaults to 0).
                        // This is required so pulled products are available everywhere.
                        $this->ensureProductInAllWarehouses((int) $product->id);

                        // Stock (default warehouse)
                        $qty = $wp['stock_quantity'] ?? null;
                        if ($qty !== null && $qty !== '') {
                            // WooCommerce's quantity becomes the balance (locked + logged).
                            app(StockService::class)->setBalance((int) $defaultWarehouseId, (int) $product->id, null,
                                (float) $qty, 'woocommerce_sync', (int) $product->id, ['reason' => 'WooCommerce stock pull']);
                        }

                        $isNew ? $created++ : $updated++;
                    }, 3);

                    // Variable products: pull variations as local variants and link them to ALL warehouses too.
                    if ($isVariable && $localProductId > 0) {
                        $p = Product::whereKey($localProductId)->first();
                        if ($p) {
                            $this->pullWooVariationsIntoStocky($p, $wooId, $defaultWarehouseId, $shouldCancel);
                        }
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('products.pull', 'error', $e->getMessage(), [
                        'woocommerce_id' => $wooId,
                        'sku' => $sku,
                    ]);
                }

                if ($progress) {
                    $progress([
                        'page' => $page,
                        'processed' => $processed,
                        'created' => $created,
                        'updated' => $updated,
                        'errors' => $errors,
                        'current_woocommerce_id' => $wooId,
                        'current_sku' => $sku,
                        'stage' => 'pulling',
                        'worker_heartbeat_at' => now()->toDateTimeString(),
                    ]);
                }
            }

            if (count($items) < $perPage) {
                $done = true;
                $indexInPage = 0;
                break;
            }
            // full page processed => next page, reset index
            $page++;
            $indexInPage = 0;
        }

        $this->log('products.pull', 'info', 'Products pull completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'processed' => $processed,
            'skipped' => $skipped,
        ]);

        return [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'processed' => $processed,
            'skipped' => $skipped,
            'remote_total' => $remoteTotal,
            'cursor_page' => $page,
            'cursor_index' => $indexInPage,
            'done' => (bool) $done,
        ];
    }
}
