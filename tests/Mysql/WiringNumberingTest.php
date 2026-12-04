<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * Every document/payment number comes from the locked counter
 * (document_sequences) and skips numbers already used. The old code took
 * "newest row by id + 1", which hands out a used number as soon as the
 * newest row is not the highest one (imports, online orders, two users).
 */
class WiringNumberingTest extends MysqlTestCase
{
    use SalesPosHelpers;
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 50);
        $this->signIn($this->owner());
    }

    private function legacySale(string $ref): int
    {
        return DB::table('sales')->insertGetId([
            'user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref, 'client_id' => $this->b['client'],
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'payment_statut' => 'paid', 'statut' => 'completed',
        ]);
    }

    private function legacyReturn(string $ref, ?int $saleId = null, array $attrs = []): int
    {
        return DB::table('sale_returns')->insertGetId($attrs + [
            'user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref, 'client_id' => $this->b['client'],
            'sale_id' => $saleId, 'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'payment_statut' => 'paid', 'statut' => 'received',
        ]);
    }

    private function provider(): int
    {
        return DB::table('providers')->insertGetId(['name' => 'مورد', 'code' => random_int(1000, 99999)]);
    }

    public function test_sale_return_numbers_skip_a_number_already_used(): void
    {
        // The newest row (by id) is not the highest number.
        $this->legacyReturn('RT_0002');
        $this->legacyReturn('RT_0001');
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();

        $this->postJson('/api/returns/sale', [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $this->lastSaleId(),
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349,
            'details' => [$this->line($this->item, $this->b['unit'], 1) + ['imei_number' => null, 'no_unit' => 1]],
        ])->assertOk();

        $this->assertSame('RT_0003', DB::table('sale_returns')->latest('id')->value('Ref'));
    }

    public function test_purchase_and_purchase_return_numbers_skip_used_ones(): void
    {
        DB::table('purchases')->insert(['user_id' => auth()->id(), 'Ref' => 'PR_0002', 'date' => now()->toDateString(), 'provider_id' => $this->provider(),
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'received', 'payment_statut' => 'paid']);
        DB::table('purchases')->insert(['user_id' => auth()->id(), 'Ref' => 'PR_0001', 'date' => now()->toDateString(), 'provider_id' => $this->provider(),
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'received', 'payment_statut' => 'paid']);
        $this->assertSame('PR_0003', app(\App\Http\Controllers\PurchasesController::class)->getNumberOrder());

        DB::table('purchase_returns')->insert(['user_id' => auth()->id(), 'Ref' => 'RT_0005', 'date' => now()->toDateString(), 'provider_id' => $this->provider(),
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'completed', 'payment_statut' => 'paid']);
        DB::table('purchase_returns')->insert(['user_id' => auth()->id(), 'Ref' => 'RT_0004', 'date' => now()->toDateString(), 'provider_id' => $this->provider(),
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'completed', 'payment_statut' => 'paid']);
        $this->assertSame('RT_0006', app(\App\Http\Controllers\PurchasesReturnController::class)->getNumberOrder());
    }

    public function test_refund_numbers_skip_used_ones_and_the_display_route_only_peeks(): void
    {
        $returnId = $this->legacyReturn('RT_0001', null, ['GrandTotal' => 500, 'payment_statut' => 'unpaid']);
        foreach (['INV/RT_1112', 'INV/RT_1111'] as $ref) {
            DB::table('payment_sale_returns')->insert(['user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref,
                'sale_return_id' => $returnId, 'montant' => 0, 'change' => 0, 'payment_method_id' => $this->b['card']]);
        }

        $peek = $this->getJson('/api/payment/returns_sale/Number/order')->assertOk()->getContent();
        $this->assertSame($peek, $this->getJson('/api/payment/returns_sale/Number/order')->getContent());
        $this->assertSame('INV/RT_1113', $peek);

        $this->postJson('/api/payment/returns_sale', [
            'sale_return_id' => $returnId, 'date' => now()->toDateString(), 'montant' => 100, 'change' => 0,
            'payment_method_id' => $this->b['card'], 'account_id' => $this->bankAccount(1000), 'notes' => '',
        ])->assertOk();
        $this->assertSame('INV/RT_1113', DB::table('payment_sale_returns')->latest('id')->value('Ref'));
    }

    public function test_supplier_payment_numbers_skip_used_ones(): void
    {
        $purchase = DB::table('purchases')->insertGetId(['user_id' => auth()->id(), 'Ref' => 'PR_0001', 'date' => now()->toDateString(),
            'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'received', 'payment_statut' => 'paid']);
        foreach (['INV/PR_1112', 'INV/PR_1111'] as $ref) {
            DB::table('payment_purchases')->insert(['user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref,
                'purchase_id' => $purchase, 'montant' => 0, 'change' => 0, 'payment_method_id' => $this->b['card']]);
        }
        $this->assertSame('INV/PR_1113', app(\App\Http\Controllers\PaymentPurchasesController::class)->getNumberOrder());

        $return = DB::table('purchase_returns')->insertGetId(['user_id' => auth()->id(), 'Ref' => 'RT_0001', 'date' => now()->toDateString(),
            'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'statut' => 'completed', 'payment_statut' => 'paid']);
        foreach (['INV/RT_1120', 'INV/RT_1119'] as $ref) {
            DB::table('payment_purchase_returns')->insert(['user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref,
                'purchase_return_id' => $return, 'montant' => 0, 'change' => 0, 'payment_method_id' => $this->b['card']]);
        }
        $this->assertSame('INV/RT_1121', app(\App\Http\Controllers\PaymentPurchaseReturnsController::class)->getNumberOrder());
    }

    public function test_an_online_order_and_its_sale_share_the_locked_series(): void
    {
        $this->storeSettings([$this->b['warehouse']]);
        $this->legacySale('SL_0002');
        $this->legacySale('SL_0001');
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1, 'price' => 349],
        ], ['payment_status' => 'paid']);

        $this->patchJson("/api/store/orders/{$order->id}", ['status' => 'confirmed'])->assertOk();

        $saleId = (int) DB::table('online_orders')->where('id', $order->id)->value('sale_id');
        $this->assertSame('SL_0003', DB::table('sales')->where('id', $saleId)->value('Ref'));
        $this->assertDatabaseHas('document_sequences', ['name' => 'sale:SL', 'last_value' => 3]);
        $this->assertSame('INV/SL_1111', DB::table('payment_sales')->where('sale_id', $saleId)->value('Ref'));
        $this->assertSame('SL_0004', app(\App\Http\Controllers\SalesController::class)->getNumberOrder());
    }

    public function test_online_order_refs_come_from_a_daily_counter(): void
    {
        $prefix = 'SO-'.now()->format('Ymd').'-';
        $first = $this->pendingOrder($this->b['client'], $this->b['warehouse'], []);
        $second = $this->pendingOrder($this->b['client'], $this->b['warehouse'], []);

        $this->assertStringStartsWith($prefix, $first->ref);
        $this->assertSame((int) substr($first->ref, -4) + 1, (int) substr($second->ref, -4));
        $this->assertDatabaseHas('document_sequences', ['name' => 'online_order:'.rtrim($prefix, '-')]);
    }
}
