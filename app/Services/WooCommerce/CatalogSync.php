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

/**
 * Category and brand sync (pull and push), including brand image upload.
 *
 * Moved verbatim from SyncService, which builds this class with its Client and
 * delegates to it, so every caller keeps using SyncService.
 */
class CatalogSync
{
    use WooSyncCore;
    use WooBrandImages;

    // ---------------------------------------------------------------------
    // Categories
    // ---------------------------------------------------------------------
    public function pullCategories(?callable $progress = null): array
    {
        $synced = 0;
        $errors = 0;

        $page = 1;
        $perPage = 100;

        while (true) {
            $res = $this->client->getNoRetry('products/categories', [
                'page' => $page,
                'per_page' => $perPage,
                'hide_empty' => false,
            ], 20, 5);

            if (!$res->successful()) {
                $this->log('categories.pull', 'error', 'Failed fetching categories page', [
                    'page' => $page,
                    'status' => $res->status(),
                    'body' => $res->body(),
                ]);
                break;
            }

            $items = $res->json();
            if (empty($items) || !is_array($items)) {
                break;
            }

            foreach ($items as $c) {
                try {
                    DB::transaction(function () use ($c) {
                        $wooId = (int) ($c['id'] ?? 0);
                        $name  = (string) ($c['name'] ?? '');

                        if ($wooId <= 0 || $name === '') {
                            return;
                        }

                        $cat = PosCategory::firstOrNew(['woocommerce_id' => $wooId]);
                        if (!$cat->exists) {
                            $cat = PosCategory::where('name', $name)->first() ?? $cat;
                        }

                        $cat->name = $name;
                        $cat->woocommerce_id = $wooId;
                        $cat->code = $cat->code ?? 'CAT-'.$wooId;
                        $cat->save();
                    }, 3);

                    $synced++;
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('categories.pull', 'error', $e->getMessage(), [
                        'trace' => $e->getTraceAsString(),
                        'category' => $c,
                    ]);
                }
            }

            if ($progress) {
                $progress(['page' => $page, 'synced' => $synced]);
            }

            if (count($items) < $perPage) {
                break;
            }

            $page++;
        }

        $this->log('categories.pull', 'info', 'Categories pull completed', ['synced' => $synced, 'errors' => $errors]);

        return ['synced' => $synced, 'errors' => $errors];
    }

