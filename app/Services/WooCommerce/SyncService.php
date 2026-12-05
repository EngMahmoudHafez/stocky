<?php

namespace App\Services\WooCommerce;

use App\Models\WooCommerceSetting;
use App\Services\WooCommerce\Concerns\WooSyncCore;

/**
 * Entry point for the WooCommerce sync, used by WooCommerceSyncController and
 * the WooCommerce jobs.
 *
 * The work lives in one class per area (CustomerSync, CatalogSync, StockSync,
 * OrderSync, ProductPullSync, ProductPushSync), built on first use with this
 * service's Client. The public methods keep their signatures and only delegate.
 */
class SyncService
{
    use WooSyncCore;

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

    // ---- Orders (OrderSync) ----

    public function pullOrders(int $userId, ?int $warehouseId = null, ?callable $progress = null): array
    {
        return $this->orders()->pullOrders($userId, $warehouseId, $progress);
    }

    public function pullSingleOrder(int $wooOrderId, int $userId, ?int $warehouseId = null): array
    {
        return $this->orders()->pullSingleOrder($wooOrderId, $userId, $warehouseId);
    }

    public function syncOrders(?callable $progress = null): array
    {
        return $this->orders()->syncOrders($progress);
    }

    // ---- Products (ProductPullSync / ProductPushSync) ----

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

    public function fixWooUncategorizedProducts(?callable $progress = null): array
    {
        return $this->productPush()->fixWooUncategorizedProducts($progress);
    }

    // ---- Stock (StockSync) ----

    public function syncStock(?callable $progress = null): array
    {
        return $this->stock()->syncStock($progress);
    }

    // ---- Categories and brands (CatalogSync) ----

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

    // ---- Customers (CustomerSync) ----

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
