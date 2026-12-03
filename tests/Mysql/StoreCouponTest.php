<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\OnlineOrder;
use App\Services\PaystackService;
use Illuminate\Support\Facades\DB;

/** Coupon limits hold under concurrency and a cancelled order gives its use back. */
class StoreCouponTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    private int $couponId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10, 200);
        $this->storeSettings([$this->b['warehouse']]);
        $this->couponId = DB::table('store_coupons')->insertGetId([
            'code' => 'ERAKY10', 'type' => 'percentage', 'value' => 10, 'usage_limit' => 1, 'used_count' => 0, 'enabled' => 1,
        ]);
    }

    private function orderWithCoupon($customer = null)
    {
        return $this->placeOrder($customer ?? $this->storeCustomer(), [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1],
        ], ['coupon_code' => 'ERAKY10']);
    }

    /** Another checkout redeems the coupon after ours validated it, before ours records the redemption. */
    private function raceAfterValidation(callable $otherCheckout): void
    {
        $raced = false;
        OnlineOrder::creating(function () use (&$raced, $otherCheckout) {
            if (! $raced) {
                $raced = true;
                $otherCheckout();
            }
        });
    }

    public function test_usage_limit_is_rechecked_under_lock(): void
    {
        $this->raceAfterValidation(fn () => DB::table('store_coupons')->where('id', $this->couponId)->update(['used_count' => 1]));

        $this->orderWithCoupon()->assertStatus(422);

        // (The simulated rival write ran inside our transaction, so it rolled back with it.)
        $this->assertSame(0, DB::table('online_orders')->count());
        $this->assertSame(0, DB::table('store_coupon_redemptions')->count());
    }

    public function test_per_customer_limit_is_rechecked_under_lock(): void
    {
        DB::table('store_coupons')->update(['usage_limit' => null, 'per_customer_limit' => 1]);
        $customer = $this->storeCustomer();
        $this->raceAfterValidation(fn () => DB::table('store_coupon_redemptions')->insert([
            'coupon_id' => $this->couponId, 'client_id' => $customer->client_id, 'discount' => 20,
        ]));

        $this->orderWithCoupon($customer)->assertStatus(422);

        $this->assertSame(0, DB::table('online_orders')->count());
    }

    public function test_cancelling_an_order_releases_its_coupon_use(): void
    {
        $this->orderWithCoupon()->assertCreated();
        $this->assertSame(1, (int) DB::table('store_coupons')->value('used_count'));
        $orderId = (int) DB::table('online_orders')->value('id');

        $this->signIn($this->owner());
        $this->patchJson("/api/store/orders/{$orderId}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(0, (int) DB::table('store_coupons')->value('used_count'));
        $this->assertSame(0, DB::table('store_coupon_redemptions')->count());
        $this->orderWithCoupon()->assertCreated();
    }

    public function test_auto_cancelled_gateway_order_releases_its_coupon_use(): void
    {
        $this->orderWithCoupon()->assertCreated();
        $orderId = (int) DB::table('online_orders')->value('id');
        DB::table('online_orders')->where('id', $orderId)->update(['payment_method' => 'paystack', 'paystack_reference' => 'PS-REF-1']);
        $this->mock(PaystackService::class, fn ($m) => $m->shouldReceive('verifyTransaction')->andReturn(['success' => false, 'status' => 'abandoned', 'transaction_id' => null]));

        $this->get('/online_store/store/paystack/return?reference=PS-REF-1')->assertRedirect();

        $this->assertSame('cancelled', DB::table('online_orders')->where('id', $orderId)->value('status'));
        $this->assertSame(0, (int) DB::table('store_coupons')->value('used_count'));
        $this->assertSame(0, DB::table('store_coupon_redemptions')->count());
    }
}
