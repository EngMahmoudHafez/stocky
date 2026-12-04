<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\PaymentPurchase;
use App\Models\PaymentPurchaseReturns;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use Illuminate\Support\Facades\DB;

/**
 * Account balances were updated read-modify-write ("balance = <value read
 * earlier> ± amount"): two cashiers posting on the same account at the same
 * moment lost one of the two movements. Every balance write must now be an
 * atomic "balance = balance ± amount", with the same final numbers.
 */
class Phase4AccountBalanceTest extends FinanceTestCase
{
    private array $b;

    private int $bank;

    /** @var string[] UPDATE statements on accounts during the current request */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->signIn($this->owner());
        $this->bank = $this->account(1000);
        DB::listen(function ($query) {
            if (preg_match('/^update `accounts`/i', $query->sql)) {
                $this->writes[] = $query->sql;
            }
        });
    }

    /** Runs the request and asserts every balance write it made is atomic. */
    private function atomically(callable $request, int $expectedWrites = 1): void
    {
        $this->writes = [];
        $request();
        $this->assertCount($expectedWrites, $this->writes, implode("\n", $this->writes));
        foreach ($this->writes as $sql) {
            $this->assertMatchesRegularExpression('/^update `accounts` set `balance` = `balance` [+-] /', $sql);
        }
    }

    private function attrs(float $amount, array $extra = []): array
    {
        return $extra + ['user_id' => DB::table('users')->value('id'), 'date' => now()->toDateString(), 'Ref' => uniqid('P'),
            'montant' => $amount, 'change' => 0, 'payment_method_id' => $this->b['card'], 'account_id' => $this->bank];
    }

    private function provider(array $attrs = []): int
    {
        return DB::table('providers')->insertGetId($attrs + ['name' => 'مورد', 'code' => random_int(1000, 99999)]);
    }

    private function purchase(float $total, float $paid, array $attrs = []): int
    {
        return DB::table('purchases')->insertGetId($attrs + ['user_id' => DB::table('users')->value('id'), 'Ref' => uniqid('PR'),
            'date' => now()->toDateString(), 'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'],
            'GrandTotal' => $total, 'paid_amount' => $paid, 'statut' => 'ordered', 'payment_statut' => $paid > 0 ? 'partial' : 'unpaid']);
    }

    private function purchaseReturn(float $total, float $paid, array $attrs = []): int
    {
        return DB::table('purchase_returns')->insertGetId($attrs + ['user_id' => DB::table('users')->value('id'), 'Ref' => uniqid('RP'),
            'date' => now()->toDateString(), 'provider_id' => $this->provider(), 'warehouse_id' => $this->b['warehouse'],
            'GrandTotal' => $total, 'paid_amount' => $paid, 'statut' => 'pending', 'payment_statut' => $paid > 0 ? 'partial' : 'unpaid']);
    }

    private function body(float $amount, array $extra = []): array
    {
        return $extra + ['date' => now()->toDateString(), 'montant' => $amount, 'change' => 0,
            'payment_method_id' => $this->b['card'], 'account_id' => $this->bank, 'notes' => ''];
    }

    public function test_sale_payment_update_and_delete(): void
    {
        $saleId = $this->sale($this->b, [], ['GrandTotal' => 500, 'paid_amount' => 200]);
        $payment = PaymentSale::create($this->attrs(200, ['sale_id' => $saleId]));
        DB::table('accounts')->where('id', $this->bank)->increment('balance', 200);

        $this->atomically(fn () => $this->putJson("/api/payment_sale/{$payment->id}", $this->body(300, ['sale_id' => $saleId]))->assertOk(), 2);
        $this->assertEquals(1300, $this->balanceOf($this->bank));

        $this->atomically(fn () => $this->deleteJson("/api/payment_sale/{$payment->id}")->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_purchase_payment_create_update_delete(): void
    {
        $purchaseId = $this->purchase(500, 0);

        $this->atomically(fn () => $this->postJson('/api/payment_purchase', $this->body(200, ['purchase_id' => $purchaseId]))->assertOk());
        $this->assertEquals(800, $this->balanceOf($this->bank));
        $paymentId = (int) DB::table('payment_purchases')->where('purchase_id', $purchaseId)->value('id');

        $this->atomically(fn () => $this->putJson("/api/payment_purchase/{$paymentId}", $this->body(250, ['purchase_id' => $purchaseId]))->assertOk(), 2);
        $this->assertEquals(750, $this->balanceOf($this->bank));

        $this->atomically(fn () => $this->deleteJson("/api/payment_purchase/{$paymentId}")->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_purchase_return_refund_create_update_delete(): void
    {
        $returnId = $this->purchaseReturn(500, 0);

        $this->atomically(fn () => $this->postJson('/api/payment/returns_purchase', $this->body(200, ['purchase_return_id' => $returnId]))->assertOk());
        $this->assertEquals(1200, $this->balanceOf($this->bank));
        $paymentId = (int) DB::table('payment_purchase_returns')->where('purchase_return_id', $returnId)->value('id');

        $this->atomically(fn () => $this->putJson("/api/payment/returns_purchase/{$paymentId}", $this->body(150, ['purchase_return_id' => $returnId]))->assertOk(), 2);
        $this->assertEquals(1150, $this->balanceOf($this->bank));

        $this->atomically(fn () => $this->deleteJson("/api/payment/returns_purchase/{$paymentId}")->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_sale_return_refund_update_and_delete(): void
    {
        $returnId = $this->saleReturn($this->b, null, [], ['GrandTotal' => 300, 'paid_amount' => 100, 'statut' => 'pending']);
        $refund = PaymentSaleReturns::create($this->attrs(100, ['sale_return_id' => $returnId]));
        DB::table('accounts')->where('id', $this->bank)->decrement('balance', 100);

        $this->atomically(fn () => $this->putJson("/api/payment/returns_sale/{$refund->id}", $this->body(150, ['sale_return_id' => $returnId]))->assertOk(), 2);
        $this->assertEquals(850, $this->balanceOf($this->bank));

        $this->atomically(fn () => $this->deleteJson("/api/payment/returns_sale/{$refund->id}")->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_deleting_documents_with_payments(): void
    {
        $purchaseId = $this->purchase(500, 200);
        PaymentPurchase::create($this->attrs(200, ['purchase_id' => $purchaseId]));
        $this->atomically(fn () => $this->deleteJson("/api/purchases/{$purchaseId}")->assertOk());
        $this->assertEquals(1200, $this->balanceOf($this->bank));

        $returnId = $this->purchaseReturn(300, 100);
        PaymentPurchaseReturns::create($this->attrs(100, ['purchase_return_id' => $returnId]));
        $this->atomically(fn () => $this->deleteJson("/api/returns/purchase/{$returnId}")->assertOk());
        $this->assertEquals(1100, $this->balanceOf($this->bank));

        $saleReturnId = $this->saleReturn($this->b, null, [], ['GrandTotal' => 300, 'paid_amount' => 100, 'statut' => 'pending']);
        PaymentSaleReturns::create($this->attrs(100, ['sale_return_id' => $saleReturnId]));
        $this->atomically(fn () => $this->deleteJson("/api/returns/sale/{$saleReturnId}")->assertOk());
        $this->assertEquals(1200, $this->balanceOf($this->bank));

        $bulkReturnId = $this->saleReturn($this->b, null, [], ['GrandTotal' => 300, 'paid_amount' => 50, 'statut' => 'pending']);
        PaymentSaleReturns::create($this->attrs(50, ['sale_return_id' => $bulkReturnId]));
        $this->atomically(fn () => $this->postJson('/api/returns/sale/delete/by_selection', ['selectedIds' => [$bulkReturnId]])->assertOk());
        $this->assertEquals(1250, $this->balanceOf($this->bank));

        $saleId = $this->sale($this->b, [], ['GrandTotal' => 500, 'paid_amount' => 150, 'statut' => 'pending']);
        PaymentSale::create($this->attrs(150, ['sale_id' => $saleId]));
        $this->atomically(fn () => $this->deleteJson("/api/sales/{$saleId}")->assertOk());
        $this->assertEquals(1100, $this->balanceOf($this->bank));

        $bulkSaleId = $this->sale($this->b, [], ['GrandTotal' => 500, 'paid_amount' => 100, 'statut' => 'pending']);
        PaymentSale::create($this->attrs(100, ['sale_id' => $bulkSaleId]));
        $this->atomically(fn () => $this->postJson('/api/sales_delete_by_selection', ['selectedIds' => [$bulkSaleId]])->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_paying_supplier_dues(): void
    {
        $provider = $this->provider(['opening_balance' => 100]);
        $this->purchase(500, 0, ['provider_id' => $provider, 'statut' => 'received']);

        // Opening balance first (100), then the purchase (200): two writes.
        $this->atomically(fn () => $this->postJson('/api/pay_supplier_due', [
            'provider_id' => $provider, 'amount' => 300, 'account_id' => $this->bank, 'payment_method_id' => $this->b['card'], 'notes' => '',
        ])->assertOk(), 2);
        $this->assertEquals(700, $this->balanceOf($this->bank));

        $this->purchaseReturn(400, 0, ['provider_id' => $provider]);
        $this->atomically(fn () => $this->postJson('/api/pay_purchase_return_due', [
            'provider_id' => $provider, 'amount' => 250, 'account_id' => $this->bank, 'payment_method_id' => $this->b['card'], 'notes' => '',
        ])->assertOk());
        $this->assertEquals(950, $this->balanceOf($this->bank));
    }

    public function test_service_job_payments(): void
    {
        $job = DB::table('service_jobs')->insertGetId(['Ref' => 'SJ_1', 'client_id' => $this->b['client'], 'total_amount' => 1000, 'paid_amount' => 0]);

        $this->atomically(fn () => $this->postJson("/api/service_jobs/{$job}/payments", $this->body(300))->assertOk());
        $this->assertEquals(1300, $this->balanceOf($this->bank));
        $paymentId = (int) DB::table('service_job_payments')->where('service_job_id', $job)->value('id');

        $this->atomically(fn () => $this->putJson("/api/service_jobs/{$job}/payments/{$paymentId}", $this->body(200))->assertOk(), 2);
        $this->assertEquals(1200, $this->balanceOf($this->bank));

        $this->atomically(fn () => $this->deleteJson("/api/service_jobs/{$job}/payments/{$paymentId}")->assertOk());
        $this->assertEquals(1000, $this->balanceOf($this->bank));
    }

    public function test_two_payments_on_the_same_account_add_up_exactly(): void
    {
        $purchaseA = $this->purchase(1000, 0);
        $purchaseB = $this->purchase(1000, 0);

        $this->postJson('/api/payment_purchase', $this->body(123.45, ['purchase_id' => $purchaseA]))->assertOk();
        $this->postJson('/api/payment_purchase', $this->body(76.55, ['purchase_id' => $purchaseB]))->assertOk();

        $this->assertEquals(800, $this->balanceOf($this->bank));
    }

    /**
     * Lost update: another cashier's movement commits between this request
     * reading the balance and writing it. Simulated by moving the balance
     * right after the request reads the account row.
     */
    public function test_a_concurrent_movement_is_not_lost(): void
    {
        $purchaseId = $this->purchase(500, 0);
        $fired = false;
        DB::listen(function ($query) use (&$fired) {
            if (! $fired && preg_match('/^select .* from `accounts` where `accounts`.`id` = \? limit 1$/', $query->sql)) {
                $fired = true;
                DB::table('accounts')->where('id', $this->bank)->increment('balance', 1000);
            }
        });

        $this->postJson('/api/payment_purchase', $this->body(200, ['purchase_id' => $purchaseId]))->assertOk();
        if (! $fired) { // atomic code never reads the row: the other cashier simply commits after

            DB::table('accounts')->where('id', $this->bank)->increment('balance', 1000);
        }

        $this->assertEquals(1800, $this->balanceOf($this->bank));
    }
}
