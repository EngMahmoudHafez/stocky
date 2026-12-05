<?php

namespace App\Services\WooCommerce\Concerns;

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
use App\Services\WooCommerce\Client;

/**
 * Product image payloads and WordPress media upload, shared by the product push
 * and the stock sync. Moved verbatim from SyncService.
 */
trait WooProductImages
{
    // ---------------------------------------------------------------------
    // Media (best-effort)
    // ---------------------------------------------------------------------
    private function wooProductHasAnyImage(int $wooId): ?bool
    {
        if ($wooId <= 0) {
            return null;
        }

        try {
            $res = $this->client->getNoRetry('products/'.$wooId, [
                'status' => 'any',
                'context' => 'edit',
                '_fields' => 'id,images',
            ], 10, 5);

            if (!$res->successful()) {
                return null;
            }

            $data = $res->json();
            if (!is_array($data)) {
                return null;
            }

            $images = $data['images'] ?? null;
            if (!is_array($images)) {
                // If field missing/invalid, treat as “no images”
                return false;
            }

            return count($images) > 0;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function buildWooProductImagesPayload(Product $product, ?callable $shouldCancel = null): ?array
    {
        try {
            if ($shouldCancel) {
                $shouldCancel();
            }

            $media = $this->resolveOrUploadWpMedia($product, $shouldCancel);
            if ($media && isset($media['id'])) {
                return [['id' => (int) $media['id']]];
            }

            $src = $this->productMainImageSrc($product);
            if ($src) {
                return [['src' => $src]];
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    private function productMainImageSrc(Product $product): ?string
    {
        try {
            $imageName = (string) ($product->image ?? '');
            if ($imageName === '' || strtolower($imageName) === 'no-image.png') {
                return null;
            }

            $public = public_path('images/products/'.$imageName);
            if (!is_file($public)) {
                return null;
            }

            return asset('images/products/'.$imageName);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resolve or upload the product's main image to WP media using Application Passwords.
     * Returns ['id' => int, 'src' => string] on success, or null if not available/failed.
     */
    private function resolveOrUploadWpMedia(Product $product, ?callable $shouldCancel = null): ?array
    {
        try {
            if ($shouldCancel) {
                $shouldCancel();
            }
            $settings = WooCommerceSetting::first();
            if (!$settings) {
                return null;
            }

            $username = (string) ($settings->wp_username ?? '');
            $appPass  = (string) ($settings->wp_app_password ?? '');
            $baseUrl  = rtrim((string) ($settings->store_url ?? ''), '/');

            if ($username === '' || $appPass === '' || $baseUrl === '') {
                return null;
            }

            $imageName = (string) ($product->image ?? '');
            if ($imageName === '' || strtolower($imageName) === 'no-image.png') {
                return null;
            }

            $abs = public_path('images/products/'.$imageName);
            if (!is_file($abs)) {
                return null;
            }

            // Skip huge files
            try {
                $size = @filesize($abs);
                if (is_int($size) && $size > (5 * 1024 * 1024)) {
                    return null;
                }
            } catch (\Throwable $e) {
            }

            $searchTimeout = (int) env('WOO_WP_MEDIA_SEARCH_TIMEOUT', 10);
            // Shared hosting + large images can be slow: use a higher default, but keep a hard cap.
            $uploadTimeout = (int) env('WOO_WP_MEDIA_UPLOAD_TIMEOUT', 60);
            $searchTimeout = max(1, min(60, $searchTimeout));
            $uploadTimeout = max(1, min(300, $uploadTimeout));

            $filenameBase = pathinfo($imageName, PATHINFO_FILENAME);

            // 1) Search existing media (avoid re-upload duplicates)
            try {
                if ($shouldCancel) {
                    $shouldCancel();
                }
                $matches = function ($m) use ($imageName, $filenameBase): bool {
                    if (!is_array($m)) {
                        return false;
                    }
                    $src = (string) ($m['source_url'] ?? '');
                    $file = '';
                    if (isset($m['media_details']) && is_array($m['media_details'])) {
                        $file = (string) ($m['media_details']['file'] ?? '');
                    }

                    $srcPath = $src !== '' ? (string) parse_url($src, PHP_URL_PATH) : '';
                    $srcBase = $srcPath !== '' ? basename($srcPath) : '';
                    $fileBase = $file !== '' ? basename($file) : '';

                    $want = strtolower($imageName);
                    $wantDecoded = strtolower(urldecode($imageName));

                    foreach ([$srcBase, urldecode($srcBase), $fileBase, urldecode($fileBase)] as $candidate) {
                        $c = strtolower((string) $candidate);
                        if ($c !== '' && ($c === $want || $c === $wantDecoded)) {
                            return true;
                        }
                    }

                    // fallback: contains match on full url/file
                    if ($src !== '' && (stripos($src, $imageName) !== false || stripos($src, $filenameBase) !== false)) {
                        return true;
                    }
                    if ($file !== '' && (stripos($file, $imageName) !== false || stripos($file, $filenameBase) !== false)) {
                        return true;
                    }

                    return false;
                };

                $trySearch = function (string $term) use ($baseUrl, $username, $appPass, $searchTimeout, $matches): ?array {
                    $mediaList = Http::timeout($searchTimeout)
                        ->connectTimeout(5)
                        ->retry((int) env('WOO_WP_MEDIA_RETRIES', 1), (int) env('WOO_WP_MEDIA_RETRY_SLEEP_MS', 250))
                        ->withBasicAuth($username, $appPass)
                        ->get($baseUrl.'/wp-json/wp/v2/media', [
                            'search' => $term,
                            'per_page' => 100,
                            '_fields' => 'id,source_url,media_details',
                        ]);

                    if (!$mediaList->successful()) {
                        return null;
                    }
                    $items = $mediaList->json();
                    if (!is_array($items)) {
                        return null;
                    }
                    foreach ($items as $m) {
                        if (!$matches($m)) {
                            continue;
                        }
                        $id = (int) ($m['id'] ?? 0);
                        $src = (string) ($m['source_url'] ?? '');
                        if ($id > 0) {
                            return ['id' => $id, 'src' => $src];
                        }
                    }
                    return null;
                };

                $trySlug = function (string $slug) use ($baseUrl, $username, $appPass, $searchTimeout, $matches): ?array {
                    $mediaList = Http::timeout($searchTimeout)
                        ->connectTimeout(5)
                        ->retry((int) env('WOO_WP_MEDIA_RETRIES', 1), (int) env('WOO_WP_MEDIA_RETRY_SLEEP_MS', 250))
                        ->withBasicAuth($username, $appPass)
                        ->get($baseUrl.'/wp-json/wp/v2/media', [
                            'slug' => $slug,
                            'per_page' => 100,
                            '_fields' => 'id,source_url,media_details',
                        ]);

                    if (!$mediaList->successful()) {
                        return null;
                    }
                    $items = $mediaList->json();
                    if (!is_array($items)) {
                        return null;
                    }
                    foreach ($items as $m) {
                        if (!$matches($m)) {
                            continue;
                        }
                        $id = (int) ($m['id'] ?? 0);
                        $src = (string) ($m['source_url'] ?? '');
                        if ($id > 0) {
                            return ['id' => $id, 'src' => $src];
                        }
                    }
                    return null;
                };

                // Try exact filename first, then base name, then slug(base name)
                $found = $trySearch($imageName);
                if (!$found && $filenameBase !== '' && $filenameBase !== $imageName) {
                    $found = $trySearch($filenameBase);
                }
                if (!$found && $filenameBase !== '') {
                    // WP stores media as attachment posts; slug is often the filename base
                    $found = $trySlug($filenameBase);
                }
                if ($found) {
                    return $found;
                }
            } catch (\Throwable $e) {
                try {
                    WooCommerceLog::create([
                        'action' => 'media.resolve',
                        'level' => 'error',
                        'message' => 'WP media search exception',
                        'context' => [
                            'product_id' => $product->id,
                            'image' => $imageName,
                            'error' => $e->getMessage(),
                        ],
                    ]);
                } catch (\Throwable $e2) {
                }
                return null;
            }

            // 2) Upload
            try {
                if ($shouldCancel) {
                    $shouldCancel();
                }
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
                    $id  = (int) ($body['id'] ?? 0);
                    $src = (string) ($body['source_url'] ?? '');
                    if ($id > 0) {
                        return ['id' => $id, 'src' => $src];
                    }
                }

                try {
                    WooCommerceLog::create([
                        'action' => 'media.upload',
                        'level' => 'error',
                        'message' => 'WP media upload failed',
                        'context' => [
                            'product_id' => $product->id,
                            'image' => $imageName,
                            'status' => $upload->status(),
                            'body' => $upload->body(),
                        ],
                    ]);
                } catch (\Throwable $e2) {
                }
            } catch (\Throwable $e) {
                try {
                    WooCommerceLog::create([
                        'action' => 'media.upload',
                        'level' => 'error',
                        'message' => 'WP media upload exception',
                        'context' => [
                            'product_id' => $product->id,
                            'image' => $imageName,
                            'error' => $e->getMessage(),
                        ],
                    ]);
                } catch (\Throwable $e2) {
                }
                return null;
            }
        } catch (\Throwable $e) {
            try {
                WooCommerceLog::create([
                    'action' => 'media.upload',
                    'level' => 'error',
                    'message' => 'WP media handler exception',
                    'context' => [
                        'product_id' => $product->id ?? null,
                        'error' => $e->getMessage(),
                    ],
                ]);
            } catch (\Throwable $e2) {
            }
        }

        return null;
    }
}
