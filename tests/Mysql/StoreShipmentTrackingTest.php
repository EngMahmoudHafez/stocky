<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Mail\StoreOrderShipped;
use App\Models\OnlineOrder;
use App\Services\ShipmentTracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** W2-C: carrier + tracking number on online orders, shipped email, and the admin/customer views. */
class StoreShipmentTrackingTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5, 200.0);
        $this->storeSettings([$this->b['warehouse']], ['shipping_carriers' => json_encode([
            ['name' => 'Bosta', 'tracking_url' => 'https://bosta.example/track/{number}'],
            ['name' => 'مندوب الفرع', 'tracking_url' => ''],
        ])]);
        Mail::fake();
    }

    private function order(string $status = 'confirmed', array $attrs = [], ?int $clientId = null): OnlineOrder
    {
        return $this->pendingOrder($clientId ?? $this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1, 'price' => 200],
        ], $attrs + ['status' => $status, 'ref' => 'SO-'.random_int(10000, 99999), 'customer_phone' => '01001234567']);
    }

    private function manager(): void
    {
        $this->signIn($this->userWith(['Store_settings_view', 'store_orders_manage']));
    }

    public function test_tracking_needs_the_manage_orders_permission(): void
    {
        $order = $this->order();
        $this->signIn($this->userWith(['Store_settings_view']));

        $this->patchJson("/api/store/orders/{$order->id}/tracking", ['carrier_name' => 'Bosta', 'tracking_number' => '123'])->assertForbidden();
        $this->assertNull($order->fresh()->tracking_number);
    }

    public function test_tracking_link_is_built_from_the_carrier_template_and_url_encoded(): void
    {
        $order = $this->order();
        $this->manager();

        $this->patchJson("/api/store/orders/{$order->id}/tracking", ['carrier_name' => 'bosta', 'tracking_number' => ' AB 12/3 '])
            ->assertOk()
            ->assertJsonPath('tracking_number', 'AB 12/3')
            ->assertJsonPath('tracking_url', 'https://bosta.example/track/AB%2012%2F3')
            ->assertJsonPath('status', 'confirmed');

        // A carrier without a template keeps the number but has no link.
        $this->patchJson("/api/store/orders/{$order->id}/tracking", ['carrier_name' => 'مندوب الفرع', 'tracking_number' => '55'])
            ->assertOk()->assertJsonPath('tracking_url', null);
        $this->assertSame('مندوب الفرع', $order->fresh()->carrier_name);
        Mail::assertNotSent(StoreOrderShipped::class);
    }

    public function test_tracking_number_rejects_markup(): void
    {
        $order = $this->order();
        $this->manager();

        $this->patchJson("/api/store/orders/{$order->id}/tracking", ['carrier_name' => 'Bosta', 'tracking_number' => '<script>x</script>'])
            ->assertStatus(422);
        $this->assertNull($order->fresh()->tracking_number);
    }

    public function test_ship_flag_moves_a_confirmed_order_to_shipped_and_emails_the_customer(): void
    {
        $order = $this->order();
        $this->manager();

        $this->patchJson("/api/store/orders/{$order->id}/tracking", ['carrier_name' => 'Bosta', 'tracking_number' => '777', 'ship' => true])
            ->assertOk()->assertJsonPath('status', 'shipped');

        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertNotNull($order->shipped_at);
        Mail::assertSent(StoreOrderShipped::class, fn ($m) => $m->hasTo('c@example.test') && $m->order->tracking_url === 'https://bosta.example/track/777');
    }

    public function test_shipped_email_renders_carrier_number_and_link_in_arabic(): void
    {
        $order = $this->order('shipped', ['carrier_name' => 'Bosta', 'tracking_number' => 'AB-77', 'tracking_url' => 'https://bosta.example/track/AB-77']);

        $html = (new StoreOrderShipped($order, 'ELERAKY', 'http://shop.test/online_store/order-lookup'))->locale('ar')->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString(__('storefront.shipped_mail_title', [], 'ar'), $html);
        $this->assertStringContainsString('AB-77', $html);
        $this->assertStringContainsString('https://bosta.example/track/AB-77', $html);
        $this->assertStringContainsString($order->ref, $html);
    }

    public function test_customer_order_page_has_the_tracking_block(): void
    {
        $customer = $this->storeCustomer();
        $order = $this->order('shipped', [], $customer->client_id);

        $this->actingAs($customer, 'store')->get("/online_store/account/orders/{$order->id}")
            ->assertOk()
            ->assertSee('id="o-tracking"', false)
            ->assertSee('o-tracking-link', false);
    }

    public function test_settings_page_payload_with_carriers_as_json_string_is_accepted(): void
    {
        $this->signIn($this->owner());

        // StoreSettings.vue posts list fields JSON-encoded inside multipart.
        $this->post('/api/admin/store/settings', ['shipping_carriers' => json_encode([
            ['name' => 'J&T', 'tracking_url' => 'https://jtexpress.example/track?billcode={number}&lang=ar'],
        ])], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(
            [['name' => 'J&T', 'tracking_url' => 'https://jtexpress.example/track?billcode={number}&lang=ar']],
            json_decode((string) DB::table('store_settings')->value('shipping_carriers'), true)
        );
    }

    public function test_ship_flag_is_refused_for_pending_and_tracking_for_cancelled_orders(): void
    {
        $pending = $this->order('pending');
        $cancelled = $this->order('cancelled');
        $this->manager();

        $this->patchJson("/api/store/orders/{$pending->id}/tracking", ['tracking_number' => '1', 'ship' => true])->assertStatus(422);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertNull($pending->fresh()->tracking_number);

        $this->patchJson("/api/store/orders/{$cancelled->id}/tracking", ['tracking_number' => '1'])
            ->assertStatus(422)->assertJsonPath('error', __('storefront.tracking_cancelled_order'));
        Mail::assertNotSent(StoreOrderShipped::class);
    }

    public function test_status_change_to_shipped_records_the_time_and_sends_the_email(): void
    {
        $order = $this->order('confirmed', ['carrier_name' => 'Bosta', 'tracking_number' => '9']);
        $this->manager();

        $this->patchJson("/api/store/orders/{$order->id}", ['status' => 'shipped'])->assertOk();

        $this->assertNotNull($order->fresh()->shipped_at);
        Mail::assertSent(StoreOrderShipped::class, 1);
    }

    public function test_admin_order_shows_the_real_discount_tracking_and_carriers(): void
    {
        $order = $this->order('shipped', ['discount' => 25, 'total' => 175, 'tracking_number' => 'T1', 'carrier_name' => 'Bosta']);
        $this->manager();

        $this->getJson("/api/store/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('discount', 25)
            ->assertJsonPath('tracking_number', 'T1')
            ->assertJsonPath('carriers.0.name', 'Bosta')
            ->assertJsonPath('is_guest', false);
    }

    public function test_admin_list_can_filter_shipped_and_delivered_orders(): void
    {
        $shipped = $this->order('shipped');
        $this->order('confirmed');
        $this->manager();

        $rows = $this->getJson('/api/store/orders?status=shipped')->assertOk()->json('data');
        $this->assertSame([$shipped->id], array_column($rows, 'id'));
    }

    public function test_customer_sees_tracking_and_discount_in_my_orders(): void
    {
        $customer = $this->storeCustomer();
        $order = $this->order('shipped', ['discount' => 10, 'carrier_name' => 'Bosta', 'tracking_number' => 'X9', 'tracking_url' => 'https://bosta.example/track/X9'], $customer->client_id);

        $this->actingAs($customer, 'store')->getJson("/online_store/my/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('discount', 10)
            ->assertJsonPath('tracking_number', 'X9')
            ->assertJsonPath('tracking_url', 'https://bosta.example/track/X9');
    }

    public function test_order_lookup_shows_the_tracking_link(): void
    {
        $order = $this->order('shipped', ['carrier_name' => 'Bosta', 'tracking_number' => 'Z5', 'tracking_url' => 'https://bosta.example/track/Z5']);

        $this->post('/online_store/order-lookup', ['ref' => $order->ref, 'phone' => '01001234567'])
            ->assertOk()
            ->assertSee('id="order-tracking"', false)
            ->assertSee('https://bosta.example/track/Z5', false);
    }

    public function test_settings_save_drops_unsafe_tracking_templates(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/admin/store/settings', ['shipping_carriers' => [
            ['name' => 'Aramex', 'tracking_url' => 'https://aramex.example/?n={number}'],
            ['name' => 'Bad', 'tracking_url' => 'ftp://files.example/{number}'],
            ['name' => 'NoPlaceholder', 'tracking_url' => 'https://x.example/track'],
            ['name' => '', 'tracking_url' => 'https://y.example/{number}'],
        ]])->assertOk();

        $saved = json_decode((string) DB::table('store_settings')->value('shipping_carriers'), true);
        $this->assertSame([
            ['name' => 'Aramex', 'tracking_url' => 'https://aramex.example/?n={number}'],
            ['name' => 'Bad', 'tracking_url' => ''],
            ['name' => 'NoPlaceholder', 'tracking_url' => ''],
        ], $saved);
        $this->assertSame('https://aramex.example/?n=A%26B', app(ShipmentTracking::class)->urlFor('Aramex', 'A&B'));
    }
}
