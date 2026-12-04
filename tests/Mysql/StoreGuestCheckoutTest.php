<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\EgyptianPhone;
use App\Services\OnlineOrderInvoiceService;
use Illuminate\Support\Facades\DB;

/** W2-C: guest checkout (COD, no account) + order lookup by number and phone. */
class StoreGuestCheckoutTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5, 200.0);
        $this->storeSettings([$this->b['warehouse']], ['guest_checkout_enabled' => 1]);
        $this->mock(OnlineOrderInvoiceService::class, fn ($m) => $m->shouldReceive('build')->andReturn(['valid' => false]));
    }

    private function line(int $qty = 1): array
    {
        return ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty];
    }

    private function guestOrder(array $extra = [])
    {
        return $this->postJson('/online_store/store/orders', $extra + [
            'items' => [$this->line()],
            'payment_method' => 'cod',
            'customer_name' => 'منى أحمد',
            'customer_phone' => '0100 123 4567',
            'customer_email' => 'Mona@Example.test',
            'shipping_address' => '12 شارع الثورة',
            'shipping_city' => 'المنصورة',
        ]);
    }

    public function test_guest_checkout_is_off_by_default(): void
    {
        DB::table('store_settings')->update(['guest_checkout_enabled' => 0]);

        $this->guestOrder()->assertUnauthorized();
        $this->postJson('/online_store/store/checkout-quote', ['items' => [$this->line()]])->assertUnauthorized();
        $this->get('/online_store/guest-checkout')->assertRedirect(route('store.login.show'));
        $this->assertSame(0, DB::table('online_orders')->count());
    }

    public function test_a_guest_cod_order_is_priced_reserved_and_linked_to_a_new_client(): void
    {
        $res = $this->guestOrder()->assertCreated()->assertJsonPath('is_guest', true);

        $order = DB::table('online_orders')->first();
        $this->assertSame(1, (int) $order->is_guest);
        $this->assertSame('01001234567', $order->customer_phone);
        $this->assertSame('mona@example.test', $order->customer_email);
        $this->assertSame(200.0, (float) $order->total); // server price, no client input
        $this->assertSame('Egypt', $order->shipping_country);
        $client = DB::table('clients')->where('id', $order->client_id)->first();
        $this->assertSame('01001234567', $client->phone);
        $this->assertSame('منى أحمد', $client->name);
        $this->assertSame(1.0, (float) DB::table('stock_reservations')->where('online_order_id', $order->id)->sum('qty'));
        $this->assertSame($order->ref, $res->json('ref'));
    }

    public function test_an_existing_client_with_that_phone_is_linked_but_not_changed(): void
    {
        $existing = DB::table('clients')->insertGetId(['name' => 'منى القديمة', 'code' => 9001, 'phone' => '+201001234567', 'adresse' => 'العنوان الأصلي']);

        $this->guestOrder(['customer_name' => 'حد تاني', 'shipping_address' => 'عنوان تاني'])->assertCreated();

        $this->assertSame($existing, (int) DB::table('online_orders')->value('client_id'));
        $client = DB::table('clients')->find($existing);
        $this->assertSame('منى القديمة', $client->name);
        $this->assertSame('العنوان الأصلي', $client->adresse);
    }

    public function test_guests_must_pay_cash_on_delivery_with_an_egyptian_mobile(): void
    {
        $this->guestOrder(['payment_method' => 'wallet'])->assertStatus(422);
        $this->guestOrder(['customer_phone' => '0123'])->assertStatus(422)->assertJsonPath('missing', ['phone']);
        $this->guestOrder(['customer_phone' => '01301234567'])->assertStatus(422);
        $this->guestOrder(['shipping_address' => ''])->assertStatus(422);
        $this->assertSame(0, DB::table('online_orders')->count());

        // Arabic digits and +20 are fine.
        $this->guestOrder(['customer_phone' => '+٢٠ ١٢٢ ٣٣٣ ٤٤٤٤'])->assertCreated();
        $this->assertSame('01223334444', DB::table('online_orders')->value('customer_phone'));
    }

    public function test_one_phone_is_capped_per_day(): void
    {
        DB::table('store_settings')->update(['guest_daily_order_cap' => 2]);

        $this->guestOrder()->assertCreated();
        $this->guestOrder(['customer_phone' => '+201001234567'])->assertCreated();
        $this->guestOrder()->assertStatus(429);

        DB::table('online_orders')->update(['created_at' => now()->subDay()]);
        $this->guestOrder()->assertCreated();
    }

    public function test_per_customer_coupons_need_a_login_other_coupons_work(): void
    {
        DB::table('store_coupons')->insert(['code' => 'VIP', 'type' => 'percentage', 'value' => 10, 'per_customer_limit' => 1, 'used_count' => 0, 'enabled' => 1]);
        DB::table('store_coupons')->insert(['code' => 'ALL10', 'type' => 'percentage', 'value' => 10, 'used_count' => 0, 'enabled' => 1]);

        $this->postJson('/online_store/store/checkout-quote', ['items' => [$this->line()], 'coupon_code' => 'VIP'])
            ->assertOk()->assertJsonPath('coupon_error', __('storefront.coupon_needs_login'));
        $this->guestOrder(['coupon_code' => 'VIP'])->assertStatus(422);

        $this->guestOrder(['coupon_code' => 'all10'])->assertCreated();
        $order = DB::table('online_orders')->first();
        $this->assertSame(180.0, (float) $order->total);
        $this->assertSame(1, DB::table('store_coupon_redemptions')->where('client_id', $order->client_id)->count());
    }

    public function test_guest_checkout_page_offers_cash_on_delivery_only(): void
    {
        $html = $this->get('/online_store/guest-checkout')->assertOk()->getContent();

        $this->assertStringContainsString('id="ship-email"', $html);
        $this->assertStringContainsString('value="cod"', $html);
        $this->assertStringNotContainsString('value="credit_card"', $html);
        $this->assertStringNotContainsString('value="wallet"', $html);

        $this->actingAs($this->storeCustomer(), 'store')->get('/online_store/guest-checkout')->assertRedirect(route('checkout'));
    }

    public function test_order_lookup_needs_the_matching_phone(): void
    {
        $ref = $this->guestOrder()->assertCreated()->json('ref');

        $this->post('/online_store/order-lookup', ['ref' => strtolower($ref), 'phone' => '+20 100 123 4567'])
            ->assertOk()->assertSee($ref)->assertSee('id="lookup-result"', false);

        $wrongPhone = $this->post('/online_store/order-lookup', ['ref' => $ref, 'phone' => '01111111111'])->assertNotFound();
        $wrongRef = $this->post('/online_store/order-lookup', ['ref' => 'SO-19990101-0001', 'phone' => '01001234567'])->assertNotFound();
        $this->assertStringContainsString(__('storefront.lookup_not_found'), $wrongPhone->getContent());
        $this->assertStringContainsString(__('storefront.lookup_not_found'), $wrongRef->getContent());
        $this->assertStringNotContainsString('id="lookup-result"', $wrongPhone->getContent());
    }

    public function test_order_lookup_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/online_store/order-lookup', ['ref' => 'X'.$i, 'phone' => '01001234567']);
        }
        $this->post('/online_store/order-lookup', ['ref' => 'X9', 'phone' => '01001234567'])->assertStatus(429);
    }

    public function test_egyptian_phone_normalization(): void
    {
        $this->assertSame('01001234567', EgyptianPhone::normalize('01001234567'));
        $this->assertSame('01001234567', EgyptianPhone::normalize('+20 100 123 4567'));
        $this->assertSame('01551234567', EgyptianPhone::normalize('00201551234567'));
        $this->assertSame('01121234567', EgyptianPhone::normalize('201121234567'));
        $this->assertSame('01001234567', EgyptianPhone::normalize('٠١٠٠١٢٣٤٥٦٧'));
        $this->assertNull(EgyptianPhone::normalize('0223456789'));
        $this->assertNull(EgyptianPhone::normalize(''));
        $this->assertSame('201001234567', EgyptianPhone::whatsapp('0100-123-4567'));
    }
}
