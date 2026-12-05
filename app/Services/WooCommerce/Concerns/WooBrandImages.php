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
use App\Services\WooCommerce\Concerns\WooProductImages;
use App\Services\WooCommerce\Client;

/**
 * Brand image download, shared by the brand pull and the product pull. Moved verbatim from SyncService.
 */
trait WooBrandImages
{
    private function downloadBrandImage(string $url, int $wooId): ?string
    {
        try {
            $res = Http::timeout(15)->get($url);
            if (!$res->successful()) {
                return null;
            }
            $body = $res->body();
            if (empty($body)) {
                return null;
            }
            $ext = 'png';
            $contentType = $res->header('Content-Type');
            if (is_string($contentType)) {
                if (str_contains($contentType, 'jpeg') || str_contains($contentType, 'jpg')) {
                    $ext = 'jpg';
                } elseif (str_contains($contentType, 'gif')) {
                    $ext = 'gif';
                } elseif (str_contains($contentType, 'webp')) {
                    $ext = 'webp';
                }
            }
            $dir = public_path('images/brands');
            if (!is_dir($dir)) {
                return null;
            }
            $filename = 'woo_brand_'.$wooId.'_'.uniqid().'.'.$ext;
            $path = $dir.'/'.$filename;
            if (file_put_contents($path, $body) !== false) {
                return $filename;
            }
        } catch (\Throwable $e) {
            $this->log('brands.pull', 'warning', 'Failed to download brand image: '.$e->getMessage(), ['url' => $url]);
        }

        return null;
    }
}
