<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Http\Controllers\Api\Store\OnlineOrdersApiController;
use App\Models\OnlineOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Confirming an online order creates exactly one Sale and one stock deduction. */
class StoreOrderConfirmTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    private OnlineOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->storeSettings([$this->b['warehouse']]);
        $this->signIn($this->owner());
        $this->order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2, 'price' => 349],
        ]);
    }

    public function test_confirm_creates_one_sale_and_links_it(): void
    {
        $res = $this->patchJson("/api/store/orders/{$this->order->id}", ['status' => 'confirmed'])->assertOk();

        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame($res->json('sale_id'), (int) DB::table('online_orders')->where('id', $this->order->id)->value('sale_id'));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'online_order', 'quantity' => -2]);
    }

    public function test_second_confirm_racing_the_first_does_not_create_a_second_sale(): void
    {
        // Simulate two admins clicking "confirm" at the same moment: while the
        // outer request has the order in memory as "pending", another request
        // confirms it completely.
        $raced = false;
        OnlineOrder::retrieved(function (OnlineOrder $o) use (&$raced) {
            if ($raced || $o->status !== 'pending') {
                return;
            }
            $raced = true;
            $inner = Request::create("/api/store/orders/{$o->id}", 'PATCH', ['status' => 'confirmed']);
            $inner->setUserResolver(fn () => auth('api')->user());
            app(OnlineOrdersApiController::class)->update($inner, $o->id);
        });

        $this->patchJson("/api/store/orders/{$this->order->id}", ['status' => 'confirmed'])->assertOk();

        $this->assertTrue($raced);
        $this->assertSame(1, DB::table('sales')->count(), 'a second Sale was created');
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']), 'stock deducted twice');
    }

    public function test_sale_id_is_unique_per_order(): void
    {
        $this->patchJson("/api/store/orders/{$this->order->id}", ['status' => 'confirmed'])->assertOk();
        $saleId = (int) DB::table('online_orders')->where('id', $this->order->id)->value('sale_id');
        $other = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1, 'price' => 349],
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('online_orders')->where('id', $other->id)->update(['sale_id' => $saleId]);
    }
}
