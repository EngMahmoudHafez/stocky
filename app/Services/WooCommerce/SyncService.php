<?php

namespace App\Services\WooCommerce;

use App\Models\Brand as PosBrand;
use App\Models\Category as PosCategory;
use App\Models\Client as PosClient;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\PaymentSale;
use App\Models\PaymentMethod;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WooCommerceLog;
use App\Models\WooCommerceSetting;
use App\Services\WooCommerce\Concerns\WooSyncCore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;
use App\Services\WooCommerce\Concerns\WooAddressing;
use App\Services\WooCommerce\Concerns\WooProductImages;
use App\Services\WooCommerce\Concerns\WooBrandImages;

class SyncService
{
    use WooSyncCore;
    use WooAddressing;
    use WooProductImages;
    use WooBrandImages;

    // ---- Sync components: built on first use, sharing this Client ----
    private ?CustomerSync $customers = null;

    private function customers(): CustomerSync
    {
        return $this->customers ??= new CustomerSync($this->client);
    }

    private ?CatalogSync $catalog = null;

    private function catalog(): CatalogSync
    {
        return $this->catalog ??= new CatalogSync($this->client);
    }

    private ?StockSync $stock = null;

    private function stock(): StockSync
    {
        return $this->stock ??= new StockSync($this->client);
    }

    private ?OrderSync $orders = null;

    private function orders(): OrderSync
    {
        return $this->orders ??= new OrderSync($this->client);
    }

    private ?ProductPullSync $productPull = null;

    private function productPull(): ProductPullSync
    {
        return $this->productPull ??= new ProductPullSync($this->client);
    }

    public function pullOrders(int $userId, ?int $warehouseId = null, ?callable $progress = null): array
    {
        return $this->orders()->pullOrders($userId, $warehouseId, $progress);
    }

    public function pullSingleOrder(int $wooOrderId, int $userId, ?int $warehouseId = null): array
    {
        return $this->orders()->pullSingleOrder($wooOrderId, $userId, $warehouseId);
    }

    public static function fromSettings(WooCommerceSetting $settings): self
    {
        return new self(new Client($settings->store_url, $settings->consumer_key, $settings->consumer_secret));
    }

    // ---------------------------------------------------------------------
    // Connection
    // ---------------------------------------------------------------------
    public function testConnection(): array
    {
        $res = $this->client->getNoRetry('system_status', [], 20, 5);

        if ($res->successful()) {
            return ['ok' => true, 'data' => $res->json()];
        }

        return ['ok' => false, 'status' => $res->status(), 'error' => $res->body()];
    }

    // ---------------------------------------------------------------------
    // Helpers (meta + strict identity)
    // ---------------------------------------------------------------------
    private function wooMetaValue(array $wooProduct, string $key): ?string
    {
        $meta = $wooProduct['meta_data'] ?? null;
        if (!is_array($meta)) {
            return null;
        }

        foreach ($meta as $m) {
            if (!is_array($m)) {
                continue;
            }
            if (($m['key'] ?? null) === $key) {
                $v = $m['value'] ?? null;
                if ($v === null) {
                    return null;
                }
                $s = trim((string) $v);
                return $s === '' ? null : $s;
            }
        }

        return null;
    }