    public function pushCategories(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        $created = 0;
        $updated = 0;
        $errors = 0;
        $processed = 0;

        $query = PosCategory::whereNull('deleted_at');
        if ($onlyUnsynced) {
            $query->whereNull('woocommerce_id');
        }

        $query->orderBy('id')->chunk(100, function ($categories) use (&$created, &$updated, &$errors, &$processed, $progress) {
            foreach ($categories as $cat) {
                try {
                    // Pre-link by name to avoid duplicates
                    if (empty($cat->woocommerce_id)) {
                        $name = (string) ($cat->name ?? '');
                        if ($name !== '') {
                            try {
                                $findRes = $this->client->getNoRetry('products/categories', [
                                    'search' => $name,
                                    'per_page' => 100,
                                    'hide_empty' => false,
                                ], 20, 5);

                                if ($findRes->successful()) {
                                    $list = $findRes->json();
                                    if (is_array($list) && count($list) > 0) {
                                        foreach ($list as $remote) {
                                            if (isset($remote['id'], $remote['name']) && strcasecmp((string) $remote['name'], $name) === 0) {
                                                $cat->woocommerce_id = (int) $remote['id'];
                                                $cat->save();

                                                $this->log('categories.push', 'info', 'Linked existing Woo category by name', [
                                                    'category_id' => $cat->id,
                                                    'name' => $name,
                                                    'woocommerce_id' => $cat->woocommerce_id,
                                                ]);
                                                break;
                                            }
                                        }
                                    }
                                }
                            } catch (\Throwable $e) {
                            }
                        }
                    }

                    $payload = ['name' => (string) ($cat->name ?? '')];

                    $res = null;
                    $wasUpdate = false;

                    if (!empty($cat->woocommerce_id)) {
                        $res = $this->client->putNoRetry('products/categories/'.$cat->woocommerce_id, $payload, 20, 5);
                        $wasUpdate = true;

                        if ($res->status() === 404) {
                            $res = $this->client->postNoRetry('products/categories', $payload, 20, 5);
                            $wasUpdate = false;
                        }
                    } else {
                        $res = $this->client->postNoRetry('products/categories', $payload, 20, 5);
                    }

                    if (!$res->successful()) {
                        $errors++;
                        $this->log('categories.push', 'error', 'Woo request failed', [
                            'status' => $res->status(),
                            'body' => $res->body(),
                            'category_id' => $cat->id,
                        ]);
                        continue;
                    }

                    $body = $res->json();
                    $remoteId = is_array($body) ? (int) ($body['id'] ?? 0) : 0;

                    if ($remoteId > 0) {
                        if (empty($cat->woocommerce_id) || (int) $cat->woocommerce_id !== (int) $remoteId) {
                            $cat->woocommerce_id = (int) $remoteId;
                            $cat->save();
                        }
                        $wasUpdate ? $updated++ : $created++;
                    } else {
                        $errors++;
                        $this->log('categories.push', 'error', 'Missing id in Woo response', [
                            'body' => $body,
                            'category_id' => $cat->id,
                        ]);
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('categories.push', 'error', $e->getMessage(), ['category_id' => $cat->id]);
                } finally {
                    $processed++;
                }
            }

            if ($progress) {
                $progress(['processed' => $processed, 'created' => $created, 'updated' => $updated, 'errors' => $errors]);
            }
        });

        $this->log('categories.push', 'info', 'Categories push completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
        ]);

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    // ---------------------------------------------------------------------
    // Brands (product_brand taxonomy)
    // ---------------------------------------------------------------------
    /**
     * Upload brand image to WP media and return media id/src for brands API.
     * Returns ['id' => int, 'src' => string] or null.
     */
    private function resolveOrUploadBrandImage(PosBrand $brand): ?array
    {
        try {
            $settings = WooCommerceSetting::first();
            if (!$settings) {
                return null;
            }

            $username = (string) ($settings->wp_username ?? '');
            $appPass = (string) ($settings->wp_app_password ?? '');
            $baseUrl = rtrim((string) ($settings->store_url ?? ''), '/');

            if ($username === '' || $appPass === '' || $baseUrl === '') {
                return null;
            }

            $imageName = trim((string) ($brand->image ?? ''));
            if ($imageName === '' || strtolower($imageName) === 'no-image.png') {
                return null;
            }

            $abs = public_path('images/brands/'.$imageName);
            if (!is_file($abs)) {
                return null;
            }

            $size = @filesize($abs);
            if (is_int($size) && $size > (5 * 1024 * 1024)) {
                return null;
            }

            $uploadTimeout = max(1, min(300, (int) env('WOO_WP_MEDIA_UPLOAD_TIMEOUT', 60)));

            $upload = Http::timeout($uploadTimeout)
                ->connectTimeout(5)
                ->retry((int) env('WOO_WP_MEDIA_RETRIES', 1), (int) env('WOO_WP_MEDIA_RETRY_SLEEP_MS', 250))
                ->withBasicAuth($username, $appPass)
                ->attach('file', fopen($abs, 'r'), $imageName)
                ->withHeaders([
                    'Content-Disposition' => 'attachment; filename="'.$imageName.'"',
                ])
                ->post($baseUrl.'/wp-json/wp/v2/media');

            if ($upload->successful() || $upload->status() === 201) {
                $body = $upload->json();
                $id = (int) ($body['id'] ?? 0);
                $src = (string) ($body['source_url'] ?? '');
                if ($id > 0) {
                    return ['id' => $id, 'src' => $src];
                }
            }

            $this->log('brands.push', 'warning', 'WP media upload failed for brand image', [
                'brand_id' => $brand->id,
                'image' => $imageName,
                'status' => $upload->status(),
            ]);
        } catch (\Throwable $e) {
            $this->log('brands.push', 'warning', 'Brand image upload exception: '.$e->getMessage(), [
                'brand_id' => $brand->id ?? null,
            ]);
        }

        return null;
    }

    public function pullBrands(?callable $progress = null): array
    {
        $synced = 0;
        $errors = 0;

        $page = 1;
        $perPage = 100;

        while (true) {
            $res = $this->client->getNoRetry('products/brands', [
                'page' => $page,
                'per_page' => $perPage,
                'hide_empty' => false,
            ], 20, 5);

            if (!$res->successful()) {
                $this->log('brands.pull', 'error', 'Failed fetching brands page', [
                    'page' => $page,
                    'status' => $res->status(),
                    'body' => $res->body(),
                ]);
                break;
            }

            $items = $res->json();
            if (empty($items) || !is_array($items)) {
                break;
            }

            foreach ($items as $t) {
                try {
                    DB::transaction(function () use ($t) {
                        $wooId = (int) ($t['id'] ?? 0);
                        $name = (string) ($t['name'] ?? '');

                        if ($wooId <= 0 || $name === '') {
                            return;
                        }

                        $brand = PosBrand::withTrashed()->firstOrNew(['woocommerce_id' => $wooId]);
                        if (!$brand->exists) {
                            $brand = PosBrand::withTrashed()->where('name', $name)->first() ?? $brand;
                        }

                        $brand->name = $name;
                        $brand->description = (string) ($t['description'] ?? '');
                        $brand->woocommerce_id = $wooId;
                        $brand->deleted_at = null;

                        $img = $t['image'] ?? null;
                        if (is_array($img) && !empty($img['src'])) {
                            $filename = $this->downloadBrandImage((string) $img['src'], $wooId);
                            if ($filename !== null) {
                                $brand->image = $filename;
                            }
                        }

                        // If Woo has no image, keep a placeholder instead of NULL/empty.
                        // Do NOT overwrite an existing image if one already exists.
                        $currentImage = trim((string) ($brand->image ?? ''));
                        if ($currentImage === '') {
                            $brand->image = 'no-image.png';
                        }

                        $brand->save();
                    }, 3);

                    $synced++;
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('brands.pull', 'error', $e->getMessage(), [
                        'trace' => $e->getTraceAsString(),
                        'tag' => $t,
                    ]);
                }
            }

            if ($progress) {
                $progress(['page' => $page, 'synced' => $synced]);
            }

            if (count($items) < $perPage) {
                break;
            }

            $page++;
        }

        $this->log('brands.pull', 'info', 'Brands pull completed', ['synced' => $synced, 'errors' => $errors]);

        return ['synced' => $synced, 'errors' => $errors];
    }

    public function pushBrands(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        $created = 0;
        $updated = 0;
        $errors = 0;
        $processed = 0;

        $query = PosBrand::whereNull('deleted_at');
        if ($onlyUnsynced) {
            $query->whereNull('woocommerce_id');
        }

        $query->orderBy('id')->chunk(100, function ($brands) use (&$created, &$updated, &$errors, &$processed, $progress) {
            foreach ($brands as $brand) {
                try {
                    // Pre-link by name to avoid duplicates
                    if (empty($brand->woocommerce_id)) {
                        $name = (string) ($brand->name ?? '');
                        if ($name !== '') {
                            try {
                                $findRes = $this->client->getNoRetry('products/brands', [
                                    'search' => $name,
                                    'per_page' => 100,
                                    'hide_empty' => false,
                                ], 20, 5);

                                if ($findRes->successful()) {
                                    $list = $findRes->json();
                                    if (is_array($list) && count($list) > 0) {
                                        foreach ($list as $remote) {
                                            if (isset($remote['id'], $remote['name']) && strcasecmp((string) $remote['name'], $name) === 0) {
                                                $brand->woocommerce_id = (int) $remote['id'];
                                                $brand->save();

                                                $this->log('brands.push', 'info', 'Linked existing Woo brand by name', [
                                                    'brand_id' => $brand->id,
                                                    'name' => $name,
                                                    'woocommerce_id' => $brand->woocommerce_id,
                                                ]);
                                                break;
                                            }
                                        }
                                    }
                                }
                            } catch (\Throwable $e) {
                            }
                        }
                    }

                    $payload = [
                        'name' => (string) ($brand->name ?? ''),
                        'description' => (string) ($brand->description ?? ''),
                    ];

                    $media = $this->resolveOrUploadBrandImage($brand);
                    if ($media && isset($media['id'])) {
                        $payload['image'] = ['id' => (int) $media['id']];
                    } elseif ($media && !empty($media['src'])) {
                        $payload['image'] = ['src' => $media['src']];
                    } else {
                        $imageFile = trim((string) ($brand->image ?? ''));
                        if ($imageFile !== '' && $imageFile !== 'no-image.png') {
                            $payload['image'] = ['src' => asset('images/brands/'.$imageFile)];
                        }
                    }

                    $res = null;
                    $wasUpdate = false;

                    if (!empty($brand->woocommerce_id)) {
                        $res = $this->client->putNoRetry('products/brands/'.$brand->woocommerce_id, $payload, 20, 5);
                        $wasUpdate = true;

                        if ($res->status() === 404) {
                            $res = $this->client->postNoRetry('products/brands', $payload, 20, 5);
                            $wasUpdate = false;
                        }
                    } else {
                        $res = $this->client->postNoRetry('products/brands', $payload, 20, 5);
                    }

                    if (!$res->successful()) {
                        $errors++;
                        $this->log('brands.push', 'error', 'Woo request failed', [
                            'status' => $res->status(),
                            'body' => $res->body(),
                            'brand_id' => $brand->id,
                        ]);
                        continue;
                    }

                    $body = $res->json();
                    $remoteId = is_array($body) ? (int) ($body['id'] ?? 0) : 0;

                    if ($remoteId > 0) {
                        if (empty($brand->woocommerce_id) || (int) $brand->woocommerce_id !== (int) $remoteId) {
                            $brand->woocommerce_id = (int) $remoteId;
                            $brand->save();
                        }
                        $wasUpdate ? $updated++ : $created++;
                    } else {
                        $errors++;
                        $this->log('brands.push', 'error', 'Missing id in Woo response', [
                            'body' => $body,
                            'brand_id' => $brand->id,
                        ]);
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('brands.push', 'error', $e->getMessage(), ['brand_id' => $brand->id]);
                } finally {
                    $processed++;
                }
            }

            if ($progress) {
                $progress(['processed' => $processed, 'created' => $created, 'updated' => $updated, 'errors' => $errors]);
            }
        });

        $this->log('brands.push', 'info', 'Brands push completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
        ]);

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }
}
