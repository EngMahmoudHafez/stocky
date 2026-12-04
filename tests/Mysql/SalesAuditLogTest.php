<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Services\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Phase 4 – W2-A: every sensitive operation leaves one row in audit_logs («سجل العمليات»). */
class SalesAuditLogTest extends MysqlTestCase
{
    use InventoryHelpers;
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        AuditLog::reset();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
    }

    private function rows(string $action)
    {
        return DB::table('audit_logs')->where('action', $action)->get();
    }

    private function one(string $action): object
    {
        $rows = $this->rows($action);
        $this->assertCount(1, $rows, "expected one {$action} row");

        return $rows->first();
    }

    private function sale(float $qty = 2, float $price = 349): int
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], $qty, $price)], $qty * $price))->assertOk();

        return $this->lastSaleId();
    }

    public function test_sale_edit_delete_and_manual_price_are_recorded(): void
    {
        $owner = $this->signIn($this->owner());

        $saleId = $this->sale(2, 300); // catalogue price is 349
        $override = $this->one('sale.price_override');
        $this->assertSame($saleId, (int) $override->subject_id);
        $this->assertSame((int) $owner->id, (int) $override->user_id);
        $this->assertSame($this->b['warehouse'], (int) $override->warehouse_id);
        $this->assertEquals(300, json_decode($override->meta, true)['lines'][0]['price']);

        $this->sale(1); // catalogue price: no override row
        $this->assertCount(1, $this->rows('sale.price_override'));

        $detailId = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300) + ['id' => $detailId]], 300))->assertOk();
        $update = $this->one('sale.update');
        $this->assertEquals(600, json_decode($update->before, true)['GrandTotal']);
        $this->assertEquals(300, json_decode($update->after, true)['GrandTotal']);

        $ref = DB::table('sales')->where('id', $saleId)->value('Ref');
        $this->deleteJson("/api/sales/{$saleId}")->assertOk();
        $delete = $this->one('sale.delete');
        $this->assertSame($ref, $delete->ref);
        $this->assertSame($saleId, (int) $delete->subject_id);
    }

    public function test_pos_manual_price_is_recorded(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 320)], 320,
            [$this->cardPayment($this->b, 320)]))->assertOk();

        $this->assertSame($this->lastSaleId(), (int) $this->one('sale.price_override')->subject_id);
    }

    public function test_return_create_update_delete_and_payment_deletes_are_recorded(): void
    {
        $this->signIn($this->owner());
        $saleId = $this->sale(3);

        $payload = fn (float $qty, array $line = []) => [
            'date' => now()->toDateString(), 'client_id' => $this->b['client'], 'sale_id' => $saleId,
            'warehouse_id' => $this->b['warehouse'], 'statut' => 'received', 'notes' => '', 'tax_rate' => 0,
            'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => $qty * 349,
            'details' => [$line + $this->line($this->item, $this->b['unit'], $qty) + ['imei_number' => null, 'no_unit' => 1]],
        ];
        $this->postJson('/api/returns/sale', $payload(2))->assertOk();
        $returnId = (int) DB::table('sale_returns')->max('id');
        $this->assertSame($returnId, (int) $this->one('sale_return.create')->subject_id);

        $detail = (int) DB::table('sale_return_details')->where('sale_return_id', $returnId)->value('id');
        $this->putJson("/api/returns/sale/{$returnId}", $payload(1, ['id' => $detail]))->assertOk();
        $this->assertEquals(349, json_decode($this->one('sale_return.update')->after, true)['GrandTotal']);

        $attrs = ['user_id' => auth()->id(), 'date' => now()->toDateString(), 'change' => 0, 'payment_method_id' => $this->b['card'], 'account_id' => $this->bankAccount(1000)];
        $refund = PaymentSaleReturns::create($attrs + ['Ref' => uniqid('R'), 'montant' => 100, 'sale_return_id' => $returnId]);
        $this->deleteJson("/api/payment/returns_sale/{$refund->id}")->assertOk();
        $this->assertEquals(100, json_decode($this->one('payment_sale_return.delete')->before, true)['montant']);

        $payment = PaymentSale::create($attrs + ['Ref' => uniqid('P'), 'montant' => 200, 'sale_id' => $saleId]);
        $this->deleteJson("/api/payment_sale/{$payment->id}")->assertOk();
        $row = $this->one('payment_sale.delete');
        $this->assertSame($payment->id, (int) $row->subject_id);
        $this->assertSame($this->b['warehouse'], (int) $row->warehouse_id);

        $this->deleteJson("/api/returns/sale/{$returnId}")->assertOk();
        $this->assertSame($returnId, (int) $this->one('sale_return.delete')->subject_id);
    }

    public function test_adjustment_and_damage_create_and_delete_are_recorded(): void
    {
        $this->signIn($this->owner());
        $line = ['id' => 0, 'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'quantity' => 2];

        $this->postJson('/api/adjustments', ['warehouse_id' => $this->b['warehouse'], 'date' => now()->toDateString(), 'notes' => 'جرد', 'details' => [$line + ['type' => 'add']]])->assertOk();
        $adjustment = (int) DB::table('adjustments')->max('id');
        $this->assertSame($this->b['warehouse'], (int) $this->one('adjustment.create')->warehouse_id);
        $this->deleteJson("/api/adjustments/{$adjustment}")->assertOk();
        $this->assertSame($adjustment, (int) $this->one('adjustment.delete')->subject_id);

        $this->postJson('/api/damages', ['warehouse_id' => $this->b['warehouse'], 'date' => now()->toDateString(), 'notes' => 'تلف', 'details' => [$line]])->assertOk();
        $damage = (int) DB::table('damages')->max('id');
        $this->assertSame($damage, (int) $this->one('damage.create')->subject_id);
        $this->deleteJson("/api/damages/{$damage}")->assertOk();
        $this->assertSame($damage, (int) $this->one('damage.delete')->subject_id);
    }

    public function test_transfer_resolution_is_recorded(): void
    {
        DB::table('product_warehouse')->insert(['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'warehouse_id' => $this->b['other'], 'qte' => 0, 'manage_stock' => 1]);
        $this->signIn($this->owner(['transfer_receive']));
        $id = $this->postJson('/api/transfers', ['transfer' => [
            'date' => now()->toDateString(), 'from_warehouse' => $this->b['warehouse'], 'to_warehouse' => $this->b['other'],
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'statut' => 'completed', 'notes' => '',
        ], 'GrandTotal' => 300, 'details' => [[
            'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'purchase_unit_id' => $this->b['unit'],
            'quantity' => 2, 'Unit_cost' => 150, 'tax_percent' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_Method' => '2', 'subtotal' => 300,
        ]]])->assertOk()->json('id');
        $this->postJson("/api/transfers/{$id}/approve")->assertOk();
        $version = fn () => (int) DB::table('transfers')->where('id', $id)->value('receipt_version');
        $this->postJson("/api/transfers/{$id}/receive", ['action' => 'reject', 'notes' => 'غلط', 'request_id' => (string) Str::uuid(), 'version' => $version()])->assertOk();
        $detail = (int) DB::table('transfer_details')->where('transfer_id', $id)->value('id');

        $this->postJson("/api/transfers/{$id}/resolve", ['request_id' => (string) Str::uuid(), 'version' => $version(),
            'lines' => [['detail_id' => $detail, 'resolution' => 'return']]])->assertOk();

        $row = $this->one('transfer.resolve');
        $this->assertSame($id, (int) $row->subject_id);
        $this->assertSame($this->b['warehouse'], (int) $row->warehouse_id);
        $this->assertSame('return', json_decode($row->meta, true)['lines'][0]['resolution']);
    }

    public function test_bulk_price_apply_is_recorded(): void
    {
        $this->signIn($this->owner());
        $category = DB::table('categories')->insertGetId(['name' => 'بناطيل', 'code' => 'JN']);
        $v = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3, 300, ['category_id' => $category]);

        $this->postJson('/api/product_tools/bulk_prices/apply', ['category_id' => $category, 'price' => ['mode' => 'set', 'value' => 250],
            'cost' => ['mode' => 'keep'], 'rounding' => 'none', 'keys' => ["v:{$v['variant']}"]])->assertOk();

        $row = $this->one('product.bulk_price');
        $this->assertEquals(300, json_decode($row->before, true)[0]['price']);
        $this->assertEquals(250, json_decode($row->after, true)[0]['price']);
    }

    public function test_role_changes_and_user_activation_are_recorded(): void
    {
        $owner = $this->signIn($this->owner());

        $this->postJson('/api/roles', ['role' => ['name' => 'كاشير', 'description' => ''], 'permissions' => ['Sales_pos']])->assertOk();
        $roleId = (int) DB::table('roles')->max('id');
        $this->assertSame($roleId, (int) $this->one('role.create')->subject_id);

        $this->putJson("/api/roles/{$roleId}", ['role' => ['name' => 'كاشير', 'description' => ''], 'permissions' => ['Sales_pos', 'Sales_add']])->assertOk();
        $meta = json_decode($this->one('role.update')->meta, true);
        $this->assertSame(['Sales_add'], $meta['added']);
        $this->assertSame([], $meta['removed']);

        $this->deleteJson("/api/roles/{$roleId}")->assertOk();
        $this->assertSame('كاشير', json_decode($this->one('role.delete')->before, true)['name']);

        $other = $this->userWith(['Sales_pos']);
        $this->putJson("/api/users_switch_activated/{$other->id}", ['id' => $other->id, 'statut' => 0])->assertOk();
        $row = $this->one('user.deactivate');
        $this->assertSame((int) $other->id, (int) $row->subject_id);
        $this->assertSame((int) $owner->id, (int) $row->user_id);
        $this->putJson("/api/users_switch_activated/{$other->id}", ['id' => $other->id, 'statut' => 1])->assertOk();
        $this->one('user.activate');
    }

    public function test_an_audit_failure_never_breaks_the_operation(): void
    {
        $this->signIn($this->owner());
        Log::spy();
        DB::connection()->beforeExecuting(function (string $query) {
            if (str_contains($query, 'audit_logs')) {
                throw new \RuntimeException('audit table unavailable');
            }
        });

        $saleId = $this->sale(2, 300);
        $this->deleteJson("/api/sales/{$saleId}")->assertOk();

        $this->assertSoftDeleted('sales', ['id' => $saleId]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'Audit log write failed'))->atLeast()->times(2);
    }

    public function test_the_screen_lists_and_filters_rows_for_the_owner_only(): void
    {
        $owner = $this->signIn($this->owner());
        $saleId = $this->sale(2, 300);
        $this->deleteJson("/api/sales/{$saleId}")->assertOk();
        $ref = DB::table('sales')->where('id', $saleId)->value('Ref');

        $all = $this->getJson('/api/audit-logs')->assertOk();
        $this->assertSame(2, $all->json('totalRows'));
        $this->assertSame('sale.delete', $all->json('logs.0.action')); // newest first
        $this->assertSame($owner->username, $all->json('logs.0.user_name'));

        $this->assertSame(1, $this->getJson('/api/audit-logs?action=sale.delete')->json('totalRows'));
        $this->assertSame(2, $this->getJson('/api/audit-logs?action=sale.*')->json('totalRows'));
        $this->assertSame(2, $this->getJson('/api/audit-logs?document='.urlencode($ref))->json('totalRows'));
        $this->assertSame(0, $this->getJson('/api/audit-logs?warehouse_id='.$this->b['other'])->json('totalRows'));
        $this->assertSame(0, $this->getJson('/api/audit-logs?from='.now()->addDay()->toDateString())->json('totalRows'));

        $this->signIn($this->userWith(['Sales_pos']));
        $this->getJson('/api/audit-logs')->assertForbidden();
    }

    public function test_branch_users_only_see_their_branches(): void
    {
        $this->signIn($this->owner());
        AuditLog::record('sale.delete', ['sale', 1], ['warehouse_id' => $this->b['warehouse']]);
        AuditLog::record('sale.delete', ['sale', 2], ['warehouse_id' => $this->b['other']]);
        AuditLog::record('role.update', ['role', 3]);

        $this->signIn($this->branchUser(['audit_log_view'], [$this->b['other']]));
        $res = $this->getJson('/api/audit-logs')->assertOk();

        $this->assertSame(2, $res->json('totalRows'));
        $this->assertEqualsCanonicalizing([2, 3], array_column($res->json('logs'), 'subject_id'));
    }
}
