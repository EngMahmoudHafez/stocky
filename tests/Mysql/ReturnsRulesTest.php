<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 3: returnable quantity, prorated return totals, refund cap and loyalty reversal. */
class ReturnsRulesTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $this->signIn($this->owner());
    }

    /** A completed sale of $qty pieces at 349 with an optional fixed order discount. */
    private function sale(float $qty, float $discount = 0): int
    {
        $total = $qty * 349 - $discount;
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], $qty)], $total, ['discount' => $discount]))->assertOk();

        return $this->lastSaleId();
    }

    private function returnPayload(int $saleId, float $qty, float $clientTotal, array $line = []): array
    {
        return [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => $clientTotal,
            'details' => [$line + $this->line($this->item, $this->b['unit'], $qty) + ['imei_number' => null, 'no_unit' => 1]],
        ];
    }

    public function test_cannot_return_more_than_sold_minus_already_returned(): void
    {
        $saleId = $this->sale(2);

        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 3, 1047))->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 349))->assertOk();
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 2, 698))->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 349))->assertOk();

        $this->assertSame(10.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_return_total_prorates_the_order_discount_and_ignores_client_prices(): void
    {
        $saleId = $this->sale(2, 98); // 698 − 98 = 600

        $response = $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 1000, ['Unit_price' => 1000, 'subtotal' => 1000]))->assertOk();

        $response->assertJson(['success' => true, 'GrandTotal' => 300]);
        $this->assertDatabaseHas('sale_returns', ['sale_id' => $saleId, 'GrandTotal' => 300]);
        $this->assertDatabaseHas('sale_return_details', ['total' => 349]);
    }

    public function test_create_sell_return_offers_only_what_is_left(): void
    {
        $saleId = $this->sale(3);
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 349))->assertOk();

        $this->getJson("/api/returns/sale/create_sell_return/{$saleId}")->assertOk()->assertJsonPath('details.0.sale_quantity', 2);
    }

    public function test_points_earned_on_returned_items_are_taken_back_and_restored_on_delete(): void
    {
        DB::table('products')->where('id', $this->item['product'])->update(['points' => 5]);
        DB::table('clients')->where('id', $this->b['client'])->update(['is_royalty_eligible' => 1, 'points' => 0]);
        $saleId = $this->sale(2);
        $this->assertSame(10.0, (float) DB::table('clients')->where('id', $this->b['client'])->value('points'));

        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 349))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');

        $this->assertSame(5.0, (float) DB::table('clients')->where('id', $this->b['client'])->value('points'));
        $this->assertDatabaseHas('sale_returns', ['id' => $returnId, 'points_reversed' => 5]);

        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertSame(10.0, (float) DB::table('clients')->where('id', $this->b['client'])->value('points'));
    }

    public function test_refund_is_capped_at_what_the_return_still_owes(): void
    {
        $saleId = $this->sale(1);
        $this->postJson('/api/returns/sale', $this->returnPayload($saleId, 1, 349))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $refund = fn (float $amount) => $this->postJson('/api/payment/returns_sale', [
            'sale_return_id' => $returnId, 'date' => now()->toDateString(), 'montant' => $amount, 'change' => 0,
            'payment_method_id' => $this->b['card'], 'account_id' => $this->bankAccount(1000), 'notes' => '',
        ]);

        $refund(400)->assertStatus(422)->assertJsonValidationErrors('montant');
        $refund(300)->assertOk();
        $refund(49.01)->assertStatus(422);
        $refund(49)->assertOk();

        $this->assertDatabaseHas('sale_returns', ['id' => $returnId, 'paid_amount' => 349, 'payment_statut' => 'paid']);
    }
}
