<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 8: a quotation can be converted to a sale only once. */
class SalesQuotationConversionTest extends MysqlTestCase
{
    use SalesPosHelpers;

    public function test_second_conversion_is_refused(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 10);
        $this->signIn($this->owner());
        $quotation = DB::table('quotations')->insertGetId([
            'user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => 'QT_0001', 'client_id' => $b['client'],
            'warehouse_id' => $b['warehouse'], 'GrandTotal' => 349, 'statut' => 'sent',
        ]);
        $payload = $this->salePayload($b, [$this->line($item, $b['unit'], 1)], 349, ['quotation_id' => $quotation]);

        $this->getJson("/api/convert_to_sale_data/{$quotation}")->assertOk();
        $this->postJson('/api/sales', $payload)->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertDatabaseHas('quotations', ['id' => $quotation, 'converted_sale_id' => $saleId]);

        $this->postJson('/api/sales', $payload)->assertStatus(422)->assertJsonValidationErrors('quotation_id');
        $this->getJson("/api/convert_to_sale_data/{$quotation}")->assertStatus(422);
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(9.0, $this->stockOf($item['product'], $item['variant'], $b['warehouse']));
    }
}
