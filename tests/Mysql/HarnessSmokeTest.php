<?php

declare(strict_types=1);

namespace Tests\Mysql;

/** Proves the MySQL harness: a real sale through the API moves real stock. */
class HarnessSmokeTest extends MysqlTestCase
{
    public function test_a_completed_sale_deducts_stock(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $this->signIn($this->owner());

        $this->postJson('/api/sales', [
            'date' => now()->toDateString(), 'client_id' => $b['client'], 'warehouse_id' => $b['warehouse'],
            'statut' => 'completed', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0,
            'discount_Method' => '2', 'shipping' => 0, 'GrandTotal' => 698,
            'details' => [[
                'product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'product_type' => 'is_variant',
                'quantity' => 2, 'sale_unit_id' => $b['unit'], 'Unit_price' => 349, 'Net_price' => 349,
                'discount' => 0, 'discount_Method' => '2', 'DiscountNet' => 0, 'taxe' => 0, 'tax_percent' => 0,
                'tax_method' => '1', 'subtotal' => 698, 'serial_numbers' => [], 'batches' => [],
            ]],
            'payment' => ['status' => 'pending'], 'payments' => [], 'amount' => 0, 'change' => 0,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame(3.0, $this->stockOf($item['product'], $item['variant'], $b['warehouse']));
        $this->assertDatabaseHas('sales', ['GrandTotal' => 698, 'payment_statut' => 'unpaid']);
    }
}