    /**
     * Resolve WooCommerce "uncategorized" category ID (best-effort).
     * Some stores do NOT use id=1 for Uncategorized, so we query by slug.
     */
    private function wooUncategorizedCategoryId(): int
    {
        static $cached = null;
        if (is_int($cached)) {
            return $cached;
        }

        try {
            $res = $this->client->getNoRetry('products/categories', [
                'slug' => 'uncategorized',
                'per_page' => 100,
                'page' => 1,
                '_fields' => 'id,slug',
                'context' => 'edit',
            ], 20, 5);
            if (!$res->successful()) {
                $cached = 1;
                return $cached;
            }

            $body = $res->json();
            $items = is_array($body) ? ($body['categories'] ?? $body) : [];
            if (is_array($items)) {
                foreach ($items as $it) {
                    if (!is_array($it)) continue;
                    if (($it['slug'] ?? null) === 'uncategorized') {
                        $id = (int) ($it['id'] ?? 0);
                        if ($id > 0) {
                            $cached = $id;
                            return $cached;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        // Fallback (common default)
        $cached = 1;
        return $cached;
    }

    /**
     * Load Woo product category IDs (best-effort).
     */
    private function wooProductCategoryIds(int $wooProductId): array
    {
        if ($wooProductId <= 0) {
            return [];
        }

        try {
            $res = $this->client->getNoRetry('products/'.$wooProductId, [
                '_fields' => 'id,categories',
                'context' => 'edit',
            ], 20, 5);
            if (!$res->successful()) {
                return [];
            }
            $body = $res->json();
            if (!is_array($body)) {
                return [];
            }
            $cats = $body['categories'] ?? [];
            if (!is_array($cats)) {
                return [];
            }
            $ids = [];
            foreach ($cats as $c) {
                if (!is_array($c)) continue;
                $id = (int) ($c['id'] ?? 0);
                if ($id > 0) $ids[$id] = true;
            }
            return array_map('intval', array_keys($ids));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Should we apply categories on update?
     *
     * We only auto-update categories when the Woo product is effectively "uncategorized",
     * to avoid unnecessary updates (and to prevent overwriting manual category edits in Woo).
     */
    private function wooProductNeedsCategoryFix(int $wooProductId): bool
    {
        if ($wooProductId <= 0) {
            return true;
        }

        $ids = $this->wooProductCategoryIds($wooProductId);
        if (empty($ids)) {
            return true;
        }

        $uncatId = $this->wooUncategorizedCategoryId();
        if ($uncatId > 0) {
            // Needs fix if ONLY uncategorized is assigned
            $unique = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $unique[$id] = true;
                }
            }
            return count($unique) === 0 || (count($unique) === 1 && isset($unique[$uncatId]));
        }

        // If we can't resolve uncategorized id, be conservative: don't force update.
        return false;
    }

    /**
     * Get the current Woo product type (simple|variable|grouped|external...).
     * Best-effort; returns null on failure.
     */
    private function wooProductType(int $wooProductId): ?string
    {
        if ($wooProductId <= 0) {
            return null;
        }

        try {
            $res = $this->client->getNoRetry('products/'.$wooProductId, [
                '_fields' => 'id,type',
                'context' => 'edit',
                'status' => 'any',
            ], 12, 5);
            if (!$res->successful()) {
                // Some stores block context=edit on GET (security plugins). Fallback to default context.
                $res = $this->client->getNoRetry('products/'.$wooProductId, [
                    '_fields' => 'id,type',
                    'status' => 'any',
                ], 12, 5);
            }
            if (!$res->successful()) {
                return null;
            }
            $body = $res->json();
            if (!is_array($body)) {
                return null;
            }
            $type = trim((string) ($body['type'] ?? ''));
            return $type !== '' ? $type : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Deletes all variations of a Woo variable product.
     * Returns number of variations deleted (best-effort).
     */
    private function deleteAllWooVariations(int $wooProductId, ?callable $emit = null, ?callable $shouldCancel = null): int
    {
        $deleted = 0;
        if ($wooProductId <= 0) {
            return 0;
        }

        $ids = [];
        $page = 1;
        $per = 100;
        $pageCap = (int) env('WOO_DELETE_VARIATIONS_PAGE_CAP', 50);
        $pageCap = max(1, min(500, $pageCap));

        try {
            while ($page <= $pageCap) {
                if ($shouldCancel) {
                    $shouldCancel();
                }

                if ($emit) {
                    $emit([
                        'stage' => 'variations_list',
                        'variations_page' => $page,
                        'last_endpoint' => 'GET /products/'.$wooProductId.'/variations?page='.$page,
                    ]);
                }

                $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                    'page' => $page,
                    'per_page' => $per,
                    'context' => 'edit',
                ], 20, 5);
                if (!$res->successful()) {
                    // Fallback: some stores block context=edit on GET.
                    $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                        'page' => $page,
                        'per_page' => $per,
                        '_fields' => 'id,sku,attributes,meta_data',
                    ], 20, 5);
                }

                if (!$res->successful()) {
                    break;
                }

                $list = $res->json();
                if (!is_array($list) || empty($list)) {
                    break;
                }

                foreach ($list as $v) {
                    if (!is_array($v)) continue;
                    $vid = (int) ($v['id'] ?? 0);
                    if ($vid > 0) {
                        $ids[] = $vid;
                    }
                }

                if (count($list) < $per) {
                    break;
                }
                $page++;
            }
        } catch (\Throwable $e) {
            // ignore, fallback below if any ids were collected
        }

        if (empty($ids)) {
            return 0;
        }

        // Prefer batch endpoint; fall back to individual DELETE if batch isn't available.
        $chunks = array_chunk($ids, 50);
        foreach ($chunks as $chunk) {
            if ($shouldCancel) {
                $shouldCancel();
            }

            $batchOk = false;
            try {
                if ($emit) {
                    $emit([
                        'stage' => 'variations_delete_batch',
                        'batch_size' => count($chunk),
                        'last_endpoint' => 'POST /products/'.$wooProductId.'/variations/batch',
                    ]);
                }

                $res = $this->client->postNoRetry('products/'.$wooProductId.'/variations/batch', [
                    'delete' => array_values($chunk),
                ], 20, 5);

                if ($res->successful()) {
                    $deleted += count($chunk);
                    $batchOk = true;
                }
            } catch (\Throwable $e) {
                $batchOk = false;
            }

            if ($batchOk) {
                continue;
            }

            foreach ($chunk as $vid) {
                if ($shouldCancel) {
                    $shouldCancel();
                }

                try {
                    if ($emit) {
                        $emit([
                            'stage' => 'variations_delete_one',
                            'variation_id' => (int) $vid,
                            'last_endpoint' => 'DELETE /products/'.$wooProductId.'/variations/'.$vid.'?force=true',
                        ]);
                    }

                    $res = $this->client->deleteNoRetry('products/'.$wooProductId.'/variations/'.$vid, [
                        'force' => 'true',
                    ], 20, 5);

                    if ($res->successful()) {
                        $deleted++;
                    }
                } catch (\Throwable $e) {
                    // ignore per-variation errors
                }
            }
        }

        return $deleted;
    }

    /**
     * List Woo variations for a variable product (best-effort).
     * Returns array of: [id:int, sku:string, option:?string, external_variant_id:?string]
     */
    private function listWooVariations(int $wooProductId, ?callable $emit = null, ?callable $shouldCancel = null): array
    {
        if ($wooProductId <= 0) {
            return [];
        }

        $out = [];
        $page = 1;
        $per = 100;
        $cap = (int) env('WOO_VARIATIONS_LIST_PAGE_CAP', 100);
        $cap = max(1, min(500, $cap));

        while ($page <= $cap) {
            if ($shouldCancel) {
                $shouldCancel();
            }

            if ($emit) {
                $emit([
                    'stage' => 'variations_list',
                    'variations_page' => $page,
                    'last_endpoint' => 'GET /products/'.$wooProductId.'/variations?page='.$page,
                ]);
            }

            $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                'page' => $page,
                'per_page' => $per,
                'context' => 'edit',
                '_fields' => 'id,sku,attributes,meta_data',
            ], 20, 5);

            if (!$res->successful()) {
                // Fallback: some stores block context=edit on GET.
                $res = $this->client->getNoRetry('products/'.$wooProductId.'/variations', [
                    'page' => $page,
                    'per_page' => $per,
                    '_fields' => 'id,sku,attributes,meta_data',
                ], 20, 5);
            }

            if (!$res->successful()) {
                break;
            }

            $list = $res->json();
            if (!is_array($list) || empty($list)) {
                break;
            }

            foreach ($list as $v) {
                if (!is_array($v)) continue;
                $vid = (int) ($v['id'] ?? 0);
                if ($vid <= 0) continue;

                $sku = trim((string) ($v['sku'] ?? ''));
                $option = null;
                $attrs = $v['attributes'] ?? [];
                if (is_array($attrs)) {
                    foreach ($attrs as $a) {
                        if (!is_array($a)) continue;
                        $opt = trim((string) ($a['option'] ?? ''));
                        if ($opt !== '') {
                            $option = $opt;
                            break;
                        }
                    }
                }

                $external = null;
                $meta = $v['meta_data'] ?? [];
                if (is_array($meta)) {
                    foreach ($meta as $m) {
                        if (!is_array($m)) continue;
                        if (($m['key'] ?? null) === self::WOO_META_EXTERNAL_VARIANT_ID) {
                            $val = (string) ($m['value'] ?? '');
                            if ($val !== '') {
                                $external = $val;
                                break;
                            }
                        }
                    }
                }

                $out[] = [
                    'id' => $vid,
                    'sku' => $sku,
                    'option' => $option,
                    'external_variant_id' => $external,
                ];
            }

            if (count($list) < $per) {
                break;
            }
            $page++;
        }

        return $out;
    }

    /**
     * Fix Woo products that ended up "Uncategorized" because categories were not synced/mapped.
     * Updates Woo product categories based on local product->category woocommerce_id mapping.
     */
    public function fixWooUncategorizedProducts(?callable $progress = null): array
    {
        $fixed = 0;
        $skipped = 0;
        $skippedNoWooId = 0;
        $skippedNoCategoryMapping = 0;
        $skippedNoUncategorized = 0;
        $errors = 0;
        $processed = 0;
        $samples = [];
        $uncatId = $this->wooUncategorizedCategoryId();

        Product::whereNull('deleted_at')
            ->whereNotNull('woocommerce_id')
            ->orderBy('id')
            ->chunk(100, function ($products) use (
                &$fixed,
                &$skipped,
                &$skippedNoWooId,
                &$skippedNoCategoryMapping,
                &$skippedNoUncategorized,
                &$errors,
                &$processed,
                &$samples,
                $uncatId,
                $progress
            ) {
                foreach ($products as $product) {
                    $processed++;

                    try {
                        $wooId = (int) ($product->woocommerce_id ?? 0);
                        if ($wooId <= 0) {
                            $skipped++;
                            $skippedNoWooId++;
                            if (count($samples) < 20) {
                                $samples[] = ['product_id' => $product->id ?? null, 'woocommerce_id' => $wooId, 'reason' => 'missing_woocommerce_id'];
                            }
                            continue;
                        }

                        $cat = null;
                        try {
                            $cat = $product->category;
                        } catch (\Throwable $e) {
                            $cat = null;
                        }

                        $wooCatId = $cat && !empty($cat->woocommerce_id) ? (int) $cat->woocommerce_id : 0;
                        if ($wooCatId <= 0) {
                            $skipped++;
                            $skippedNoCategoryMapping++;
                            if (count($samples) < 20) {
                                $samples[] = ['product_id' => $product->id ?? null, 'woocommerce_id' => $wooId, 'reason' => 'missing_category_mapping'];
                            }
                            continue;
                        }

                        // If the Woo product has Uncategorized, replace it with the mapped Stocky category.
                        $existingIds = $this->wooProductCategoryIds($wooId);
                        $hasUncategorized = in_array((int) $uncatId, $existingIds, true);
                        if (!$hasUncategorized) {
                            $skipped++;
                            $skippedNoUncategorized++;
                            if (count($samples) < 20) {
                                $samples[] = ['product_id' => $product->id ?? null, 'woocommerce_id' => $wooId, 'reason' => 'no_uncategorized'];
                            }
                            continue;
                        }

                        // Keep existing categories (except Uncategorized), ensure mapped category is present.
                        $newIds = array_values(array_unique(array_filter($existingIds, function ($id) use ($uncatId) {
                            return (int) $id > 0 && (int) $id !== (int) $uncatId;
                        })));
                        if (!in_array($wooCatId, $newIds, true)) {
                            $newIds[] = $wooCatId;
                        }
                        $payloadCats = array_map(fn ($id) => ['id' => (int) $id], $newIds);

                        $res = $this->client->putNoRetry('products/'.$wooId, [
                            'categories' => $payloadCats,
                        ], 20, 5);

                        if (!$res->successful()) {
                            $errors++;
                            $this->log('products.fix_categories', 'error', 'Woo request failed', [
                                'product_id' => $product->id,
                                'woocommerce_id' => $wooId,
                                'status' => $res->status(),
                                'body' => $res->body(),
                            ]);
                            continue;
                        }

                        $fixed++;
                        if ($progress) {
                            $progress(['stage' => 'fixed', 'processed' => $processed, 'fixed' => $fixed, 'errors' => $errors, 'skipped' => $skipped]);
                        }
                    } catch (\Throwable $e) {
                        $errors++;
                        $this->log('products.fix_categories', 'error', $e->getMessage(), ['product_id' => $product->id ?? null]);
                    }
                }
            });

        return [
            'ok' => true,
            'fixed' => $fixed,
            'skipped' => $skipped,
            'errors' => $errors,
            'processed' => $processed,
            'skipped_breakdown' => [
                'missing_woocommerce_id' => $skippedNoWooId,
                'missing_category_mapping' => $skippedNoCategoryMapping,
                'no_uncategorized' => $skippedNoUncategorized,
            ],
            'samples' => $samples,
        ];
    }

    /**
     * Strict validation: candidate exists AND matches expected SKU OR matches our internal meta mapping.
     * We always fetch with context=edit so meta_data is available.
     */
    private function validateWooProductIdStrict(int $wooId, ?string $expectedSku, int $localProductId): bool
    {
        if ($wooId <= 0) {
            return false;
        }

        $expectedSku = trim((string) ($expectedSku ?? ''));
        $res = $this->client->getNoRetry('products/'.$wooId, ['status' => 'any', 'context' => 'edit'], 10, 5);
        if (!$res->successful()) {
            // Fallback for stores that block context=edit on GET.
            $res = $this->client->getNoRetry('products/'.$wooId, ['status' => 'any'], 10, 5);
        }

        if (!$res->successful()) {
            return false;
        }

        $data = $res->json();
        if (!is_array($data)) {
            return false;
        }

        // Safety: never treat a Woo "variation" id as the product mapping.
        // If we accidentally store a variation id in products.woocommerce_id, title updates will appear to "not work"
        // because Woo displays the parent product name, not the variation.
        $remoteType = (string) ($data['type'] ?? '');
        if ($remoteType === 'variation') {
            return false;
        }

        $remoteSku = trim((string) ($data['sku'] ?? ''));
        $skuOk = ($expectedSku !== '' && $remoteSku !== '' && strcasecmp($remoteSku, $expectedSku) === 0);

        $meta1 = $this->wooMetaValue($data, self::WOO_META_EXTERNAL_PRODUCT_ID);
        $meta2 = $this->wooMetaValue($data, self::WOO_META_STOCKY_PRODUCT_ID);
        $metaOk = ($meta1 !== null && $meta1 === (string) $localProductId)
            || ($meta2 !== null && $meta2 === (string) $localProductId);

        // If meta is unavailable (fallback context), rely on SKU match.
        return $skuOk || $metaOk;
    }

    /**
     * Debug helper: fetch minimal identity for a Woo product id.
     */
    private function wooIdentityForLog(int $wooId): array
    {
        try {
            $res = $this->client->getNoRetry('products/'.$wooId, ['status' => 'any', 'context' => 'edit'], 10, 5);
            $status = $res->status();
            $data = $res->json();

            if (!$res->successful() || !is_array($data)) {
                return ['ok' => false, 'status' => $status, 'body' => $res->body()];
            }

            return [
                'ok' => true,
                'status' => $status,
                'type' => (string) ($data['type'] ?? ''),
                'sku'  => (string) ($data['sku'] ?? ''),
                'external_product_id' => $this->wooMetaValue($data, self::WOO_META_EXTERNAL_PRODUCT_ID),
                'stocky_product_id'   => $this->wooMetaValue($data, self::WOO_META_STOCKY_PRODUCT_ID),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => null, 'body' => $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------------
    // Remote index (IMPORTANT: avoids per-product /products?sku=... slow/hang)
    // ---------------------------------------------------------------------
    /**
     * Build remote maps:
     * - bySku: lowercase(sku) => woo_product_id
     * - byExternalId: (string)local_product_id => woo_product_id (from meta)
     *
     * This is faster + avoids the "GET /products?sku=Bow Ties" meta query path.
     */
    private function buildRemoteIndex(?callable $progress = null): array
    {
        $remoteBySku = [];
        $remoteByExternalId = [];

        try {
            $page = 1;
            $per  = 100;

            while (true) {
                if ($progress) {
                    $progress(['stage' => 'index_remote', 'remote_page' => $page]);
                }

                $res = $this->client->getNoRetry('products', [
                    'page'     => $page,
                    'per_page' => $per,
                    'status'   => 'any',
                    'context'  => 'edit',
                    '_fields'  => 'id,type,sku,meta_data',
                ], 20, 5);
                $hasMeta = true;
                if (!$res->successful()) {
                    // Fallback: remove context=edit (some stores block it).
                    $res2 = $this->client->getNoRetry('products', [
                        'page'     => $page,
                        'per_page' => $per,
                        'status'   => 'any',
                        '_fields'  => 'id,type,sku',
                    ], 20, 5);
                    if ($res2->successful()) {
                        $res = $res2;
                        $hasMeta = false;
                    }
                }

                if (!$res->successful()) {
                    $this->log('products.push', 'warning', 'Failed building remote index', [
                        'status' => $res->status(),
                        'body'   => $res->body(),
                        'page'   => $page,
                    ]);
                    break;
                }

                $items = $res->json();
                if (empty($items) || !is_array($items)) {
                    break;
                }

                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $rid = (int) ($it['id'] ?? 0);
                    if ($rid <= 0) {
                        continue;
                    }

                    // Never index "variation" as product
                    $type = (string) ($it['type'] ?? '');
                    if ($type === 'variation') {
                        continue;
                    }

                    $sku = trim((string) ($it['sku'] ?? ''));
                    if ($sku !== '') {
                        $key = mb_strtolower($sku);
                        // Keep first occurrence; duplicates -> ambiguous, but we handle later via strict validation.
                        if (!isset($remoteBySku[$key])) {
                            $remoteBySku[$key] = $rid;
                        }
                    }

                    if ($hasMeta) {
                        $external = $this->wooMetaValue($it, self::WOO_META_EXTERNAL_PRODUCT_ID);
                        if ($external !== null && !isset($remoteByExternalId[$external])) {
                            $remoteByExternalId[$external] = $rid;
                        }

                        $stocky = $this->wooMetaValue($it, self::WOO_META_STOCKY_PRODUCT_ID);
                        if ($stocky !== null && !isset($remoteByExternalId[$stocky])) {
                            $remoteByExternalId[$stocky] = $rid;
                        }
                    }
                }

                if (count($items) < $per) {
                    break;
                }

                // Hard cap to avoid infinite loops (configurable for large stores)
                $cap = (int) env('WOO_REMOTE_INDEX_PAGE_CAP', 200);
                if ($cap > 0 && $page >= $cap) {
                    $this->log('products.push', 'warning', 'Remote index pagination capped', [
                        'page' => $page,
                        'cap' => $cap,
                        'note' => 'Increase WOO_REMOTE_INDEX_PAGE_CAP if your store has > '.($cap * $per).' products',
                    ]);
                    break;
                }

                $page++;
            }
        } catch (\Throwable $e) {
            $this->log('products.push', 'warning', 'Remote index failed with exception', ['error' => $e->getMessage()]);
        }

        return [$remoteBySku, $remoteByExternalId];
    }

    /**
     * Resolve Woo ID for a local product using ONLY strong sources:
     * 1) Remote meta mapping (external_product_id / _stocky_product_id) from cached index
     * 2) Remote SKU mapping from cached index
     * 3) Fallback to GET /products?sku=... (short timeout) ONLY if index has no answer
     *
     * Returns: >0 woo id, 0 not found, -1 ambiguous (should be treated as error)
     */
    private function resolveWooIdStrict(Product $product, array $remoteBySku, array $remoteByExternalId, ?callable $emit = null): int
    {
        $localId = (int) $product->id;
        $sku = trim((string) ($product->code ?? ''));

        // 1) meta mapping (best, no SKU constraints)
        $metaCandidate = $remoteByExternalId[(string) $localId] ?? null;
        if ($metaCandidate) {
            $cid = (int) $metaCandidate;
            if ($this->validateWooProductIdStrict($cid, $sku !== '' ? $sku : null, $localId)) {
                return $cid;
            }
        }

        // 2) cached SKU mapping (fast path; avoids /products?sku=... completely)
        if ($sku !== '') {
            $skuKey = mb_strtolower($sku);
            $skuCandidate = $remoteBySku[$skuKey] ?? null;
            if ($skuCandidate) {
                $cid = (int) $skuCandidate;
                if ($this->validateWooProductIdStrict($cid, $sku, $localId)) {
                    return $cid;
                }
                // If cached index points to wrong item, DO NOT fail immediately.
                // This can happen when:
                // - remote index was built without meta_data (context=edit blocked)
                // - Woo has duplicate/dirty SKU history
                // We fallback to direct SKU lookup which returns the full match set.
                if ($emit) {
                    $emit([
                        'stage' => 'sku_candidate_invalid',
                        'woocommerce_id' => $cid,
                    ]);
                }
            }
        }

        // 3) fallback to Woo SKU filter (short timeout) when index has no reliable mapping.
        if ($sku === '') {
            return 0;
        }

        if ($emit) {
            $emit([
                'stage' => 'sku_lookup',
                'last_endpoint' => 'GET /products?sku='.$sku,
                'substep' => 'http_start',
                'substep_at' => now()->toDateTimeString(),
                'last_http_started_at' => now()->toDateTimeString(),
                'worker_heartbeat_at' => now()->toDateTimeString(),
            ]);
        }

        $t0 = microtime(true);
        try {
            $res = $this->client->getNoRetry('products', [
                'sku' => $sku,
                'status' => 'any',
                '_fields' => 'id,type,sku,meta_data',
                'context' => 'edit',
            ], 10, 5);
            if (!$res->successful()) {
                // Fallback: some stores block context=edit on GET.
                $res = $this->client->getNoRetry('products', [
                    'sku' => $sku,
                    'status' => 'any',
                    '_fields' => 'id,type,sku',
                ], 10, 5);
            }

            if ($emit) {
                $emit([
                    'substep' => 'http_end',
                    'substep_at' => now()->toDateTimeString(),
                    'last_http_duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                    'status' => $res->status(),
                    'worker_heartbeat_at' => now()->toDateTimeString(),
                ]);
            }

            if (!$res->successful()) {
                return 0;
            }

            $list = $res->json();
            if (!is_array($list) || count($list) === 0) {
                // Woo can keep SKUs reserved in lookup table even when product is trashed.
                // Try to resolve in trash before declaring "not found".
                try {
                    if ($emit) {
                        $emit([
                            'stage' => 'sku_lookup_trash',
                            'last_endpoint' => 'GET /products?sku='.$sku.'&status=trash',
                            'substep' => 'http_start',
                            'substep_at' => now()->toDateTimeString(),
                            'last_http_started_at' => now()->toDateTimeString(),
                            'worker_heartbeat_at' => now()->toDateTimeString(),
                        ]);
                    }

                    $t1 = microtime(true);
                    $trashRes = $this->client->getNoRetry('products', [
                        'sku' => $sku,
                        'status' => 'trash',
                        '_fields' => 'id,type,sku,meta_data,parent_id',
                        'context' => 'edit',
                    ], 10, 5);
                    if (!$trashRes->successful()) {
                        $trashRes = $this->client->getNoRetry('products', [
                            'sku' => $sku,
                            'status' => 'trash',
                            '_fields' => 'id,type,sku,parent_id',
                        ], 10, 5);
                    }

                    if ($emit) {
                        $emit([
                            'substep' => 'http_end',
                            'substep_at' => now()->toDateTimeString(),
                            'last_http_duration_ms' => (int) round((microtime(true) - $t1) * 1000),
                            'status' => $trashRes->status(),
                            'worker_heartbeat_at' => now()->toDateTimeString(),
                        ]);
                    }

                    if ($trashRes->successful()) {
                        $trashList = $trashRes->json();
                        if (is_array($trashList) && count($trashList) > 0) {
                            $matches = [];
                            foreach ($trashList as $it) {
                                if (!is_array($it)) {
                                    continue;
                                }
                                if ((string) ($it['type'] ?? '') === 'variation') {
                                    // Link parent product id
                                    $pid = (int) ($it['parent_id'] ?? 0);
                                    if ($pid > 0) {
                                        $matches[$pid] = true;
                                    }
                                    continue;
                                }
                                $remoteSku = trim((string) ($it['sku'] ?? ''));
                                if ($remoteSku !== '' && strcasecmp($remoteSku, $sku) === 0) {
                                    $id = (int) ($it['id'] ?? 0);
                                    if ($id > 0) {
                                        $matches[$id] = true;
                                    }
                                }
                            }
                            if (count($matches) === 1) {
                                $wooId = (int) array_key_first($matches);
                                return $this->validateWooProductIdStrict($wooId, $sku, $localId) ? $wooId : -1;
                            }
                            return count($matches) === 0 ? 0 : -1;
                        }
                    }
                } catch (\Throwable $e) {
                }

                return 0;
            }

            $matches = [];
            foreach ($list as $it) {
                if (!is_array($it)) {
                    continue;
                }
                if ((string) ($it['type'] ?? '') === 'variation') {
                    continue;
                }
                $remoteSku = trim((string) ($it['sku'] ?? ''));
                if ($remoteSku !== '' && strcasecmp($remoteSku, $sku) === 0) {
                    $id = (int) ($it['id'] ?? 0);
                    if ($id > 0) {
                        $matches[$id] = true;
                    }
                }
            }

            if (count($matches) !== 1) {
                return count($matches) === 0 ? 0 : -1;
            }

            $wooId = (int) array_key_first($matches);

            // Final strict validation gate
            return $this->validateWooProductIdStrict($wooId, $sku, $localId) ? $wooId : -1;
        } catch (\Throwable $e) {
            if ($emit) {
                $emit([
                    'substep' => 'http_end',
                    'substep_at' => now()->toDateTimeString(),
                    'last_http_duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                    'last_http_error_type' => 'exception',
                    'last_http_error_message' => $e->getMessage(),
                    'worker_heartbeat_at' => now()->toDateTimeString(),
                ]);
            }
            return 0;
        }
    }

    public function syncProducts(?callable $progress = null): array
    {
        return $this->productPull()->syncProducts($progress);
    }

    public function pullProducts(
        bool $onlyUnsynced = false,
        ?callable $progress = null,
        ?callable $shouldCancel = null,
        ?int $maxProducts = null,
        int $startPage = 1,
        int $startIndex = 0
    ): array
    {
        return $this->productPull()->pullProducts($onlyUnsynced, $progress, $shouldCancel, $maxProducts, $startPage, $startIndex);
    }

    // ---------------------------------------------------------------------
    // Push products (POS -> Woo)
    // ---------------------------------------------------------------------
    public function pushProducts(
        bool $onlyUnsynced = false,
        ?callable $progress = null,
        ?callable $shouldCancel = null,
        ?int $startAfterId = null,
        ?int $maxProducts = null,
        array $initial = []
    ): array
    {
        ini_set('max_execution_time', 2000);
        ini_set('memory_limit', '512M');

        $created = (int) ($initial['created'] ?? 0);
        $updated = (int) ($initial['updated'] ?? 0);
        $errors  = (int) ($initial['errors'] ?? 0);
        $processed = (int) ($initial['processed'] ?? 0);
        $missingSku = (int) ($initial['missing_sku'] ?? 0);
        $maxConsecutiveWooFailures = (int) env('WOO_MAX_CONSECUTIVE_FAILURES', 7);
        $maxConsecutiveWooFailures = max(1, min(100, $maxConsecutiveWooFailures));
        $consecutiveWooFailures = 0;

        // Build remote index ONCE (prevents per-product sku query hang)
        if ($shouldCancel) {
            $shouldCancel();
        }
        [$remoteBySku, $remoteByExternalId] = $this->buildRemoteIndex($progress);

        $query = Product::whereNull('deleted_at');
        if ($onlyUnsynced) {
            $query->whereNull('woocommerce_id');
        }
        if (is_int($startAfterId) && $startAfterId > 0) {
            $query->where('id', '>', $startAfterId);
        }

        $processedThisRun = 0;
        $maxProducts = is_int($maxProducts) && $maxProducts > 0 ? $maxProducts : null;

        $query->orderBy('id')->chunk(100, function ($products) use (
            &$created, &$updated, &$errors, &$processed, &$missingSku, $progress,
            &$remoteBySku, &$remoteByExternalId, $shouldCancel,
            &$maxConsecutiveWooFailures, &$consecutiveWooFailures,
            &$processedThisRun, $maxProducts
        ) {
            foreach ($products as $product) {
                if ($maxProducts !== null && $processedThisRun >= $maxProducts) {
                    // Stop chunking early (job-level batching / shared hosting safety).
                    return false;
                }
                if ($shouldCancel) {
                    $shouldCancel();
                }
                // Count as processed as soon as we start this product.
                // This prevents the UI being stuck at 0% while the first product is doing slow work (media/variants).
                $processedThisRun++;
                $processed++;
                $emit = function (array $extra = []) use (
                    $progress, &$created, &$updated, &$errors, &$processed, &$missingSku, $product
                ) {
                    if (!$progress) {
                        return;
                    }
                    $progress(array_merge([
                        'processed' => $processed,
                        'created'   => $created,
                        'updated'   => $updated,
                        'errors'    => $errors,
                        'missing_sku' => $missingSku,
                        'current_product_id' => (int) $product->id,
                        'current_sku' => (string) ($product->code ?? ''),
                        'worker_heartbeat_at' => now()->toDateTimeString(),
                    ], $extra));
                };

                $emit([
                    'stage' => 'start',
                    'substep' => null,
                    'substep_at' => null,
                    'last_endpoint' => null,
                    'last_http_started_at' => null,
                    'last_http_duration_ms' => null,
                    'last_http_error_type' => null,
                    'last_http_error_message' => null,
                ]);

                try {
                    if ($shouldCancel) {
                        $shouldCancel();
                    }
                    $sku = trim((string) ($product->code ?? ''));

                    if ($sku === '') {
                        $missingSku++;
                        try {
                            $product->woocommerce_missing_sku = 1;
                            $product->save();
                        } catch (\Throwable $e) {
                        }

                        $emit([
                            'stage' => 'missing_sku',
                            'missing_sku_reason' => 'empty',
                        ]);

                        $this->log('products.push', 'warning', 'Skipping product sync: missing local SKU', [
                            'product_id' => $product->id,
                            'code' => (string) ($product->code ?? ''),
                            'name' => (string) ($product->name ?? ''),
                        ]);

                        continue;
                    }

                    // Clear missing SKU marker if it was set before
                    try {
                        if (!empty($product->woocommerce_missing_sku)) {
                            $product->woocommerce_missing_sku = 0;
                            $product->save();
                        }
                    } catch (\Throwable $e) {
                    }

                    // ---- STRICT resolve (prefer cached index; fallback to /products?sku only if needed) ----
                    $emit(['stage' => 'sku_lookup']);

                    // IMPORTANT for already-synced products:
                    // Prefer the locally stored mapping if it still strictly validates.
                    // This avoids missing updates when the remote index is incomplete (page cap),
                    // or when SKU resolution is slow/ambiguous.
                    $resolvedWooId = 0;
                    try {
                        $existingLocalWooId = (int) ($product->woocommerce_id ?? 0);
                        if ($existingLocalWooId > 0) {
                            $emit(['stage' => 'validate_existing_mapping', 'woocommerce_id' => $existingLocalWooId]);
                            if ($this->validateWooProductIdStrict($existingLocalWooId, $sku !== '' ? $sku : null, (int) $product->id)) {
                                $resolvedWooId = $existingLocalWooId;
                                // Update caches for faster next lookups
                                $remoteBySku[mb_strtolower($sku)] = (int) $existingLocalWooId;
                                $remoteByExternalId[(string) $product->id] = (int) $existingLocalWooId;
                            }
                        }
                    } catch (\Throwable $e) {
                        $resolvedWooId = 0;
                    }

                    if ($resolvedWooId <= 0) {
                        $resolvedWooId = $this->resolveWooIdStrict($product, $remoteBySku, $remoteByExternalId, $emit);
                    }

                    if ($resolvedWooId === -1) {
                        $errors++;
                        $emit([
                            'stage' => 'ambiguous_match',
                            'match' => 'sku_or_meta',
                            'last_http_error_type' => 'ambiguous',
                            'last_http_error_message' => 'Ambiguous Woo match (SKU/meta could not be validated uniquely) for SKU '.$sku,
                        ]);
                        $this->log('products.push', 'error', 'Ambiguous Woo match (cached mapping failed strict validation)', [
                            'reason' => 'ambiguous_match',
                            'product_id' => $product->id,
                            'sku' => $sku,
                        ]);
                        continue;
                    }

                    if ($resolvedWooId > 0) {
                        // Ensure local mapping is aligned
                        if ((int) $product->woocommerce_id !== (int) $resolvedWooId) {
                            $product->woocommerce_id = (int) $resolvedWooId;
                            $product->save();
                        }

                        // Update caches
                        $remoteBySku[mb_strtolower($sku)] = (int) $resolvedWooId;
                        $remoteByExternalId[(string) $product->id] = (int) $resolvedWooId;

                        $emit(['stage' => 'sku_found', 'woocommerce_id' => (int) $resolvedWooId]);
                    } else {
                        // Not found remotely (or fallback failed) => we will create
                        if (!empty($product->woocommerce_id)) {
                            $product->woocommerce_id = null;
                            $product->save();
                        }
                        $emit(['stage' => 'sku_not_found']);
                    }

                    // ---- Categories payload (only if already mapped) ----
                    $categoriesPayload = [];
                    try {
                        $cat = $product->category;
                        if ($cat && !empty($cat->woocommerce_id)) {
                            $categoriesPayload[] = ['id' => (int) $cat->woocommerce_id];
                        } elseif ($cat) {
                            $this->log('products.push', 'warning', 'Missing Woo category mapping', [
                                'product_id' => $product->id,
                                'category_id' => $cat->id ?? null,
                                'category_name' => $cat->name ?? null,
                            ]);
                        }
                    } catch (\Throwable $e) {
                        $this->log('products.push', 'warning', 'Category resolution failed', ['product_id' => $product->id]);
                    }

                    // ---- Tags payload (brands synced as WooCommerce product tags) ----
                    $tagsPayload = [];
                    try {
                        $brand = $product->brand;
                        if ($brand && !empty($brand->woocommerce_id)) {
                            $tagsPayload[] = ['id' => (int) $brand->woocommerce_id];
                        } elseif ($brand) {
                            $this->log('products.push', 'warning', 'Missing Woo brand mapping', [
                                'product_id' => $product->id,
                                'brand_id' => $brand->id ?? null,
                                'brand_name' => $brand->name ?? null,
                            ]);
                        }
                    } catch (\Throwable $e) {
                        $this->log('products.push', 'warning', 'Brand resolution failed', ['product_id' => $product->id]);
                    }

                    $isVariant = (int) ($product->is_variant ?? 0) === 1;

                    // ---- Base payload ----
                    $payload = [
                        'name'   => (string) ($product->name ?? ''),
                        'type'   => $isVariant ? 'variable' : 'simple',
                        'sku'    => $sku,
                        'status' => 'publish',
                        'meta_data' => [
                            ['key' => self::WOO_META_EXTERNAL_PRODUCT_ID, 'value' => (string) $product->id],
                            ['key' => self::WOO_META_STOCKY_PRODUCT_ID,   'value' => (string) $product->id],
                        ],
                    ];

                    // Barcode (GTIN / UPC / EAN / ISBN) -> Woo native Global Unique ID (WooCommerce 9.2+).
                    // Always send so an emptied local value clears it remotely; ignored by older Woo.
                    $payload['global_unique_id'] = trim((string) ($product->gtin ?? ''));

                    // Weight sync (Stocky -> Woo)
                    // Woo expects string; send empty string to clear.
                    $w = $product->weight;
                    $payload['weight'] = ($w !== null && $w !== '' && is_numeric($w)) ? number_format((float) $w, 2, '.', '') : '';

                    // Dimensions sync (Stocky -> Woo)
                    // Woo expects strings; send empty string to clear.
                    $len = $product->length;
                    $wid = $product->width;
                    $hei = $product->height;
                    $payload['dimensions'] = [
                        'length' => ($len !== null && $len !== '' && is_numeric($len)) ? number_format((float) $len, 2, '.', '') : '',
                        'width' => ($wid !== null && $wid !== '' && is_numeric($wid)) ? number_format((float) $wid, 2, '.', '') : '',
                        'height' => ($hei !== null && $hei !== '' && is_numeric($hei)) ? number_format((float) $hei, 2, '.', '') : '',
                    ];

                    // Description sync (Stocky -> Woo)
                    // Keep Woo `description` and `short_description` identical to Stocky `note`.
                    // Include empty string to allow clearing.
                    $note = (string) ($product->note ?? '');
                    $payload['description'] = $note;
                    $payload['short_description'] = $note;

                    if (!$isVariant) {
                        $payload['regular_price'] = number_format((float) ($product->price ?? 0), 2, '.', '');

                        // Discount sync (Stocky -> Woo via sale_price)
                        // Woo uses `sale_price` (string). Stocky stores discount + discount_method.
                        // Encodings:
                        // - discount_method "1" = percent
                        // - discount_method "2" = fixed
                        $regular = (float) ($product->price ?? 0);
                        $dmRaw = $product->discount_method ?? null;
                        $dm = null; // 'percent' | 'fixed' | null
                        if (is_string($dmRaw)) {
                            $dmRaw = trim(strtolower($dmRaw));
                            if ($dmRaw === '1' || $dmRaw === 'percent') {
                                $dm = 'percent';
                            } elseif ($dmRaw === '2' || $dmRaw === 'fixed') {
                                $dm = 'fixed';
                            }
                        } elseif (is_int($dmRaw) || is_float($dmRaw)) {
                            if ((string) $dmRaw === '1') {
                                $dm = 'percent';
                            } elseif ((string) $dmRaw === '2') {
                                $dm = 'fixed';
                            }
                        }

                        $discVal = (float) ($product->discount ?? 0);
                        $sale = null;
                        if ($regular > 0 && $discVal > 0 && $dm === 'fixed') {
                            $sale = $regular - $discVal;
                        } elseif ($regular > 0 && $discVal > 0 && $dm === 'percent') {
                            $sale = $regular * (1 - ($discVal / 100));
                        }

                        // Clamp and format for Woo; empty string clears sale.
                        if ($sale !== null) {
                            $sale = round(max(0, min($sale, $regular)), 2);
                        }
                        $payload['sale_price'] = ($sale !== null && $sale > 0 && $sale < $regular)
                            ? number_format((float) $sale, 2, '.', '')
                            : '';
                    } else {
                        // Variant attribute options
                        try {
                            $variantNames = ProductVariant::where('product_id', $product->id)
                                ->whereNull('deleted_at')
                                ->pluck('name')
                                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                                ->unique()
                                ->values()
                                ->all();

                            if (!empty($variantNames)) {
                                $payload['attributes'] = [[
                                    'name' => 'Variant',
                                    'visible' => true,
                                    'variation' => true,
                                    'options' => array_values($variantNames),
                                ]];
                            }
                        } catch (\Throwable $e) {
                            $this->log('products.push', 'warning', 'Failed preparing variant attributes', ['product_id' => $product->id]);
                        }
                    }

                    if (!empty($categoriesPayload)) {
                        $payload['categories'] = $categoriesPayload;
                    }
                    if (!empty($tagsPayload)) {
                        $payload['brands'] = $tagsPayload;
                    }

                    // Image (best-effort, don’t block the sync)
                    // Attach on create ALWAYS (if local image exists). On update, attach ONLY if Woo has no images.
                    if (empty($product->woocommerce_id)) {
                        try {
                            if ($shouldCancel) {
                                $shouldCancel();
                            }
                            $emit(['stage' => 'media']);
                            $images = $this->buildWooProductImagesPayload($product, $shouldCancel);
                            if ($images) {
                                $payload['images'] = $images;
                            }
                        } catch (\Throwable $e) {
                        }
                    }

                    // ---- Write to Woo (update if mapped; otherwise create) ----
                    $res = null;
                    $wasUpdate = false;

                    if (!empty($product->woocommerce_id)) {
                        $emit(['stage' => 'woo_update']);

                        // Keep updates minimal to avoid expensive operations
                        $updatePayload = $payload;
                        // Categories can be expensive to update; only apply them if the remote
                        // product is currently uncategorized and we have a mapped category.
                        if (!empty($categoriesPayload)) {
                            $needsFix = $this->wooProductNeedsCategoryFix((int) $product->woocommerce_id);
                            if (!$needsFix) {
                                unset($updatePayload['categories']);
                            }
                        } else {
                            unset($updatePayload['categories']);
                        }

                        // ---- Variant type conversion (already-synced products) ----
                        // WooCommerce does NOT reliably change a product from variable -> simple
                        // if variations still exist. We must delete variations + clear attributes first.
                        try {
                            $desiredType = $isVariant ? 'variable' : 'simple';
                            $remoteType = $this->wooProductType((int) $product->woocommerce_id);

                            if ($remoteType !== null && $remoteType !== $desiredType) {
                                if (!$isVariant && $remoteType === 'variable') {
                                    $emit([
                                        'stage' => 'type_convert',
                                        'from' => $remoteType,
                                        'to' => $desiredType,
                                    ]);

                                    // Delete remote variations then clear local mappings (best-effort).
                                    $deleted = $this->deleteAllWooVariations((int) $product->woocommerce_id, $emit, $shouldCancel);
                                    try {
                                        ProductVariant::where('product_id', $product->id)
                                            ->whereNull('deleted_at')
                                            ->update(['woocommerce_variation_id' => null]);
                                    } catch (\Throwable $e) {
                                    }

                                    // Explicitly clear attributes/default_attributes on the parent.
                                    $updatePayload['attributes'] = [];
                                    $updatePayload['default_attributes'] = [];

                                    $this->log('products.push', 'info', 'Converted Woo product variable -> simple', [
                                        'product_id' => (int) $product->id,
                                        'woocommerce_id' => (int) $product->woocommerce_id,
                                        'deleted_variations' => (int) $deleted,
                                    ]);
                                } elseif ($isVariant) {
                                    $emit([
                                        'stage' => 'type_convert',
                                        'from' => $remoteType,
                                        'to' => $desiredType,
                                    ]);

                                    // When converting simple -> variable, clear any parent price remnants.
                                    $updatePayload['regular_price'] = '';
                                    $updatePayload['sale_price'] = '';

                                    // Ensure we send at least the attribute scaffold.
                                    if (empty($updatePayload['attributes']) || !is_array($updatePayload['attributes'])) {
                                        try {
                                            $variantNames = ProductVariant::where('product_id', $product->id)
                                                ->whereNull('deleted_at')
                                                ->pluck('name')
                                                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                                                ->unique()
                                                ->values()
                                                ->all();

                                            if (!empty($variantNames)) {
                                                $updatePayload['attributes'] = [[
                                                    'name' => 'Variant',
                                                    'visible' => true,
                                                    'variation' => true,
                                                    'options' => array_values($variantNames),
                                                ]];
                                            }
                                        } catch (\Throwable $e) {
                                        }
                                    }

                                    $this->log('products.push', 'info', 'Converted Woo product -> variable', [
                                        'product_id' => (int) $product->id,
                                        'woocommerce_id' => (int) $product->woocommerce_id,
                                        'from' => $remoteType,
                                    ]);
                                }
                            }
                        } catch (\Throwable $e) {
                            // best-effort; do not block product sync
                        }

                        // If the remote product has no image, attach/upload one during update.
                        try {
                            $hasLocalImage = $this->productMainImageSrc($product) !== null;
                            if ($hasLocalImage) {
                                $remoteHasImage = $this->wooProductHasAnyImage((int) $product->woocommerce_id);
                                if ($remoteHasImage === false) {
                                    if ($shouldCancel) {
                                        $shouldCancel();
                                    }
                                    $emit(['stage' => 'media']);
                                    $images = $this->buildWooProductImagesPayload($product, $shouldCancel);
                                    if ($images) {
                                        $updatePayload['images'] = $images;
                                    }
                                }
                            }
                        } catch (\Throwable $e) {
                        }

                        $t0 = microtime(true);
                        try {
                            $emit([
                                'stage' => 'woo_update_request',
                                'substep' => 'http_start',
                                'substep_at' => now()->toDateTimeString(),
                                'last_http_started_at' => now()->toDateTimeString(),
                                'last_endpoint' => 'PUT /products/'.(string) $product->woocommerce_id,
                                'last_payload_bytes' => strlen(json_encode($updatePayload)),
                            ]);

                            $res = $this->client->putNoRetry('products/'.$product->woocommerce_id, $updatePayload, 20, 5);

                            $emit([
                                'substep' => 'http_end',
                                'substep_at' => now()->toDateTimeString(),
                                'last_http_duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                                'status' => $res->status(),
                            ]);
                        } catch (\Throwable $e) {
                            $emit([
                                'substep' => 'http_end',
                                'substep_at' => now()->toDateTimeString(),
                                'last_http_duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                                'last_http_error_type' => 'exception',
                                'last_http_error_message' => $e->getMessage(),
                            ]);
                            $res = null;
                        }

                        // Post-update verification (name is critical UX).
                        // Some Woo setups/plugins can appear to accept the request but not apply `name`.
                        try {
                            if ($res && $res->successful()) {
                                $localName = trim((string) ($product->name ?? ''));
                                $body = $res->json();
                                $remoteName = is_array($body) ? trim((string) ($body['name'] ?? '')) : '';

                                $norm = function (string $s): string {
                                    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                                    $s = preg_replace('/\s+/', ' ', $s);
                                    return trim((string) $s);
                                };

                                if ($localName !== '' && $remoteName !== '' && $norm($localName) !== $norm($remoteName)) {
                                    if ($emit) {
                                        $emit([
                                            'stage' => 'woo_name_verify_mismatch',
                                            'remote_name' => $remoteName,
                                            'local_name' => $localName,
                                        ]);
                                    }

                                    // Retry a minimal patch (best-effort).
                                    $resName = $this->client->putNoRetry('products/'.$product->woocommerce_id, [
                                        'name' => $localName,
                                    ], 20, 5);

                                    if (!$resName->successful()) {
                                        $this->log('products.push', 'warning', 'Woo name update did not apply (retry failed)', [
                                            'product_id' => (int) $product->id,
                                            'woocommerce_id' => (int) $product->woocommerce_id,
                                            'status' => $resName->status(),
                                            'body' => $resName->body(),
                                            'local_name' => $localName,
                                            'remote_name' => $remoteName,
                                        ]);
                                    } else {
                                        $this->log('products.push', 'warning', 'Woo name mismatch detected; applied minimal retry', [
                                            'product_id' => (int) $product->id,
                                            'woocommerce_id' => (int) $product->woocommerce_id,
                                            'local_name' => $localName,
                                            'remote_name' => $remoteName,
                                        ]);
                                    }
                                }
                            }
                        } catch (\Throwable $e) {
                            // Do not block sync on verification failure.
                        }

                        // Remote id invalid / not found -> create fallback
                        if (!$res || $res->status() === 404) {
                            $emit(['stage' => 'woo_create_fallback']);
                            // If we are forced to create, attach media (and upload only if missing).
                            try {
                                if ($shouldCancel) {
                                    $shouldCancel();
                                }
                                $emit(['stage' => 'media']);
                                $images = $this->buildWooProductImagesPayload($product, $shouldCancel);
                                if ($images) {
                                    $payload['images'] = $images;
                                }
                            } catch (\Throwable $e) {
                            }
                            $res = $this->client->postNoRetry('products', $payload, 20, 5);
                            $wasUpdate = false;
                        } else {
                            $wasUpdate = $res->successful();
                        }
                    } else {
                        $emit(['stage' => 'woo_create']);
                        $res = $this->client->postNoRetry('products', $payload, 20, 5);
                        $wasUpdate = false;
                    }

                    if (!$res || !$res->successful()) {
                        // Woo can respond 400 when SKU exists but our lookup/index didn't find it.
                        // In that case:
                        // - First, try to find/link the existing product by SKU and treat as update.
                        // - If Woo still can't return it (often trashed / lookup table bug), create with an alternate SKU
                        //   while keeping our external id mapping in meta_data.
                        $bodyText = $res ? (string) $res->body() : '';
                        $bodyJson = null;
                        try {
                            $bodyJson = $res ? $res->json() : null;
                        } catch (\Throwable $e) {
                            $bodyJson = null;
                        }
                        $errCode = is_array($bodyJson) ? (string) ($bodyJson['code'] ?? '') : '';
                        $errMessage = is_array($bodyJson) ? (string) ($bodyJson['message'] ?? '') : $bodyText;

                        // Be robust: different Woo/hosting setups can change message formatting.
                        $isSkuLookupConflict = $res
                            && $res->status() === 400
                            && (
                                (stripos($bodyText, 'lookup table') !== false)
                                || (stripos($errMessage, 'lookup table') !== false)
                                || ($errCode !== '' && stripos($errCode, 'lookup') !== false)
                                || ($errCode === 'woocommerce_rest_product_not_created' && stripos($errMessage, 'SKU') !== false)
                            );

                        if ($isSkuLookupConflict) {
                            $emit(['stage' => 'sku_conflict_lookup']);
                            try {
                                $existingId = 0;

                                // Attempt 1: direct SKU filter (fast path)
                                $find = $this->client->getNoRetry('products', [
                                    'sku' => $sku,
                                    'status' => 'any',
                                    'per_page' => 100,
                                    '_fields' => 'id,sku,type,parent_id',
                                ], 10, 5);

                                if ($find->successful()) {
                                    $list = $find->json();
                                    if (is_array($list)) {
                                        foreach ($list as $it) {
                                            if (!is_array($it)) {
                                                continue;
                                            }
                                            $rid = (int) ($it['id'] ?? 0);
                                            $rsku = trim((string) ($it['sku'] ?? ''));
                                            $type = (string) ($it['type'] ?? '');
                                            $parentId = (int) ($it['parent_id'] ?? 0);
                                            if ($rid > 0 && $rsku !== '' && strcasecmp($rsku, $sku) === 0) {
                                                // If Woo returns a variation match, link the parent product id (not variation id).
                                                $existingId = ($type === 'variation' && $parentId > 0) ? $parentId : $rid;
                                                break;
                                            }
                                        }
                                    }
                                }

                                // Attempt 1b: direct SKU filter in TRASH (Woo keeps SKU reserved while trashed)
                                if ($existingId <= 0) {
                                    $findTrash = $this->client->getNoRetry('products', [
                                        'sku' => $sku,
                                        'status' => 'trash',
                                        'per_page' => 100,
                                        '_fields' => 'id,sku,type,parent_id',
                                        'context' => 'edit',
                                    ], 10, 5);

                                    if ($findTrash->successful()) {
                                        $listT = $findTrash->json();
                                        if (is_array($listT)) {
                                            foreach ($listT as $it) {
                                                if (!is_array($it)) {
                                                    continue;
                                                }
                                                $rid = (int) ($it['id'] ?? 0);
                                                $rsku = trim((string) ($it['sku'] ?? ''));
                                                $type = (string) ($it['type'] ?? '');
                                                $parentId = (int) ($it['parent_id'] ?? 0);
                                                if ($rid > 0 && $rsku !== '' && strcasecmp($rsku, $sku) === 0) {
                                                    $existingId = ($type === 'variation' && $parentId > 0) ? $parentId : $rid;
                                                    break;
                                                }
                                            }
                                        }
                                    }
                                }

                                // Attempt 2: search by text then filter by SKU
                                if ($existingId <= 0) {
                                    $page2 = 1;
                                    $per2 = 100;
                                    $cap2 = (int) env('WOO_SKU_SEARCH_PAGE_CAP', 5);
                                    $cap2 = max(1, min(50, $cap2));

                                    while ($existingId <= 0 && $page2 <= $cap2) {
                                        $find2 = $this->client->getNoRetry('products', [
                                            'search' => $sku,
                                            'status' => 'any',
                                            'per_page' => $per2,
                                            'page' => $page2,
                                            '_fields' => 'id,sku,type,parent_id',
                                        ], 10, 5);

                                        if (!$find2->successful()) {
                                            break;
                                        }

                                        $list2 = $find2->json();
                                        if (!is_array($list2) || count($list2) === 0) {
                                            break;
                                        }

                                        foreach ($list2 as $it) {
                                            if (!is_array($it)) {
                                                continue;
                                            }
                                            $rid = (int) ($it['id'] ?? 0);
                                            $rsku = trim((string) ($it['sku'] ?? ''));
                                            $type = (string) ($it['type'] ?? '');
                                            $parentId = (int) ($it['parent_id'] ?? 0);
                                            if ($rid > 0 && $rsku !== '' && strcasecmp($rsku, $sku) === 0) {
                                                $existingId = ($type === 'variation' && $parentId > 0) ? $parentId : $rid;
                                                break;
                                            }
                                        }

                                        if (count($list2) < $per2) {
                                            break;
                                        }
                                        $page2++;
                                    }
                                }

                                // Attempt 2b: search in TRASH as well
                                if ($existingId <= 0) {
                                    $page3 = 1;
                                    $per3 = 100;
                                    $cap3 = (int) env('WOO_SKU_SEARCH_PAGE_CAP', 5);
                                    $cap3 = max(1, min(50, $cap3));

                                    while ($existingId <= 0 && $page3 <= $cap3) {
                                        $find3 = $this->client->getNoRetry('products', [
                                            'search' => $sku,
                                            'status' => 'trash',
                                            'per_page' => $per3,
                                            'page' => $page3,
                                            '_fields' => 'id,sku,type,parent_id',
                                            'context' => 'edit',
                                        ], 10, 5);

                                        if (!$find3->successful()) {
                                            break;
                                        }

                                        $list3 = $find3->json();
                                        if (!is_array($list3) || count($list3) === 0) {
                                            break;
                                        }

                                        foreach ($list3 as $it) {
                                            if (!is_array($it)) {
                                                continue;
                                            }
                                            $rid = (int) ($it['id'] ?? 0);
                                            $rsku = trim((string) ($it['sku'] ?? ''));
                                            $type = (string) ($it['type'] ?? '');
                                            $parentId = (int) ($it['parent_id'] ?? 0);
                                            if ($rid > 0 && $rsku !== '' && strcasecmp($rsku, $sku) === 0) {
                                                $existingId = ($type === 'variation' && $parentId > 0) ? $parentId : $rid;
                                                break;
                                            }
                                        }

                                        if (count($list3) < $per3) {
                                            break;
                                        }
                                        $page3++;
                                    }
                                }

                                // If found, link it and (best-effort) update it
                                if ($existingId > 0) {
                                    $product->woocommerce_id = $existingId;
                                    $product->save();

                                    $remoteBySku[mb_strtolower($sku)] = $existingId;
                                    $remoteByExternalId[(string) $product->id] = $existingId;

                                    $emit(['stage' => 'sku_conflict_linked', 'woocommerce_id' => $existingId]);

                                    $updatePayload = $payload;
                                    unset($updatePayload['images']);
                                    unset($updatePayload['categories']);
                                    try {
                                        $res2 = $this->client->putNoRetry('products/'.$existingId, $updatePayload, 20, 5);
                                        if ($res2->successful()) {
                                            $updated++;
                                            continue;
                                        }
                                    } catch (\Throwable $e) {
                                    }

                                    // Even if update fails, we linked the mapping; don't block the whole sync on this SKU conflict.
                                    $updated++;
                                    continue;
                                }

                                // SKU is blocked in lookup table but we couldn't find the product (often TRASH or Woo lookup bug).
                                // Default behavior: DO NOT create. Instead log and skip so user can restore or permanently delete in Woo.
                                $allowAlt = (bool) env('WOO_ALLOW_ALT_SKU_ON_LOOKUP_CONFLICT', false);
                                if (!$allowAlt) {
                                    $errors++;
                                    $emit(['stage' => 'sku_conflict_blocked', 'sku' => $sku]);
                                    $this->log('products.push', 'error', 'SKU is blocked in Woo lookup table; cannot create. Restore or permanently delete the trashed Woo product, then re-sync.', [
                                        'product_id' => $product->id,
                                        'sku' => $sku,
                                        'woocommerce_id_local' => $product->woocommerce_id ?? null,
                                        'woo_error_code' => $errCode,
                                        'woo_error_message' => $errMessage,
                                    ]);
                                    continue;
                                }

                                // Optional workaround: create with alternate SKU and store original SKU in meta.
                                $altSku = $sku.'-'.$product->id;
                                $emit(['stage' => 'sku_conflict_alt_create', 'alt_sku' => $altSku]);

                                $payloadAlt = $payload;
                                $payloadAlt['sku'] = $altSku;
                                $payloadAlt['meta_data'][] = ['key' => '_stocky_original_sku', 'value' => $sku];

                                $resAlt = $this->client->postNoRetry('products', $payloadAlt, 20, 5);
                                if ($resAlt->successful()) {
                                    $res = $resAlt;
                                    $wasUpdate = false;
                                }
                            } catch (\Throwable $e) {
                            }
                        }

                        // If our conflict-handling managed to recover (link or alt-create),
                        // we may now have a successful response in $res. Only error out if still failing.
                        if (!$res || !$res->successful()) {
                            $errors++;
                            if ($emit) {
                                $emit([
                                    'stage' => 'woo_error',
                                    'last_http_error_type' => $res ? 'http' : 'null_response',
                                    'last_http_error_message' => $res
                                        ? ('HTTP '.$res->status().': '.substr((string) $res->body(), 0, 800))
                                        : 'Null HTTP response from WooCommerce',
                                ]);
                            }
                            $this->log('products.push', 'error', 'Woo request failed', [
                                'status' => $res ? $res->status() : null,
                                'body'   => $res ? $res->body() : 'null response',
                                'product_id' => $product->id,
                                'sku' => $sku,
                            ]);

                            // Fail fast in production if Woo is down/unstable (prevents "hang for hours").
                            $consecutiveWooFailures++;
                            if ($consecutiveWooFailures >= $maxConsecutiveWooFailures) {
                                $this->log('products.push', 'error', 'Aborting sync: too many consecutive Woo failures', [
                                    'consecutive_failures' => $consecutiveWooFailures,
                                    'max_consecutive_failures' => $maxConsecutiveWooFailures,
                                    'last_status' => $res ? $res->status() : null,
                                    'last_body' => $res ? $res->body() : null,
                                ]);
                                throw new \RuntimeException(self::WOO_SYNC_ABORT_EXCEPTION);
                            }
                            continue;
                        }
                    }

                    $body = $res->json();
                    $remoteId = is_array($body) ? (int) ($body['id'] ?? 0) : 0;

                    // Strong verification before storing mapping:
                    // Prefer meta/SKU strict validation (fast by id).
                    $finalWooId = 0;
                    if ($remoteId > 0 && $this->validateWooProductIdStrict($remoteId, $sku, (int) $product->id)) {
                        $finalWooId = $remoteId;
                    } else {
                        // If response id missing or untrusted, try cached maps again, then fallback resolve once.
                        $finalWooId = $remoteByExternalId[(string) $product->id] ?? ($remoteBySku[mb_strtolower($sku)] ?? 0);
                        $finalWooId = (int) $finalWooId;

                        if ($finalWooId > 0 && !$this->validateWooProductIdStrict($finalWooId, $sku, (int) $product->id)) {
                            $finalWooId = 0;
                        }

                        if ($finalWooId <= 0) {
                            // last resort: strict resolve (short)
                            $finalWooId = $this->resolveWooIdStrict($product, $remoteBySku, $remoteByExternalId, $emit);
                            if ($finalWooId <= 0 || $finalWooId === -1) {
                                $finalWooId = 0;
                            }
                        }
                    }

                    if ($finalWooId <= 0) {
                        $errors++;
                        $this->log('products.push', 'error', 'Refusing to store woocommerce_id: strict validation failed after write', [
                            'product_id' => $product->id,
                            'sku' => $sku,
                            'candidate_woocommerce_id' => $remoteId,
                            'candidate_identity' => $remoteId > 0 ? $this->wooIdentityForLog($remoteId) : null,
                        ]);
                        continue;
                    }

                    // Persist mapping
                    if (empty($product->woocommerce_id) || (int) $product->woocommerce_id !== (int) $finalWooId) {
                        $product->woocommerce_id = (int) $finalWooId;
                        $product->save();
                    }

                    // Update caches for next products
                    $remoteBySku[mb_strtolower($sku)] = (int) $finalWooId;
                    $remoteByExternalId[(string) $product->id] = (int) $finalWooId;

                    if ($wasUpdate) {
                        $updated++;
                    } else {
                        $created++;
                    }

                    // Reset consecutive failure counter on a successful write.
                    $consecutiveWooFailures = 0;

                    // Sync variations (use FINAL woo id, not response id)
                    if ($isVariant) {
                        $emit(['stage' => 'variants']);
                        $this->syncVariantsForProduct($product, (int) $finalWooId, $emit, $shouldCancel);
                    }
                } catch (Throwable $e) {
                    if ($e instanceof \RuntimeException && $e->getMessage() === self::WOO_SYNC_ABORT_EXCEPTION) {
                        throw $e;
                    }
                    $errors++;
                    $this->log('products.push', 'error', $e->getMessage(), ['product_id' => $product->id]);
                } finally {
                    $emit([
                        'stage' => 'done',
                        'last_product_id' => (int) $product->id,
                        'last_sku' => (string) ($product->code ?? ''),
                    ]);
                }
            }

            if ($progress) {
                $progress([
                    'processed' => $processed,
                    'created' => $created,
                    'updated' => $updated,
                    'errors' => $errors,
                ]);
            }
        });

        $this->log('products.push', 'info', 'Products push completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
        ]);

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    // ---------------------------------------------------------------------
    // Variations (for variable products)
    // ---------------------------------------------------------------------
    private function syncVariantsForProduct(Product $product, int $wooProductId, ?callable $emit = null, ?callable $shouldCancel = null): void
    {
        try {
            if ($shouldCancel) {
                $shouldCancel();
            }
            if ($emit) {
                $emit(['stage' => 'variants_prepare']);
            }

            // Refresh attributes on parent (fail-fast)
            $variantNames = ProductVariant::where('product_id', $product->id)
                ->whereNull('deleted_at')
                ->pluck('name')
                ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                ->unique()
                ->values()
                ->all();

            if (!empty($variantNames)) {
                if ($shouldCancel) {
                    $shouldCancel();
                }
                $res = $this->client->putNoRetry('products/'.$wooProductId, [
                    'type' => 'variable',
                    'attributes' => [[
                        'name' => 'Variant',
                        'visible' => true,
                        'variation' => true,
                        'options' => array_values($variantNames),
                    ]],
                ], 20, 5);

                if (!$res->successful()) {
                    throw new \RuntimeException('Failed updating parent attributes (status '.$res->status().').');
                }
            }

            // Load local variants
            $variants = ProductVariant::where('product_id', $product->id)
                ->whereNull('deleted_at')
                ->get();

            $localVariants = [];
            foreach ($variants as $var) {
                if ($shouldCancel) {
                    $shouldCancel();
                }
                $variantName = trim((string) ($var->name ?? ''));
                $sku = trim((string) ($var->code ?? ''));
                if ($sku === '') {
                    $sku = $product->code ? ($product->code.'-'.($variantName !== '' ? $variantName : $var->id)) : ('VAR-'.$var->id);
                }
                $option = $variantName !== '' ? $variantName : ('Variant '.$var->id);

                $localVariants[] = [
                    'local_id' => (int) $var->id,
                    'sku' => $sku,
                    'option' => $option,
                    'payload' => [
                        'sku' => $sku,
                        'regular_price' => number_format((float) ($var->price ?? 0), 2, '.', ''),
                        // Barcode (GTIN / UPC / EAN / ISBN) -> Woo variation Global Unique ID (WooCommerce 9.2+).
                        'global_unique_id' => trim((string) ($var->gtin ?? '')),
                        'attributes' => [[
                            'name' => 'Variant',
                            'option' => $option,
                        ]],
                        'meta_data' => [[
                            'key' => self::WOO_META_EXTERNAL_VARIANT_ID,
                            'value' => (string) $var->id,
                        ]],
                    ],
                ];
            }

            $wooCache = null;

            $verify = function (bool $forceRefresh) use ($wooProductId, $localVariants, $emit, &$wooCache) {
                return $this->verifyWooVariants($wooProductId, $localVariants, $emit, $wooCache, $forceRefresh);
            };

            $result = $verify(true);

            foreach ($result['syncedMap'] as $localId => $wooVarId) {
                try {
                    ProductVariant::whereKey((int) $localId)->update(['woocommerce_variation_id' => (int) $wooVarId]);
                } catch (\Throwable $e) {
                }
            }

            // IMPORTANT: update existing Woo variations to match Stocky (price/sku/attributes/meta).
            // Previous behavior only created missing variations, leaving already-existing ones unchanged.
            try {
                $batchTimeoutMs = (int) env('WOO_TIMEOUT_MS_BATCH', 30000);
                $batchTimeoutSec = max(1, (int) ceil($batchTimeoutMs / 1000));

                $updates = [];
                foreach ($localVariants as $lv) {
                    $lid = (int) ($lv['local_id'] ?? 0);
                    if ($lid <= 0) continue;
                    $wid = (int) ($result['syncedMap'][$lid] ?? 0);
                    if ($wid <= 0) continue;

                    $payload = is_array($lv['payload'] ?? null) ? $lv['payload'] : [];
                    if (empty($payload)) continue;
                    $payload['id'] = $wid;
                    $updates[] = $payload;
                }

                if (!empty($updates)) {
                    $chunks = array_chunk($updates, 50);
                    $uAttempt = 0;
                    foreach ($chunks as $chunk) {
                        if ($shouldCancel) {
                            $shouldCancel();
                        }
                        $uAttempt++;

                        if ($emit) {
                            $emit([
                                'stage' => 'variant_batch_update_request',
                                'attempt' => $uAttempt,
                                'batch_update' => count($chunk),
                                'verified_count' => count($localVariants) - count($result['missingVariants'] ?? []),
                                'missing_count' => count($result['missingVariants'] ?? []),
                            ]);
                        }

                        $resU = null;
                        $lastErrU = null;
                        try {
                            $resU = $this->client->postNoRetry('products/'.$wooProductId.'/variations/batch', [
                                'update' => array_values($chunk),
                            ], $batchTimeoutSec, 5);
                            if (!$resU->successful()) {
                                $lastErrU = 'HTTP '.$resU->status().': '.$resU->body();
                            }
                        } catch (\Throwable $e) {
                            $lastErrU = $e->getMessage();
                        }

                        if ($lastErrU !== null) {
                            $this->log('variants.push', 'warning', 'Variant batch update failed; continuing with create/verify', [
                                'product_id' => $product->id,
                                'woocommerce_id' => $wooProductId,
                                'batch_update' => count($chunk),
                                'payload_bytes' => strlen(json_encode(['update' => $chunk])),
                                'error' => $lastErrU,
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Best-effort: do not block sync on update failures
            }

            // Re-verify after attempting updates (ensures meta mapping is refreshed).
            try {
                $result = $verify(true);
                foreach ($result['syncedMap'] as $localId => $wooVarId) {
                    try {
                        ProductVariant::whereKey((int) $localId)->update(['woocommerce_variation_id' => (int) $wooVarId]);
                    } catch (\Throwable $e) {
                    }
                }
            } catch (\Throwable $e) {
                // ignore
            }

            $missing = $result['missingVariants'];
            $maxAttempts = 5;
            $attempt = 0;

            $batchTimeoutMs = (int) env('WOO_TIMEOUT_MS_BATCH', 30000);
            $batchTimeoutSec = max(1, (int) ceil($batchTimeoutMs / 1000));

            while (!empty($missing) && $attempt < $maxAttempts) {
                if ($shouldCancel) {
                    $shouldCancel();
                }
                $attempt++;

                $payload = ['create' => []];
                foreach ($missing as $mv) {
                    $payload['create'][] = $mv['payload'];
                }

                if ($emit) {
                    $emit([
                        'stage' => 'variant_batch_request',
                        'attempt' => $attempt,
                        'max_attempts' => $maxAttempts,
                        'batch_create' => count($payload['create']),
                        'verified_count' => count($localVariants) - count($missing),
                        'missing_count' => count($missing),
                    ]);
                }

                $lastError = null;
                $res = null;

                try {
                    if ($shouldCancel) {
                        $shouldCancel();
                    }
                    $res = $this->client->postNoRetry('products/'.$wooProductId.'/variations/batch', $payload, $batchTimeoutSec, 5);
                    if (!$res->successful()) {
                        $lastError = 'HTTP '.$res->status().': '.$res->body();
                    }
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                }

                if ($lastError !== null) {
                    $this->log('variants.push', 'warning', 'Variant batch attempt failed; verifying', [
                        'product_id' => $product->id,
                        'woocommerce_id' => $wooProductId,
                        'attempt' => $attempt,
                        'batch_size' => count($payload['create']),
                        'payload_bytes' => strlen(json_encode($payload)),
                        'error' => $lastError,
                    ]);
                }

                $vr = $verify(true);

                foreach ($vr['syncedMap'] as $localId => $wooVarId) {
                    try {
                        ProductVariant::whereKey((int) $localId)->update(['woocommerce_variation_id' => (int) $wooVarId]);
                    } catch (\Throwable $e) {
                    }
                }

                $missing = $vr['missingVariants'];

                if ($emit) {
                    $emit([
                        'stage' => empty($missing) ? 'variant_verify_ok' : 'variant_verify_failed',
                        'attempt' => $attempt,
                        'verified_count' => count($localVariants) - count($missing),
                        'missing_count' => count($missing),
                        'status' => $res ? $res->status() : null,
                    ]);
                }

                if (!empty($missing)) {
                    if ($shouldCancel) {
                        $shouldCancel();
                    }
                    sleep(min(5, $attempt));
                }
            }

            if (!empty($missing)) {
                $missingSkus = [];
                foreach ($missing as $mv) {
                    $s = trim((string) ($mv['sku'] ?? ''));
                    if ($s !== '') {
                        $missingSkus[] = $s;
                    }
                }

                $this->log('variants.push', 'error', 'Variant sync incomplete after retries', [
                    'product_id' => $product->id,
                    'woocommerce_id' => $wooProductId,
                    'missing_count' => count($missing),
                    'missing_skus' => array_slice($missingSkus, 0, 15),
                ]);

                throw new \RuntimeException(
                    'Variant sync incomplete after '.$maxAttempts.' attempts. Missing variants: '.count($missing)
                    .(empty($missingSkus) ? '' : (' (e.g. '.implode(', ', array_slice($missingSkus, 0, 5)).')'))
                );
            }

            // -----------------------------------------------------------------
            // Deletions: if variants were removed locally, delete matching Woo variations.
            // We only delete Woo variations that we can confidently identify as Stocky-managed:
            // - those having meta external_variant_id, whose value is NOT in current local variant ids.
            // This keeps both systems in sync without deleting manually-created Woo variations.
            // -----------------------------------------------------------------
            try {
                if ($shouldCancel) {
                    $shouldCancel();
                }

                $localIdSet = [];
                $localSkuSet = [];
                $localOptSet = [];
                foreach ($localVariants as $lv) {
                    $lid = (int) ($lv['local_id'] ?? 0);
                    if ($lid > 0) $localIdSet[(string) $lid] = true;
                    $s = trim((string) ($lv['sku'] ?? ''));
                    if ($s !== '') $localSkuSet[mb_strtolower($s)] = true;
                    $o = trim((string) ($lv['option'] ?? ''));
                    if ($o !== '') $localOptSet[mb_strtolower($o)] = true;
                }

                $wooVars = $this->listWooVariations($wooProductId, $emit, $shouldCancel);
                $toDelete = [];
                $staleLocalIds = [];

                foreach ($wooVars as $wv) {
                    $vid = (int) ($wv['id'] ?? 0);
                    if ($vid <= 0) continue;

                    $ext = trim((string) ($wv['external_variant_id'] ?? ''));
                    if ($ext !== '') {
                        // Meta-based deletion (strong)
                        if (!isset($localIdSet[$ext])) {
                            $toDelete[] = $vid;
                            $staleLocalIds[$ext] = true;
                        }
                        continue;
                    }

                    // Weak fallback: if Woo variation has no meta, do not delete it automatically.
                    // (avoids removing manually-created Woo variations)
                }

                $toDelete = array_values(array_unique(array_map('intval', $toDelete)));
                if (!empty($toDelete)) {
                    $batchTimeoutMs = (int) env('WOO_TIMEOUT_MS_BATCH', 30000);
                    $batchTimeoutSec = max(1, (int) ceil($batchTimeoutMs / 1000));

                    if ($emit) {
                        $emit([
                            'stage' => 'variant_delete_stale',
                            'delete_count' => count($toDelete),
                        ]);
                    }

                    $resD = null;
                    $batchOk = false;
                    try {
                        // Try batch delete first; include force=true for consistency.
                        $resD = $this->client->postNoRetry('products/'.$wooProductId.'/variations/batch?force=true', [
                            'delete' => $toDelete,
                        ], $batchTimeoutSec, 5);
                        $batchOk = $resD->successful();
                    } catch (\Throwable $e) {
                        $batchOk = false;
                    }

                    if (!$batchOk) {
                        // Fallback to individual deletes
                        foreach ($toDelete as $vid) {
                            if ($shouldCancel) {
                                $shouldCancel();
                            }
                            try {
                                $this->client->deleteNoRetry('products/'.$wooProductId.'/variations/'.$vid, [
                                    'force' => 'true',
                                ], 20, 5);
                            } catch (\Throwable $e) {
                            }
                        }
                    }

                    // Clear local variation mapping for stale local ids (best-effort, includes soft-deleted variants)
                    try {
                        $ids = [];
                        foreach (array_keys($staleLocalIds) as $k) {
                            $id = (int) $k;
                            if ($id > 0) $ids[] = $id;
                        }
                        if (!empty($ids)) {
                            ProductVariant::whereIn('id', $ids)->update(['woocommerce_variation_id' => null]);
                        }
                    } catch (\Throwable $e) {
                    }

                    // Re-verify after deletions (so the next runs are clean)
                    try {
                        $verify(true);
                    } catch (\Throwable $e) {
                    }
                }
            } catch (\Throwable $e) {
                // Best-effort; do not fail product sync on deletion issues.
            }
        } catch (\Throwable $e) {
            $this->log('variants.push', 'error', 'Variant sync failed for product', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verify which local variants exist in WooCommerce.
     * Returns:
     * - syncedMap: [local_variant_id => woo_variation_id]
     * - missingVariants: array of local variant entries (same shape as $localVariants)
     */
    private function verifyWooVariants(int $wooProductId, array $localVariants, ?callable $emit = null, ?array &$cache = null, bool $forceRefresh = false): array
    {
        $cache = $cache ?? [];

        if (!$forceRefresh && isset($cache['bySku'], $cache['byExternal'], $cache['byOption'])) {
            $bySku = $cache['bySku'];
            $byExternal = $cache['byExternal'];
            $byOption = $cache['byOption'];
        } else {
            $bySku = [];
            $byExternal = [];
            $byOption = [];

            $page = 1;
            $per = 100;

            while (true) {
                $maxAttempts = 5;
                $attempt = 0;
                $res = null;
                $lastErr = null;

                while ($attempt < $maxAttempts) {
                    $attempt++;

                    if ($emit) {
                        $emit([
                            'stage' => 'variants_fetch',
                            'variants_page' => $page,
                            'attempt' => $attempt,
                            'max_attempts' => $maxAttempts,
                            'last_endpoint' => 'GET /products/'.$wooProductId.'/variations?page='.$page,
                            'substep' => 'http_start',
                            'substep_at' => now()->toDateTimeString(),
                            'worker_heartbeat_at' => now()->toDateTimeString(),
                        ]);
                    }

                    try {
                        $t0 = microtime(true);
                        $res = $this->client->getNoRetry(
                            'products/'.$wooProductId.'/variations',
                            ['page' => $page, 'per_page' => $per, 'context' => 'edit'],
                            20,
                            5
                        );
                        if (!$res->successful()) {
                            // Fallback: some stores block context=edit on GET.
                            $res2 = $this->client->getNoRetry(
                                'products/'.$wooProductId.'/variations',
                                ['page' => $page, 'per_page' => $per, '_fields' => 'id,sku,attributes,meta_data'],
                                20,
                                5
                            );
                            if ($res2->successful()) {
                                $res = $res2;
                            }
                        }

                        if ($emit) {
                            $emit([
                                'substep' => 'http_end',
                                'substep_at' => now()->toDateTimeString(),
                                'last_http_duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                                'status' => $res->status(),
                                'worker_heartbeat_at' => now()->toDateTimeString(),
                            ]);
                        }

                        if ($res->successful()) {
                            $lastErr = null;
                            break;
                        }

                        $lastErr = 'HTTP '.$res->status().': '.$res->body();
                    } catch (\Throwable $e) {
                        $res = null;
                        $lastErr = $e->getMessage();

                        if ($emit) {
                            $emit([
                                'substep' => 'http_end',
                                'substep_at' => now()->toDateTimeString(),
                                'last_http_error_type' => 'exception',
                                'last_http_error_message' => $lastErr,
                                'worker_heartbeat_at' => now()->toDateTimeString(),
                            ]);
                        }
                    }

                    sleep(min(5, $attempt));
                }

                if (!$res || !$res->successful()) {
                    throw new \RuntimeException('Failed verifying variations page '.$page.' (attempts '.$maxAttempts.'). Last error: '.($lastErr ?? 'n/a'));
                }

                $list = $res->json();
                if (empty($list) || !is_array($list)) {
                    break;
                }

                foreach ($list as $v) {
                    $vid = (int) ($v['id'] ?? 0);
                    if ($vid <= 0) {
                        continue;
                    }

                    $sku = trim((string) ($v['sku'] ?? ''));
                    if ($sku !== '') {
                        $bySku[mb_strtolower($sku)] = $vid;
                    }

                    // Option fallback (Woo sanitizes SKU sometimes)
                    $attrs = $v['attributes'] ?? [];
                    if (is_array($attrs)) {
                        foreach ($attrs as $a) {
                            if (!is_array($a)) {
                                continue;
                            }
                            $opt = trim((string) ($a['option'] ?? ''));
                            if ($opt !== '') {
                                $byOption[mb_strtolower($opt)] = $vid;
                            }
                        }
                    }

                    $meta = $v['meta_data'] ?? [];
                    if (is_array($meta)) {
                        foreach ($meta as $m) {
                            if (!is_array($m)) {
                                continue;
                            }
                            if (($m['key'] ?? null) === self::WOO_META_EXTERNAL_VARIANT_ID) {
                                $val = (string) ($m['value'] ?? '');
                                if ($val !== '') {
                                    $byExternal[$val] = $vid;
                                }
                            }
                        }
                    }
                }

                if (count($list) < $per || $page >= 50) {
                    break;
                }

                $page++;
            }

            $cache['bySku'] = $bySku;
            $cache['byExternal'] = $byExternal;
            $cache['byOption'] = $byOption;
        }

        $syncedMap = [];
        $missing = [];

        foreach ($localVariants as $lv) {
            $localId = (int) ($lv['local_id'] ?? 0);
            $sku = trim((string) ($lv['sku'] ?? ''));
            $opt = trim((string) ($lv['option'] ?? ''));

            $wooId = null;

            if ($sku !== '') {
                $wooId = $bySku[mb_strtolower($sku)] ?? null;
            }
            if (!$wooId) {
                $wooId = $byExternal[(string) $localId] ?? null;
            }
            if (!$wooId && $opt !== '') {
                $wooId = $byOption[mb_strtolower($opt)] ?? null;
            }

            if ($wooId) {
                $syncedMap[$localId] = (int) $wooId;
            } else {
                $missing[] = $lv;
            }
        }

        return ['syncedMap' => $syncedMap, 'missingVariants' => $missing];
    }

    public function syncStock(?callable $progress = null): array
    {
        return $this->stock()->syncStock($progress);
    }

    public function syncOrders(?callable $progress = null): array
    {
        return $this->orders()->syncOrders($progress);
    }

    public function pullCategories(?callable $progress = null): array
    {
        return $this->catalog()->pullCategories($progress);
    }

    public function pushCategories(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        return $this->catalog()->pushCategories($onlyUnsynced, $progress);
    }

    public function pullBrands(?callable $progress = null): array
    {
        return $this->catalog()->pullBrands($progress);
    }

    public function pushBrands(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        return $this->catalog()->pushBrands($onlyUnsynced, $progress);
    }

    public function pushCustomers(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        return $this->customers()->pushCustomers($onlyUnsynced, $progress);
    }

    public function pushSingleCustomer(int $customerId): array
    {
        return $this->customers()->pushSingleCustomer($customerId);
    }

    public function pullCustomers(?callable $progress = null): array
    {
        return $this->customers()->pullCustomers($progress);
    }

    public function pullSingleCustomer(int $wooCustomerId): array
    {
        return $this->customers()->pullSingleCustomer($wooCustomerId);
    }
}
