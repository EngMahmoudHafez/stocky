<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\PaymentPurchase;
use App\Models\PaymentPurchaseReturns;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a payment (alone, or with its return) must fire the model's
 * delete event so the journal is reversed — a query-builder update of
 * deleted_at fires nothing — while account balances move exactly once.
 */
class WiringPaymentDeleteTest extends FinanceTestCase
{
    private array $b;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        DB::table('settings')->update(['auto_journal_enabled' => 1]);
        $this->signIn($this->owner());
        $this->bank = $this->account(1000);
    }

    private function posted(string $type, int $id): array
    {
        return DB::table('acc_journal_entry_lines as l')
            ->join('acc_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('acc_chart_of_accounts as c', 'c.id', '=', 'l.coa_id')
            ->where('j.reference_type', $type)->where('j.reference_id', $id)
            ->groupBy('c.code')
            ->selectRaw('c.code, ROUND(SUM(l.debit) - SUM(l.credit), 2) as net')
            ->pluck('net', 'code')->map(fn ($v) => (float) $v)->filter(fn ($v) => $v != 0.0)->all();
    }

    private function attrs(float $amount): array
    {
        return ['user_id' => DB::table('users')->value('id'), 'date' => now()->toDateString(), 'Ref' => uniqid('P'),
            'montant' => $amount, 'change' => 0, 'payment_method_id' => $this->b['card'], 'account_id' => $this->bank];
    }

    private function provider(): int
    {
        return DB::table('providers')->insertGetId(['name' => 'مورد', 'code' => random_int(1000, 99999)]);
    }

    private function purchase(float $total, float $paid): int
    {
        return DB::table('purchases')->insertGetId(['user_id' => DB::table('users')->value('id'), 'Ref' => uniqid('PR'),
            'date' => now()->toDateString(), 'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'],
            'GrandTotal' => $total, 'paid_amount' => $paid, 'statut' => 'received', 'payment_statut' => 'partial']);
    }

    private function purchaseReturn(float $total, float $paid): int
    {
        return DB::table('purchase_returns')->insertGetId(['user_id' => DB::table('users')->value('id'), 'Ref' => uniqid('RP'),
            'date' => now()->toDateString(), 'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'],
            'GrandTotal' => $total, 'paid_amount' => $paid, 'statut' => 'pending', 'payment_statut' => 'partial']);
    }

    public function test_deleting_a_sale_payment_reverses_its_journal(): void
    {
        $saleId = $this->sale($this->b, [], ['GrandTotal' => 500, 'paid_amount' => 200]);
        $payment = PaymentSale::create($this->attrs(200) + ['sale_id' => $saleId]);
        DB::table('accounts')->where('id', $this->bank)->increment('balance', 200);
        $this->assertNotSame([], $this->posted('payment_sale', $payment->id));

        $this->deleteJson("/api/payment_sale/{$payment->id}")->assertOk();

        $this->assertSoftDeleted('payment_sales', ['id' => $payment->id]);
        $this->assertSame([], $this->posted('payment_sale', $payment->id));
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_deleting_a_purchase_payment_reverses_its_journal(): void
    {
        $purchaseId = $this->purchase(500, 200);
        $payment = PaymentPurchase::create($this->attrs(200) + ['purchase_id' => $purchaseId]);
        DB::table('accounts')->where('id', $this->bank)->decrement('balance', 200);
        $this->assertNotSame([], $this->posted('payment_purchase', $payment->id));

        $this->deleteJson("/api/payment_purchase/{$payment->id}")->assertOk();

        $this->assertSame([], $this->posted('payment_purchase', $payment->id));
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_deleting_a_sale_return_refund_alone_or_with_its_return_reverses_the_journal(): void
    {
        $returnId = $this->saleReturn($this->b, null, [], ['GrandTotal' => 300, 'paid_amount' => 200, 'statut' => 'pending']);
        $first = PaymentSaleReturns::create($this->attrs(100) + ['sale_return_id' => $returnId]);
        $second = PaymentSaleReturns::create($this->attrs(100) + ['sale_return_id' => $returnId]);
        DB::table('accounts')->where('id', $this->bank)->decrement('balance', 200);

        $this->deleteJson("/api/payment/returns_sale/{$first->id}")->assertOk();
        $this->assertSame([], $this->posted('payment_sale_return', $first->id));
        $this->assertEquals(900, $this->balanceOf($this->bank));

        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertSoftDeleted('payment_sale_returns', ['id' => $second->id]);
        $this->assertSame([], $this->posted('payment_sale_return', $second->id));
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_bulk_deleting_sale_returns_reverses_their_refunds(): void
    {
        $returnId = $this->saleReturn($this->b, null, [], ['GrandTotal' => 300, 'paid_amount' => 100, 'statut' => 'pending']);
        $refund = PaymentSaleReturns::create($this->attrs(100) + ['sale_return_id' => $returnId]);
        DB::table('accounts')->where('id', $this->bank)->decrement('balance', 100);

        $this->postJson('/api/returns/sale/delete/by_selection', ['selectedIds' => [$returnId]])->assertOk();

        $this->assertSame([], $this->posted('payment_sale_return', $refund->id));
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_deleting_a_purchase_return_refund_alone_or_with_its_return_reverses_the_journal(): void
    {
        $returnId = $this->purchaseReturn(300, 200);
        $first = PaymentPurchaseReturns::create($this->attrs(100) + ['purchase_return_id' => $returnId]);
        $second = PaymentPurchaseReturns::create($this->attrs(100) + ['purchase_return_id' => $returnId]);
        DB::table('accounts')->where('id', $this->bank)->increment('balance', 200);

        $this->deleteJson("/api/payment/returns_purchase/{$first->id}")->assertOk();
        $this->assertSame([], $this->posted('payment_purchase_return', $first->id));
        $this->assertEquals(1100, $this->balanceOf($this->bank));

        $this->deleteJson("/api/returns/purchase/{$returnId}")->assertOk();
        $this->assertSoftDeleted('payment_purchase_returns', ['id' => $second->id]);
        $this->assertSame([], $this->posted('payment_purchase_return', $second->id));
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }
}
