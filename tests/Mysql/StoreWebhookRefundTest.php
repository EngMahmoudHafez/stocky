<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\PaystackService;
use Illuminate\Support\Facades\DB;

/** A refund made on the gateway dashboard after confirm must not silently diverge from the Sale. */
class StoreWebhookRefundTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private function refundEvent(int $orderId): void
    {
        $this->mock(PaystackService::class, fn ($m) => $m->shouldReceive('verifyWebhook')->andReturn([
            'valid' => true, 'event_type' => 'refund.processed', 'status' => 'refunded',
            'online_order_id' => $orderId, 'transaction_id' => 'T1', 'gateway_payment_id' => 'PS-1',
        ]));
        $this->postJson('/api/store/webhooks/paystack', [])->assertOk();
    }

    public function test_refund_on_a_confirmed_order_flags_it_for_review(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $order = $this->pendingOrder($b['client'], $b['warehouse'], [
            ['product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'qty' => 1, 'price' => 349],
        ], ['payment_method' => 'paystack', 'payment_status' => 'paid', 'paystack_reference' => 'PS-1']);
        DB::table('online_orders')->where('id', $order->id)->update(['status' => 'confirmed']);

        $this->refundEvent($order->id);

        $row = DB::table('online_orders')->find($order->id);
        $this->assertSame('refunded', $row->payment_status);
        $this->assertSame(1, (int) $row->is_flagged);
        $this->assertStringContainsString('gateway_refund_after_confirm', (string) $row->flag_reason);
    }

    public function test_refund_on_a_pending_order_is_not_flagged(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $order = $this->pendingOrder($b['client'], $b['warehouse'], [
            ['product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'qty' => 1, 'price' => 349],
        ], ['payment_method' => 'paystack', 'payment_status' => 'paid', 'paystack_reference' => 'PS-1']);

        $this->refundEvent($order->id);

        $this->assertSame(0, (int) DB::table('online_orders')->where('id', $order->id)->value('is_flagged'));
    }
}
