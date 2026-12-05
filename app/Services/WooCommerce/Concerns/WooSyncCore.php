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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;
use App\Services\WooCommerce\Client;

/**
 * State and plumbing shared by every WooCommerce sync class: the API client,
 * the POS <-> Woo meta keys and the sync log. Moved verbatim from SyncService.
 */
trait WooSyncCore
{
    // ---- Meta keys used to create a deterministic mapping POS <-> Woo ----
    private const WOO_META_EXTERNAL_PRODUCT_ID = 'external_product_id';
    private const WOO_META_STOCKY_PRODUCT_ID   = '_stocky_product_id';
    private const WOO_META_EXTERNAL_VARIANT_ID = 'external_variant_id';
    private const WOO_SYNC_ABORT_EXCEPTION     = '__WOO_SYNC_ABORT__';

    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    // ---------------------------------------------------------------------
    // Logger
    // ---------------------------------------------------------------------
    private function log(string $action, string $level, string $message, array $context = []): void
    {
        try {
            WooCommerceLog::create([
                'action' => $action,
                'level' => $level,
                'message' => $message,
                'context' => $context,
            ]);
        } catch (\Throwable $e) {
            // never crash sync because of logging
        }
    }
}
