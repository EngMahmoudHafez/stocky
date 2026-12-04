<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\OnlineOrder;
use App\Services\OnlineOrderInvoiceService;
use App\Services\PaystackService;
use Illuminate\Support\Facades\DB;

/** A gateway "paid" event keeps the order's stock hold (no expiry) and, on a reopened order, takes back the hold and the coupon use. */
class WiringStoreWebhookTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 2);
        $this->storeSettings([$this->b['warehouse']]);
        $this->mock(OnlineOrderInvoiceService::class, fn ($m) => $m->shouldReceive('build')->andReturn(['valid' => false]));
    }

    private function order(array $attrs = [], float $qty = 1): OnlineOrder
    {
        return $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty, 'price' => 349],
        ], $attrs + ['payment_method' => 'paystack', 'payment_status' => 'pending', 'paystack_reference' => 'PS-'.uniqid()]);
    }

    private function hold(int $orderId, float $qty, $expiresAt): void
    {
        DB::table('stock_reservations')->insert(['online_order_id' => $orderId, 'warehouse_id' => $this->b['warehouse'],
            'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty,
            'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function paid(OnlineOrder $order): void
    {
        $this->mock(PaystackService::class, fn ($m) => $m->shouldReceive('verifyWebhook')->andReturn([
            'valid' => true, 'event_type' => 'charge.success', 'status' => 'paid', 'online_order_id' => $order->id,
            'transaction_id' => 'T-'.$order->id, 'gateway_payment_id' => $order->paystack_reference,
            'amount' => (float) $order->total, 'currency' => '',
        ]));
        $this->postJson('/api/store/webhooks/paystack', [])->assertOk();
    }

    private function holds(int $orderId)
    {
        return DB::table('stock_reservations')->where('online_order_id', $orderId)->get();
    }

    public function test_a_paid_pending_order_keeps_its_hold_without_expiry(): void
    {
        $order = $this->order();
        $this->hold($order->id, 1, now()->addHour());

        $this->paid($order);

        $this->assertSame('paid', DB::table('online_orders')->where('id', $order->id)->value('payment_status'));
        $this->assertCount(1, $this->holds($order->id));
        $this->assertNull($this->holds($order->id)->first()->expires_at);
    }

    public function test_an_expired_hold_is_taken_again_only_if_the_stock_is_still_free(): void
    {
        $order = $this->order();
        $this->hold($order->id, 1, now()->subMinute());
        // Another order took both pieces after the hold expired.
        $other = $this->order([], 2);
        $this->hold($other->id, 2, null);

        $this->paid($order);

        $row = DB::table('online_orders')->find($order->id);
        $this->assertSame('paid', $row->payment_status);
        $this->assertSame(1, (int) $row->is_flagged);
        $this->assertStringContainsString('paid_stock_short', (string) $row->flag_reason);
        $this->assertCount(0, $this->holds($order->id));
    }

    public function test_reopening_an_auto_cancelled_order_restores_the_hold_and_the_coupon_use(): void
    {
        $coupon = DB::table('store_coupons')->insertGetId(['code' => 'EID10', 'type' => 'fixed', 'value' => 10, 'usage_limit' => 5, 'used_count' => 0, 'enabled' => 1]);
        $order = $this->order(['status' => 'cancelled', 'coupon_code' => 'EID10', 'discount' => 10]);

        $this->paid($order);

        $row = DB::table('online_orders')->find($order->id);
        $this->assertSame('pending', $row->status);
        $this->assertSame('paid', $row->payment_status);
        $this->assertSame(0, (int) $row->is_flagged);
        $this->assertCount(1, $this->holds($order->id));
        $this->assertNull($this->holds($order->id)->first()->expires_at);
        $this->assertEquals(1, DB::table('store_coupons')->where('id', $coupon)->value('used_count'));
        $this->assertDatabaseHas('store_coupon_redemptions', ['coupon_id' => $coupon, 'online_order_id' => $order->id]);
    }

    public function test_a_reopened_order_without_stock_or_coupon_is_flagged_but_stays_paid(): void
    {
        DB::table('store_coupons')->insert(['code' => 'LAST', 'type' => 'fixed', 'value' => 10, 'usage_limit' => 1, 'used_count' => 1, 'enabled' => 1]);
        $order = $this->order(['status' => 'cancelled', 'coupon_code' => 'LAST', 'discount' => 10]);
        $other = $this->order([], 2);
        $this->hold($other->id, 2, null);

        $this->paid($order);

        $row = DB::table('online_orders')->find($order->id);
        $this->assertSame('pending', $row->status);
        $this->assertSame('paid', $row->payment_status);
        $this->assertSame(1, (int) $row->is_flagged);
        $this->assertStringContainsString('paid_stock_short', (string) $row->flag_reason);
        $this->assertStringContainsString('paid_coupon_unavailable', (string) $row->flag_reason);
        $this->assertCount(0, $this->holds($order->id));
    }
}
