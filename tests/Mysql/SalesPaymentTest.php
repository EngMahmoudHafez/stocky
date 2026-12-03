<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 9: adding a payment to a sale — locked, capped at what is due, idempotent. */
class SalesPaymentTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private int $saleId;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->signIn($this->owner());
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($item, $this->b['unit'], 1)], 349))->assertOk();
        $this->saleId = $this->lastSaleId();
        $this->account = $this->bankAccount();
    }

    private function pay(array $lines, array $extra = [])
    {
        return $this->postJson('/api/payment_sale', $extra + [
            'sale_id' => $this->saleId, 'date' => now()->toDateString(), 'notes' => '',
            'payments' => array_map(fn ($amount) => ['montant' => $amount, 'payment_method_id' => $this->b['card'], 'account_id' => $this->account], $lines),
        ]);
    }

    public function test_a_single_overpayment_records_only_the_due_amount_as_paid(): void
    {
        $this->pay([400])->assertOk();

        $this->assertDatabaseHas('payment_sales', ['sale_id' => $this->saleId, 'montant' => 349, 'change' => 51]);
        $this->assertDatabaseHas('sales', ['id' => $this->saleId, 'paid_amount' => 349, 'payment_statut' => 'paid']);
        $this->assertSame(349.0, (float) DB::table('accounts')->where('id', $this->account)->value('balance'));
    }

    public function test_paying_more_than_due_with_several_lines_or_paying_a_paid_sale_is_refused(): void
    {
        $this->pay([200, 200])->assertStatus(422)->assertJsonValidationErrors('montant');
        $this->pay([349])->assertOk();
        $this->pay([10])->assertStatus(422)->assertJsonValidationErrors('montant');

        $this->assertDatabaseHas('sales', ['id' => $this->saleId, 'paid_amount' => 349]);
        $this->assertSame(1, DB::table('payment_sales')->count());
    }

    public function test_the_same_request_sent_twice_records_one_payment(): void
    {
        $this->pay([100], ['request_uuid' => 'a7b1c9d2-0000-4000-8000-000000000001'])->assertOk();
        $this->pay([100], ['request_uuid' => 'a7b1c9d2-0000-4000-8000-000000000001'])->assertOk();

        $this->assertSame(1, DB::table('payment_sales')->count());
        $this->assertDatabaseHas('sales', ['id' => $this->saleId, 'paid_amount' => 100, 'payment_statut' => 'partial']);
    }
}
