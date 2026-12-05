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
 * Stock push: product, variant and combo quantities sent to WooCommerce.
 *
 * Moved verbatim from SyncService, which builds this class with its Client and
 * delegates to it, so every caller keeps using SyncService.
 */
class StockSync
{
    use WooSyncCore;
    use WooProductImages;

    // ---------------------------------------------------------------------
    // Stock sync (POS -> Woo)
    // ---------------------------------------------------------------------
    public function syncStock(?callable $progress = null): array
    {
        $updated = 0;
        $errors = 0;
        $processed = 0;

        Product::whereNull('deleted_at')
            ->whereNotNull('woocommerce_id')
            ->orderBy('id')
            ->chunk(200, function ($products) use (&$updated, &$errors, &$processed, $progress) {
                foreach ($products as $product) {
                    try {
                        // Skip services
                        if (($product->type ?? '') === 'is_service') {
                            $processed++;
                            if ($progress) {
                                $progress(['processed' => $processed, 'updated' => $updated, 'errors' => $errors]);
                            }
                            continue;
                        }

                        $isVariant = (int) ($product->is_variant ?? 0) === 1 || ($product->type ?? '') === 'is_variant';

                        if ($isVariant) {
                            $anyInStock = false;

                            // Fetch remote variations map (fail-fast)
                            $existingMapBySku = [];
                            $existingMapByOption = [];

                            $page = 1;
                            $per = 100;
                            while (true) {
                                $vres = $this->client->getNoRetry(
                                    'products/'.(int) $product->woocommerce_id.'/variations',
                                    ['page' => $page, 'per_page' => $per],
                                    20,
                                    5
                                );

                                if (!$vres->successful()) {
                                    break;
                                }

                                $list = $vres->json();
                                if (empty($list) || !is_array($list)) {
                                    break;
                                }

                                foreach ($list as $v) {
                                    $vid = (int) ($v['id'] ?? 0);
                                    if ($vid <= 0) {
                                        continue;
                                    }

                                    $sku = (string) ($v['sku'] ?? '');
                                    if ($sku !== '') {
                                        $existingMapBySku[$sku] = $vid;
                                    }

                                    $attrs = $v['attributes'] ?? [];
                                    if (is_array($attrs) && isset($attrs[0]['option'])) {
                                        $opt = (string) $attrs[0]['option'];
                                        if ($opt !== '') {
                                            $existingMapByOption[$opt] = $vid;
                                        }
                                    }
                                }

                                if (count($list) < $per) {
                                    break;
                                }
                                $page++;
                            }

                            $variants = ProductVariant::where('product_id', $product->id)
                                ->whereNull('deleted_at')
                                ->get();

                            foreach ($variants as $var) {
                                $variantName = trim((string) ($var->name ?? ''));
                                $sku = trim((string) ($var->code ?? ''));
                                if ($sku === '') {
                                    $sku = $product->code ? ($product->code.'-'.($variantName !== '' ? $variantName : $var->id)) : ('VAR-'.$var->id);
                                }

                                $qty = $this->computeVariantStockQuantity((int) $product->id, (int) $var->id);
                                $status = $qty > 0 ? 'instock' : 'outofstock';
                                if ($qty > 0) {
                                    $anyInStock = true;
                                }

                                $payload = [
                                    'manage_stock' => true,
                                    'stock_quantity' => $qty,
                                    'stock_status' => $status,
                                ];

                                $media = $this->resolveOrUploadWpMedia($product);
                                if ($media && isset($media['id'])) {
                                    $payload['image'] = ['id' => (int) $media['id']];
                                } else {
                                    $src = $this->productMainImageSrc($product);
                                    if ($src) {
                                        $payload['image'] = ['src' => $src];
                                    }
                                }

                                $targetId = $existingMapBySku[$sku] ?? ($existingMapByOption[$variantName] ?? null);

                                if ($targetId) {
                                    $res = $this->client->putNoRetry(
                                        'products/'.(int) $product->woocommerce_id.'/variations/'.$targetId,
                                        $payload,
                                        20,
                                        5
                                    );
                                    $res->successful() ? $updated++ : $errors++;
                                } else {
                                    $createPayload = $payload + [
                                        'sku' => $sku,
                                        'attributes' => [[
                                            'name' => 'Variant',
                                            'option' => $variantName !== '' ? $variantName : ('Variant '.$var->id),
                                        ]],
                                    ];
                                    $res = $this->client->postNoRetry(
                                        'products/'.(int) $product->woocommerce_id.'/variations',
                                        $createPayload,
                                        20,
                                        5
                                    );
                                    $res->successful() ? $updated++ : $errors++;
                                }
                            }

                            // Parent stock status only
                            try {
                                $this->client->putNoRetry(
                                    'products/'.(int) $product->woocommerce_id,
                                    ['manage_stock' => false, 'stock_status' => $anyInStock ? 'instock' : 'outofstock'],
                                    20,
                                    5
                                );
                            } catch (Throwable $e) {
                            }

                            $processed++;
                            if ($progress) {
                                $progress(['processed' => $processed, 'updated' => $updated, 'errors' => $errors]);
                            }
                            continue;
                        }

                        // Combo
                        if (($product->type ?? '') === 'is_combo') {
                            $qty = $this->computeComboStockQuantity((int) $product->id);
                            $status = $qty > 0 ? 'instock' : 'outofstock';

                            $res = $this->client->putNoRetry(
                                'products/'.(int) $product->woocommerce_id,
                                ['manage_stock' => true, 'stock_quantity' => $qty, 'stock_status' => $status],
                                20,
                                5
                            );

                            $res->successful() ? $updated++ : $errors++;

                            $processed++;
                            if ($progress) {
                                $progress(['processed' => $processed, 'updated' => $updated, 'errors' => $errors]);
                            }
                            continue;
                        }

                        // Simple
                        $qty = $this->computeStockQuantity((int) $product->id);
                        $status = $qty > 0 ? 'instock' : 'outofstock';

                        $res = $this->client->putNoRetry(
                            'products/'.(int) $product->woocommerce_id,
                            ['manage_stock' => true, 'stock_quantity' => $qty, 'stock_status' => $status],
                            20,
                            5
                        );

                        $res->successful() ? $updated++ : $errors++;

                        $processed++;
                        if ($progress) {
                            $progress(['processed' => $processed, 'updated' => $updated, 'errors' => $errors]);
                        }
                    } catch (Throwable $e) {
                        $errors++;
                        $processed++;
                        if ($progress) {
                            $progress(['processed' => $processed, 'updated' => $updated, 'errors' => $errors]);
                        }
                    }
                }
            });

        $this->log('stock.sync', 'info', 'Stock sync completed', ['updated' => $updated, 'errors' => $errors]);

        return ['updated' => $updated, 'errors' => $errors];
    }

    private function computeStockQuantity(int $productId): int
    {
        $sum = (float) product_warehouse::where('product_id', $productId)
            ->whereNull('deleted_at')
            ->sum('qte');

        $qty = (int) round($sum);
        return $qty < 0 ? 0 : $qty;
    }

    private function computeVariantStockQuantity(int $productId, int $variantId): int
    {
        $sum = (float) product_warehouse::where('product_id', $productId)
            ->where('product_variant_id', $variantId)
            ->whereNull('deleted_at')
            ->sum('qte');

        $qty = (int) round($sum);
        return $qty < 0 ? 0 : $qty;
    }

    private function computeComboStockQuantity(int $productId): int
    {
        $components = DB::table('combined_products')
            ->where('product_id', $productId)
            ->get(['combined_product_id', 'quantity']);

        if ($components->isEmpty()) {
            return $this->computeStockQuantity($productId);
        }

        $min = null;
        foreach ($components as $c) {
            $componentStock = $this->computeStockQuantity((int) $c->combined_product_id);
            $required = max(1.0, (float) $c->quantity);
            $possible = (int) floor($componentStock / $required);
            $min = is_null($min) ? $possible : min($min, $possible);
        }

        return max(0, (int) ($min ?? 0));
    }
}
