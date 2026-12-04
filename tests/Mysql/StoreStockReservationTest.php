<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Pending online orders hold (reserve) their stock until confirmed or cancelled. */
class StoreStockReservationTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 1);
        $this->storeSettings([$this->b['warehouse']]);
    }

    private function line(float $qty = 1): array
    {
        return ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty];
    }

    public function test_the_last_piece_cannot_be_ordered_twice(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();

        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertStatus(409);

        $this->assertSame(1, DB::table('online_orders')->count());
        $this->assertSame(1.0, (float) DB::table('stock_reservations')->sum('qty'));
    }

    public function test_duplicate_lines_of_one_variant_are_summed(): void
    {
        DB::table('product_warehouse')->update(['qte' => 2]);

        $this->placeOrder($this->storeCustomer(), [$this->line(2), $this->line(2)])->assertStatus(409);

        $this->assertSame(0, DB::table('online_orders')->count());
    }

    public function test_storefront_shows_reserved_stock_as_unavailable(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();

        $product = $this->followingRedirects()->get("/online_store/product/{$this->item['product']}")->assertOk()->viewData('product');

        $this->assertSame(0.0, (float) $product->variants->firstWhere('id', $this->item['variant'])->stock);
    }

    public function test_cancelling_releases_the_reservation(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        $orderId = (int) DB::table('online_orders')->value('id');

        $this->signIn($this->owner());
        $this->patchJson("/api/store/orders/{$orderId}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame(0, DB::table('stock_reservations')->count());
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
    }

    public function test_confirm_consumes_the_reservation_and_deducts_stock(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        $orderId = (int) DB::table('online_orders')->value('id');

        $this->signIn($this->owner());
        $this->patchJson("/api/store/orders/{$orderId}", ['status' => 'confirmed'])->assertOk();

        $this->assertSame(0, DB::table('stock_reservations')->count());
        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_confirm_cannot_take_stock_reserved_by_another_order(): void
    {
        // An order placed before reservations existed (no hold of its own)…
        $legacy = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [$this->line() + ['price' => 349]]);
        // …and a new order that reserved the last piece.
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();

        $this->signIn($this->owner());
        $this->patchJson("/api/store/orders/{$legacy->id}", ['status' => 'confirmed'])->assertStatus(422);

        $this->assertSame(1.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_first_reserved_order_still_confirms_when_stock_fell_below_the_holds(): void
    {
        DB::table('product_warehouse')->update(['qte' => 2]);
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        [$first, $second] = DB::table('online_orders')->orderBy('id')->pluck('id')->all();
        // A branch (POS) sale took one of the held pieces.
        DB::table('product_warehouse')->update(['qte' => 1]);

        $this->signIn($this->owner());
        $this->patchJson("/api/store/orders/{$first}", ['status' => 'confirmed'])->assertOk();
        $this->patchJson("/api/store/orders/{$second}", ['status' => 'confirmed'])->assertStatus(422);

        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_expired_reservations_are_released_by_the_command(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        DB::table('stock_reservations')->update(['expires_at' => now()->subMinute()]);

        $this->artisan('store:release-expired-reservations')->assertSuccessful();

        $this->assertSame(0, DB::table('stock_reservations')->count());
    }

    public function test_paid_orders_keep_their_reservation_past_expiry(): void
    {
        $this->placeOrder($this->storeCustomer(), [$this->line()])->assertCreated();
        DB::table('stock_reservations')->update(['expires_at' => now()->subMinute()]);
        DB::table('online_orders')->update(['payment_status' => 'paid']);

        $this->artisan('store:release-expired-reservations')->assertSuccessful();

        $this->assertSame(1, DB::table('stock_reservations')->whereNull('expires_at')->count());
    }
}
