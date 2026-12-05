<?php

namespace App\Services\WooCommerce\Concerns;

use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Throwable; /**
 * Brand image download, shared by the brand pull and the product pull. Moved verbatim from SyncService.
 */
trait WooBrandImages
{
    private function downloadBrandImage(string $url, int $wooId): ?string
    {
        try {
            $res = Http::timeout(15)->get($url);
            if (! $res->successful()) {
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
            if (! is_dir($dir)) {
                return null;
            }
            $filename = 'woo_brand_'.$wooId.'_'.uniqid().'.'.$ext;
            $path = $dir.'/'.$filename;
            if (file_put_contents($path, $body) !== false) {
                return $filename;
            }
        } catch (Throwable $e) {
            $this->log('brands.pull', 'warning', 'Failed to download brand image: '.$e->getMessage(), ['url' => $url]);
        }

        return null;
    }
}
