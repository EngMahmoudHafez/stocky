<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\StockReservationService;
use Illuminate\Support\Facades\DB;

/**
 * Pending online orders reserve stock (stock_reservations). Branch sales and
 * POS used to sell against plain qte, so a cashier could sell the pieces an
 * online customer was promised. Without overselling, a sale may only take
 * qte − active reservations of that warehouse.
 */
class Phase4PosReservationTest extends MysqlTestCase
{
    use SalesPosHelpers;
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->storeSettings([$this->b['warehouse']]);
        $this->signIn($this->owner());
    }

    /** A pending online order holding $qty pieces in the branch warehouse. */
    private function reserve(float $qty, array $attrs = []): int
    {
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => $qty, 'price' => 349],
        ]);
        DB::table('stock_reservations')->insert($attrs + [
            'online_order_id' => $order->id, 'warehouse_id' => $this->b['warehouse'], 'product_id' => $this->item['product'],
            'product_variant_id' => $this->item['variant'], 'qty' => $qty, 'expires_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) $order->id;
    }

    private function posSale(float $qty)
    {
        $total = 349 * $qty;

        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], $qty)], $total, [$this->cardPayment($this->b, $total)]));
    }

    private function stock(): float
    {
        return $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']);
    }

    public function test_pos_cannot_sell_reserved_pieces(): void
    {
        $this->withHeader('X-Locale', 'ar');
        $this->reserve(3);

        $response = $this->posSale(3)->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->assertStringContainsString('الكمية غير متاحة', $response->json('errors.stock.0'));
        $this->assertStringContainsString('محجوز', $response->json('errors.stock.0'));
        $this->assertSame(5.0, $this->stock());

        $this->posSale(2)->assertOk();
        $this->assertSame(3.0, $this->stock());
    }

    public function test_released_reservation_frees_the_stock(): void
    {
        $order = $this->reserve(3);
        $this->posSale(3)->assertStatus(422);

        DB::table('stock_reservations')->where('online_order_id', $order)->delete();

        $this->posSale(3)->assertOk();
        $this->assertSame(2.0, $this->stock());
    }

    public function test_expired_reservation_does_not_block(): void
    {
        $this->reserve(3, ['expires_at' => now()->subMinute()]);

        $this->posSale(4)->assertOk();
    }

    public function test_reservation_in_another_warehouse_does_not_block(): void
    {
        DB::table('product_warehouse')->insert(['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'warehouse_id' => $this->b['other'], 'qte' => 5, 'manage_stock' => 1]);
        $this->reserve(5, ['warehouse_id' => $this->b['other']]);

        $this->posSale(5)->assertOk();
    }

    public function test_branch_sale_invoice_respects_reservations(): void
    {
        $this->reserve(3);

        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 3)], 1047))
            ->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))->assertOk();
        $this->assertSame(3.0, $this->stock());
    }

    public function test_overselling_on_keeps_the_old_behaviour(): void
    {
        DB::table('pos_settings')->update(['allow_overselling' => 1]);
        $this->reserve(3);

        $this->posSale(4)->assertOk();
        $this->assertSame(1.0, $this->stock());
    }

    public function test_returns_and_sale_deletes_are_not_blocked_by_reservations(): void
    {
        $this->posSale(2)->assertOk();
        $saleId = $this->lastSaleId();
        $this->reserve(3); // the remaining 3 are now promised online

        $this->deleteJson("/api/sales/{$saleId}")->assertOk();
        $this->assertSame(5.0, $this->stock());
    }

    public function test_pos_product_list_and_changes_show_available_quantity(): void
    {
        $this->reserve(3);

        $products = $this->getJson("/api/pos/get_products_pos?warehouse_id={$this->b['warehouse']}&stock=1&product_service=0&product_combo=0")
            ->assertOk()->json('products');
        $row = collect($products)->firstWhere('product_variant_id', $this->item['variant']);
        $this->assertEquals(2, $row['qte']);
        $this->assertEquals(2, $row['qte_sale']);

        $changes = $this->getJson("/api/pos/get_products_pos_changes?warehouse_id={$this->b['warehouse']}")->assertOk()->json('products');
        $row = collect($changes)->firstWhere('product_variant_id', $this->item['variant']);
        $this->assertEquals(2, $row['qte']);
    }

    public function test_changes_endpoint_reports_reserve_and_release(): void
    {
        $changes = function () {
            $since = now()->subMinutes(5)->toIso8601String();

            return collect($this->getJson('/api/pos/get_products_pos_changes?warehouse_id='.$this->b['warehouse'].'&since='.urlencode($since))
                ->assertOk()->json('products'))->firstWhere('product_variant_id', $this->item['variant']);
        };
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 3, 'price' => 349],
        ]);
        $service = app(StockReservationService::class);
        DB::table('product_warehouse')->update(['updated_at' => now()->subHour()]);
        $this->assertNull($changes());

        DB::transaction(fn () => $service->reserve($order, [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 3]],
            [$this->b['warehouse']], $this->b['warehouse'], null));
        $this->assertEquals(2, $changes()['qte']);

        DB::table('product_warehouse')->update(['updated_at' => now()->subHour()]);
        $service->release((int) $order->id);
        $this->assertEquals(5, $changes()['qte']);
    }

    public function test_draft_sale_shows_available_quantity(): void
    {
        $this->reserve(3);
        $draft = DB::table('draft_sales')->insertGetId(['user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => 'DR_1',
            'client_id' => $this->b['client'], 'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 349]);
        DB::table('draft_sale_details')->insert(['date' => now()->toDateString(), 'draft_sale_id' => $draft, 'product_id' => $this->item['product'],
            'product_variant_id' => $this->item['variant'], 'sale_unit_id' => $this->b['unit'], 'price' => 349, 'total' => 349, 'quantity' => 1]);

        $details = $this->getJson("/api/pos/data_draft_convert_sale/{$draft}")->assertOk()->json('details');

        $this->assertEquals(2, $details[0]['current']);
    }
}
