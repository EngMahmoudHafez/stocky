<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Http\Controllers\Api\Store\ReturnsController;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderReturn;
use App\Services\OnlineReturnService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Online returns refund what was paid, once, and show up in the Sale's returns. */
class StoreReturnTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    private OnlineOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10, 200);
        $this->storeSettings([$this->b['warehouse']], ['return_window_days' => 14, 'wallet_enabled' => 1, 'wallet_refund_destination' => 'wallet']);
        DB::table('store_coupons')->insert(['code' => 'ERAKY10', 'type' => 'percentage', 'value' => 10, 'enabled' => 1]);

        // 2 × 200 − 10 % coupon = 360 paid.
        $this->placeOrder($this->storeCustomer(), [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2],
        ], ['coupon_code' => 'ERAKY10'])->assertCreated()->assertJson(['total' => 360]);

        $this->signIn($this->owner());
        $id = (int) DB::table('online_orders')->value('id');
        foreach (['confirmed', 'shipped', 'delivered'] as $status) {
            $this->patchJson("/api/store/orders/{$id}", ['status' => $status])->assertOk();
        }
        $this->order = OnlineOrder::with('items')->findOrFail($id);
    }

    private function requestReturn(float $qty): OnlineOrderReturn
    {
        return app(OnlineReturnService::class)->requestReturn($this->order, [
            ['online_order_item_id' => $this->order->items->first()->id, 'qty' => $qty],
        ], 'مقاس غير مناسب');
    }

    public function test_refund_includes_the_coupon_share(): void
    {
        $this->assertEqualsWithDelta(180.0, (float) $this->requestReturn(1)->refund_amount, 0.001);
    }

    public function test_admin_override_cannot_exceed_what_was_paid(): void
    {
        $return = $this->requestReturn(2);

        $this->postJson("/api/store/returns/{$return->id}/approve", ['refund_amount' => 1000])->assertStatus(422);

        $this->assertSame('requested', $return->fresh()->status);
        $this->assertSame(0.0, (float) DB::table('wallets')->value('balance'));
    }

    public function test_double_approval_credits_the_wallet_once(): void
    {
        $return = $this->requestReturn(1);

        $raced = false;
        OnlineOrderReturn::retrieved(function (OnlineOrderReturn $r) use (&$raced) {
            if ($raced || $r->status !== 'requested') {
                return;
            }
            $raced = true;
            $inner = Request::create("/api/store/returns/{$r->id}/approve", 'POST', []);
            $inner->setUserResolver(fn () => auth('api')->user());
            app(ReturnsController::class)->approve($inner, $r->id);
        });

        $this->postJson("/api/store/returns/{$return->id}/approve", []);

        $this->assertTrue($raced);
        $this->assertSame(1, DB::table('wallet_transactions')->where('type', 'credit')->count());
        $this->assertEqualsWithDelta(180.0, (float) DB::table('wallets')->value('balance'), 0.001);
    }

    public function test_partial_return_does_not_mark_the_order_refunded(): void
    {
        $return = $this->requestReturn(1);
        $this->postJson("/api/store/returns/{$return->id}/approve", [])->assertOk();

        $this->assertNotSame('refunded', $this->order->fresh()->payment_status);
    }

    public function test_full_return_marks_the_order_refunded(): void
    {
        $return = $this->requestReturn(2);
        $this->postJson("/api/store/returns/{$return->id}/approve", [])->assertOk();

        $this->assertSame('refunded', $this->order->fresh()->payment_status);
        $this->assertEqualsWithDelta(360.0, (float) $return->fresh()->refund_amount, 0.001);
    }

    public function test_approved_return_is_recorded_against_the_sale_and_restocks_once(): void
    {
        $saleId = (int) DB::table('online_orders')->where('id', $this->order->id)->value('sale_id');
        $return = $this->requestReturn(1);

        $this->postJson("/api/store/returns/{$return->id}/approve", [])->assertOk();

        $saleReturn = DB::table('sale_returns')->where('sale_id', $saleId)->first();
        $this->assertNotNull($saleReturn, 'no SaleReturn recorded against the order Sale');
        $this->assertEqualsWithDelta(180.0, (float) $saleReturn->GrandTotal, 0.001);
        $this->assertSame(1.0, (float) DB::table('sale_return_details')->where('sale_return_id', $saleReturn->id)->value('quantity'));
        $this->assertSame(9.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'online_return', 'quantity' => 1]);
    }
}
