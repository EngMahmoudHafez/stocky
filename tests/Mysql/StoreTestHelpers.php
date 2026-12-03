<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\EcommerceClient;
use App\Models\OnlineOrder;
use App\Services\OnlineOrderInvoiceService;
use Illuminate\Support\Facades\DB;

/**
 * Online-store fixtures for the Store*Test classes (used with MysqlTestCase).
 */
trait StoreTestHelpers
{
    /** store_settings row selling from the given warehouses (COD on, overselling off — the column defaults to ON —, no shipping methods → free shipping). */
    protected function storeSettings(array $warehouseIds, array $attrs = []): void
    {
        DB::table('store_settings')->insert($attrs + [
            'store_name' => 'ELERAKY', 'enabled' => 1, 'allow_overselling' => 0, 'warehouse_ids' => json_encode($warehouseIds),
            'default_warehouse_id' => $warehouseIds[0] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A verified, active store customer linked to a clients row. */
    protected function storeCustomer(?string $email = null): EcommerceClient
    {
        $email ??= uniqid('c').'@example.test';
        $clientId = DB::table('clients')->insertGetId([
            'name' => 'عميل أونلاين', 'code' => random_int(1000, 999999), 'email' => $email, 'phone' => '01000000000',
            'adresse' => 'شارع النصر', 'city' => 'القاهرة', 'country' => 'Egypt',
        ]);
        $id = DB::table('ecommerce_clients')->insertGetId([
            'client_id' => $clientId, 'username' => uniqid('u'), 'email' => $email, 'password' => bcrypt('x'),
            'status' => 1, 'email_verified_at' => now(), 'created_at' => now()->subDays(10), 'updated_at' => now(),
        ]);

        return EcommerceClient::findOrFail($id);
    }

    /** Payload for POST /online_store/store/orders. */
    protected function checkoutPayload(array $items, array $extra = []): array
    {
        return $extra + [
            'items' => $items,
            'payment_method' => 'cod',
            'customer_name' => 'عميل أونلاين', 'customer_phone' => '01000000000',
            'shipping_address' => 'شارع النصر', 'shipping_city' => 'القاهرة', 'shipping_country' => 'Egypt',
        ];
    }

    /** Place an order through the real checkout endpoint as the given customer. */
    protected function placeOrder(EcommerceClient $customer, array $items, array $extra = [])
    {
        // The order email attaches a dompdf invoice; its font caches pile up
        // across tests and exhaust memory. The PDF is not under test here.
        $this->mock(OnlineOrderInvoiceService::class, fn ($m) => $m->shouldReceive('build')->andReturn(['valid' => false]));

        return $this->actingAs($customer, 'store')
            ->withSession([])
            ->postJson('/online_store/store/orders', $this->checkoutPayload($items, $extra));
    }

    /** A pending order written directly (bypassing checkout), one line per item. */
    protected function pendingOrder(int $clientId, int $warehouseId, array $lines, array $attrs = []): OnlineOrder
    {
        $subtotal = array_sum(array_map(fn ($l) => $l['qty'] * $l['price'], $lines));
        $order = OnlineOrder::create($attrs + [
            'status' => 'pending', 'client_id' => $clientId, 'warehouse_id' => $warehouseId,
            'subtotal' => $subtotal, 'total' => $subtotal, 'payment_method' => 'cod', 'payment_status' => 'pending',
            'customer_name' => 'عميل', 'customer_email' => 'c@example.test',
        ]);
        foreach ($lines as $l) {
            $order->items()->create($l + ['line_total' => $l['qty'] * $l['price'], 'TaxNet' => 0, 'discount' => 0, 'discount_method' => '2', 'tax_method' => '1']);
        }

        return $order->fresh('items');
    }
}
