<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Task 7: invoice and payment numbers come from a locked counter and sales.Ref is unique. */
class SalesNumberingTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 50);
        $this->signIn($this->owner());
    }

    private function legacySale(string $ref): void
    {
        DB::table('sales')->insert([
            'user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => $ref, 'client_id' => $this->b['client'],
            'warehouse_id' => $this->b['warehouse'], 'GrandTotal' => 0, 'payment_statut' => 'paid', 'statut' => 'completed',
        ]);
    }

    private function sell(): string
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();

        return (string) DB::table('sales')->where('id', $this->lastSaleId())->value('Ref');
    }

    public function test_invoice_numbers_continue_from_existing_refs_and_skip_used_ones(): void
    {
        $this->legacySale('SL_0041');

        $this->assertSame('SL_0042', $this->sell());
        $this->assertSame('SL_0043', $this->sell());

        // Another code path (e.g. online orders) used the next number meanwhile.
        $this->legacySale('SL_0044');
        $this->assertSame('SL_0045', $this->sell());
        $this->assertDatabaseHas('document_sequences', ['name' => 'sale:SL', 'last_value' => 45]);
    }

    public function test_sales_ref_is_unique_in_the_database(): void
    {
        $this->assertTrue(collect(Schema::getIndexes('sales'))->contains(fn ($i) => $i['name'] === 'sales_ref_unique' && $i['unique']));

        $this->legacySale('SL_0100');
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->legacySale('SL_0100');
    }

    public function test_payment_numbers_are_distinct_and_the_display_route_does_not_use_one_up(): void
    {
        $peek1 = $this->getJson('/api/payment_sale_get_number')->assertOk()->getContent();
        $peek2 = $this->getJson('/api/payment_sale_get_number')->assertOk()->getContent();
        $this->assertSame($peek1, $peek2);

        $account = $this->bankAccount();
        foreach ([1, 2] as $i) {
            $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349,
                [$this->cardPayment($this->b, 349, $account)]))->assertOk();
        }

        $refs = DB::table('payment_sales')->orderBy('id')->pluck('Ref')->all();
        $this->assertSame(['INV/SL_1111', 'INV/SL_1112'], $refs);
        $this->assertSame('INV/SL_1111', $peek1);
    }
}
