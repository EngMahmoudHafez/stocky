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

    private ?ProductPushSync $productPush = null;

    private function productPush(): ProductPushSync
    {
        return $this->productPush ??= new ProductPushSync($this->client);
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

    public function fixWooUncategorizedProducts(?callable $progress = null): array
    {
        return $this->productPush()->fixWooUncategorizedProducts($progress);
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

    public function pushProducts(
        bool $onlyUnsynced = false,
        ?callable $progress = null,
        ?callable $shouldCancel = null,
        ?int $startAfterId = null,
        ?int $maxProducts = null,
        array $initial = []
    ): array
    {
        return $this->productPush()->pushProducts($onlyUnsynced, $progress, $shouldCancel, $startAfterId, $maxProducts, $initial);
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
