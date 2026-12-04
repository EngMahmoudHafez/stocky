<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use App\Services\AuditLog;
use App\Services\DiscountApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Phase 4 – W2-A: per-role discount limits; above the limit the sale needs a
 * manager's PIN approval (single-use token bound to the cashier and to the
 * approved percentages), recorded on the sale and in «سجل العمليات».
 */
class SalesDiscountApprovalTest extends MysqlTestCase
{
    use InventoryHelpers;
    use SalesPosHelpers;

    private array $b;

    private array $item;

    private User $cashier;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        AuditLog::reset();
        DiscountApproval::reset();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20); // retail 349
        $this->cashier = $this->branchUser(['Pos_view', 'Sales_add', 'Sales_edit', 'edit_product_sale', 'edit_tax_discount_shipping_sale'], [$this->b['warehouse']]);
        $this->limits(10, 5);
        $this->manager = $this->branchUser(['discount_approve'], [$this->b['warehouse']], ['approval_pin' => Hash::make('4321')]);
        $this->signIn($this->cashier);
    }

    private function limits(?float $line, ?float $invoice, ?User $user = null): void
    {
        DB::table('roles')->where('id', ($user ?? $this->cashier)->role_id)
            ->update(['max_line_discount_pct' => $line, 'max_invoice_discount_pct' => $invoice]);
    }

    /** POS card sale of one piece at $price with an optional fixed invoice discount. */
    private function pos(float $price, float $discount = 0, array $extra = [])
    {
        $total = $price - $discount;

        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1, $price)], $total,
            [$this->cardPayment($this->b, $total)], ['discount' => $discount] + $extra));
    }

    private function approve(float $line, float $invoice = 0, string $pin = '4321', ?User $approver = null)
    {
        return $this->postJson('/api/discount-approvals', [
            'approver_id' => ($approver ?? $this->manager)->id, 'pin' => $pin,
            'line_pct' => $line, 'invoice_pct' => $invoice, 'warehouse_id' => $this->b['warehouse'],
        ]);
    }

    public function test_within_the_limit_sells_without_approval(): void
    {
        $this->pos(320)->assertOk(); // 8.3 % off retail, limit 10
        $this->assertNull(DB::table('sales')->where('id', $this->lastSaleId())->value('discount_approved_by'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'discount.%')->count());
    }

    public function test_no_limit_changes_nothing(): void
    {
        $this->limits(null, null);
        $this->pos(100, 50)->assertOk(); // 71 % off + a 50 % invoice discount
    }

    public function test_above_the_line_limit_is_refused_and_the_attempt_is_kept(): void
    {
        $res = $this->pos(300)->assertStatus(422)->assertJsonValidationErrors('discount_approval'); // 14.04 %
        $this->assertEquals(14.04, $res->json('approval_required.line_pct'));
        $this->assertEquals(10, $res->json('approval_required.limits.line'));
        $this->assertSame(__('sales_features.discount_needs_approval', ['line' => '14.04', 'invoice' => '0']), $res->json('message'));

        $this->assertSame(0, DB::table('sales')->count());
        $row = DB::table('audit_logs')->where('action', 'discount.over_limit_refused')->first();
        $this->assertNotNull($row);
        $this->assertSame((int) $this->cashier->id, (int) $row->user_id);
        $this->assertSame('pos', json_decode($row->meta, true)['context']);
    }

    public function test_above_the_invoice_limit_is_refused(): void
    {
        $this->pos(349, 30)->assertStatus(422)->assertJsonValidationErrors('discount_approval'); // 8.6 % invoice, limit 5
        $this->pos(349, 15)->assertOk(); // 4.3 %
    }

    public function test_manager_pin_approves_once_and_is_recorded(): void
    {
        $token = $this->approve(14.04)->assertOk()->json('token');

        $this->pos(300, 0, ['discount_approval_token' => $token])->assertOk();
        $saleId = $this->lastSaleId();
        $this->assertSame((int) $this->manager->id, (int) DB::table('sales')->where('id', $saleId)->value('discount_approved_by'));
        $this->assertSame($saleId, (int) DB::table('discount_approvals')->value('sale_id'));
        $approved = DB::table('audit_logs')->where('action', 'discount.approved')->first();
        $this->assertSame($saleId, (int) $approved->subject_id);
        $this->assertSame((int) $this->manager->id, json_decode($approved->meta, true)['approver_id']);

        // Single use: a second sale with the same token is refused.
        $this->pos(300, 0, ['discount_approval_token' => $token])->assertStatus(422)->assertJsonPath('approval_required.reason', 'used');
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_retry_of_an_approved_sale_returns_the_same_sale(): void
    {
        $token = $this->approve(14.04)->json('token');
        $uuid = (string) Str::uuid();
        $first = $this->pos(300, 0, ['discount_approval_token' => $token, 'sale_uuid' => $uuid])->assertOk()->json('id');

        $again = $this->pos(300, 0, ['discount_approval_token' => $token, 'sale_uuid' => $uuid])->assertOk()->json('id');

        $this->assertSame($first, $again);
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_token_for_a_smaller_discount_is_refused(): void
    {
        $token = $this->approve(12)->json('token');

        $this->pos(300, 0, ['discount_approval_token' => $token])->assertStatus(422)->assertJsonPath('approval_required.reason', 'above_approved');
        $this->assertNull(DB::table('discount_approvals')->value('used_at'));
    }

    public function test_another_cashiers_token_and_an_expired_token_are_refused(): void
    {
        $other = $this->branchUser(['Pos_view', 'edit_product_sale'], [$this->b['warehouse']]);
        $this->signIn($other);
        $foreign = $this->approve(20)->json('token');
        $this->signIn($this->cashier);
        $this->pos(300, 0, ['discount_approval_token' => $foreign])->assertStatus(422)->assertJsonPath('approval_required.reason', 'other_cashier');

        $token = $this->approve(20)->json('token');
        DB::table('discount_approvals')->where('requested_by', $this->cashier->id)->update(['expires_at' => now()->subMinute()]);
        $this->pos(300, 0, ['discount_approval_token' => $token])->assertStatus(422)->assertJsonPath('approval_required.reason', 'expired');
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_wrong_pins_are_counted_and_lock_the_manager(): void
    {
        $this->approve(20, 0, '0000')->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(1, (int) DB::table('users')->where('id', $this->manager->id)->value('approval_pin_failures'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'discount.pin_failed')->count());

        for ($i = 0; $i < DiscountApproval::MAX_PIN_FAILURES - 1; $i++) {
            $this->approve(20, 0, '0000')->assertStatus(422);
        }
        $this->assertNotNull(DB::table('users')->where('id', $this->manager->id)->value('approval_pin_locked_until'));

        // Locked: even the right PIN is refused, and no token is issued.
        $this->approve(20)->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(0, DB::table('discount_approvals')->count());
    }

    public function test_only_active_approvers_of_the_branch_with_a_pin_can_approve(): void
    {
        $noRight = $this->branchUser(['Pos_view'], [$this->b['warehouse']], ['approval_pin' => Hash::make('4321')]);
        $this->approve(20, 0, '4321', $noRight)->assertStatus(422)->assertJsonValidationErrors('approver_id');

        $otherBranch = $this->branchUser(['discount_approve'], [$this->b['other']], ['approval_pin' => Hash::make('4321')]);
        $this->approve(20, 0, '4321', $otherBranch)->assertStatus(422)->assertJsonValidationErrors('approver_id');

        $context = $this->getJson('/api/discount-approvals/context?warehouse_id='.$this->b['warehouse'])->assertOk();
        $this->assertEquals(10, $context->json('limits.line'));
        $this->assertSame([(int) $this->manager->id], array_column($context->json('approvers'), 'id'));
    }

    public function test_an_approver_approves_their_own_discount(): void
    {
        $this->limits(10, 5, $this->manager);
        $boss = $this->branchUser(['Pos_view', 'edit_product_sale', 'discount_approve'], [$this->b['warehouse']]);
        $this->limits(10, 5, $boss);
        $this->signIn($boss);

        $this->pos(250)->assertOk();

        $this->assertSame((int) $boss->id, (int) DB::table('sales')->where('id', $this->lastSaleId())->value('discount_approved_by'));
        $this->assertTrue(json_decode(DB::table('audit_logs')->where('action', 'discount.approved')->value('meta'), true)['self']);
    }

    public function test_the_most_generous_role_wins(): void
    {
        $second = DB::table('roles')->insertGetId(['name' => 'Senior', 'label' => 'Senior', 'status' => 1, 'max_line_discount_pct' => 20, 'max_invoice_discount_pct' => 5]);
        DB::table('role_user')->insert(['user_id' => $this->cashier->id, 'role_id' => $second]);

        $this->pos(300)->assertOk(); // 14 % ≤ 20 %
    }

    public function test_sale_form_and_edits_follow_the_limit(): void
    {
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300)], 300))
            ->assertStatus(422)->assertJsonValidationErrors('discount_approval');

        $token = $this->approve(14.04)->json('token');
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300)], 300,
            ['discount_approval_token' => $token]))->assertOk();
        $saleId = $this->lastSaleId();
        $detail = (int) DB::table('sale_details')->where('sale_id', $saleId)->value('id');

        // Unchanged line and discount: no new approval needed (notes changed only).
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300) + ['id' => $detail]], 300,
            ['notes' => 'تعديل']))->assertOk();

        // A deeper cut on edit needs a new approval.
        $this->putJson("/api/sales/{$saleId}", $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 250) + ['id' => $detail]], 250))
            ->assertStatus(422)->assertJsonValidationErrors('discount_approval');
    }

    public function test_the_products_own_discount_is_not_the_cashiers(): void
    {
        DB::table('products')->where('id', $this->item['product'])->update(['discount' => 20, 'discount_method' => '1']);

        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b,
            [$this->line($this->item, $this->b['unit'], 1, 349, ['discount' => 20, 'discount_Method' => '1', 'DiscountNet' => 69.8, 'Net_price' => 279.2, 'subtotal' => 279.2])],
            279.2, [$this->cardPayment($this->b, 279.2)]))->assertOk();
    }

    public function test_line_discount_is_measured_from_the_price_actually_used(): void
    {
        // Wholesale 330 below retail 349: 5 % off the retail price is 5 %, not 17.45 / 330 = 5.29 %.
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['wholesale' => 330]);
        $this->limits(5, 5);
        $retail = fn (float $pct) => $this->line($this->item, $this->b['unit'], 1, 349, [
            'discount' => $pct, 'discount_Method' => '1', 'DiscountNet' => round(349 * $pct / 100, 2),
            'Net_price' => round(349 * (1 - $pct / 100), 2), 'subtotal' => round(349 * (1 - $pct / 100), 2),
        ]);

        $total = round(349 * 0.95, 2);
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$retail(5)], $total, [$this->cardPayment($this->b, $total)]))->assertOk();

        $total = round(349 * 0.94, 2);
        $res = $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$retail(6)], $total, [$this->cardPayment($this->b, $total)]))
            ->assertStatus(422);
        $this->assertEquals(6.0, $res->json('approval_required.line_pct'));

        // A manual price below every catalogue price is still measured from the cheapest (wholesale 330).
        $res = $this->pos(310)->assertStatus(422);
        $this->assertEquals(6.06, $res->json('approval_required.line_pct'));
    }

    public function test_pin_is_set_with_the_password_and_never_shown(): void
    {
        $this->signIn($this->manager);
        $this->postJson('/api/approval-pin', ['pin' => '123', 'password' => 'x'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson('/api/approval-pin', ['pin' => '1234', 'password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/approval-pin', ['pin' => '1234', 'password' => 'x'])->assertOk();

        $this->assertTrue(Hash::check('1234', (string) DB::table('users')->where('id', $this->manager->id)->value('approval_pin')));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'user.approval_pin_set')->count());
        $this->assertArrayNotHasKey('approval_pin', User::find($this->manager->id)->toArray());

        // Someone else's PIN needs the users-edit right.
        $this->signIn($this->cashier);
        $this->postJson('/api/approval-pin', ['user_id' => $this->manager->id, 'pin' => '9999'])->assertForbidden();
    }

    public function test_role_screen_saves_the_limits(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/roles', ['role' => ['name' => 'كاشير', 'description' => '', 'max_line_discount_pct' => 10, 'max_invoice_discount_pct' => ''],
            'permissions' => ['Pos_view']])->assertOk();
        $roleId = (int) DB::table('roles')->max('id');
        $this->assertEquals(10, DB::table('roles')->where('id', $roleId)->value('max_line_discount_pct'));
        $this->assertNull(DB::table('roles')->where('id', $roleId)->value('max_invoice_discount_pct'));

        $this->putJson("/api/roles/{$roleId}", ['role' => ['name' => 'كاشير', 'description' => '', 'max_line_discount_pct' => 15, 'max_invoice_discount_pct' => 5],
            'permissions' => ['Pos_view']])->assertOk();
        $this->assertEquals(15, $this->getJson("/api/roles/{$roleId}/edit")->json('role.max_line_discount_pct'));
        $audit = DB::table('audit_logs')->where('action', 'role.update')->first();
        $this->assertEquals(10, json_decode($audit->before, true)['max_line_discount_pct']);
        $this->assertEquals(15, json_decode($audit->after, true)['max_line_discount_pct']);

        $this->putJson("/api/roles/{$roleId}", ['role' => ['name' => 'كاشير', 'max_line_discount_pct' => 150], 'permissions' => []])
            ->assertStatus(422);
    }
}
