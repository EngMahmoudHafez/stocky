<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * POS phase 7:
 * - recent sales (GET pos/recent-sales): "mine" = the cashier's POS sales of
 *   today / the open shift, "branch" = the warehouse's sales today for
 *   record_view users only; search by Ref / customer / scanned receipt URL.
 * - a note per line, on the sale, on a held sale, back on reopening the held
 *   sale and on the receipt payload.
 * - the salesperson (sales_agent_id) on POS sales and held sales.
 */
class PosRecentSalesTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20);
    }

    private function cashier(array $warehouses, array $attributes = [], array $permissions = ['Pos_view']): User
    {
        $user = $this->userWith($permissions, $attributes);
        foreach ($warehouses as $warehouseId) {
            DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $warehouseId]);
        }

        return $user;
    }

    private function sale(User $user, array $attributes = []): int
    {
        return DB::table('sales')->insertGetId($attributes + [
            'user_id' => $user->id, 'date' => now()->toDateString(), 'time' => now()->subMinute()->toTimeString(),
            'Ref' => uniqid('SL_'), 'is_pos' => 1, 'client_id' => $this->b['client'], 'warehouse_id' => $this->b['warehouse'],
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'GrandTotal' => 349, 'paid_amount' => 349,
            'statut' => 'completed', 'payment_statut' => 'paid', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function recent(array $params): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/pos/recent-sales?'.http_build_query($params));
    }

    private function ids(\Illuminate\Testing\TestResponse $response): array
    {
        return collect($response->assertOk()->json('sales'))->pluck('id')->sort()->values()->all();
    }

    private function receiptUrl(int $saleId): string
    {
        return url('/invoice/'.$saleId.'/'.substr(hash_hmac('sha256', (string) $saleId, config('app.key')), 0, 32));
    }

    private function agent(array $attributes = []): int
    {
        return DB::table('sales_agents')->insertGetId($attributes + [
            'name' => 'أحمد البياع', 'code' => uniqid('A'), 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ---------------- recent sales ----------------

    public function test_mine_lists_the_cashiers_own_pos_sales_of_today_only(): void
    {
        $me = $this->signIn($this->cashier([$this->b['warehouse']]));
        $other = $this->cashier([$this->b['warehouse']]);
        $today = $this->sale($me);
        $this->sale($other);
        $this->sale($me, ['is_pos' => 0]);
        $yesterday = $this->sale($me, ['date' => now()->subDay()->toDateString(), 'Ref' => 'SL_OLD_1']);

        $response = $this->recent(['scope' => 'mine', 'warehouse_id' => $this->b['warehouse']]);
        $this->assertSame([$today], $this->ids($response));
        $this->assertFalse($response->json('can_view_branch'));
        $this->assertFalse($response->json('can_return')); // Pos_view only, no Sale_Returns_add
        $row = $response->json('sales.0');
        $this->assertSame('عميل الفرع', $row['client_name']);
        $this->assertSame('paid', $row['payment_statut']);
        $this->assertSame('no', $row['sale_has_return']);

        // Searching looks further back (a receipt brought back for a return).
        $this->assertSame([$yesterday], $this->ids($this->recent(['scope' => 'mine', 'q' => 'SL_OLD_1'])));
    }

    public function test_mine_includes_the_open_shift_started_before_today(): void
    {
        $me = $this->signIn($this->cashier([$this->b['warehouse']]));
        $register = $this->openRegister($me, $this->b['warehouse']);
        DB::table('cash_registers')->where('id', $register['register'])->update(['opened_at' => now()->subDay()->setTime(20, 0)]);
        $lateLastNight = $this->sale($me, ['date' => now()->subDay()->toDateString(), 'time' => '22:30:00']);
        $this->sale($me, ['date' => now()->subDay()->toDateString(), 'time' => '10:00:00']); // before the shift
        $today = $this->sale($me);

        $this->assertSame([$lateLastNight, $today], $this->ids($this->recent(['scope' => 'mine'])));
    }

    public function test_branch_scope_needs_record_view_and_access_to_the_warehouse(): void
    {
        $cashierA = $this->cashier([$this->b['warehouse']]);
        $cashierB = $this->cashier([$this->b['warehouse']]);
        $a = $this->sale($cashierA);
        $b = $this->sale($cashierB);
        $this->sale($cashierB, ['warehouse_id' => $this->b['other']]);

        $this->signIn($cashierA);
        $this->recent(['scope' => 'branch', 'warehouse_id' => $this->b['warehouse']])->assertForbidden();

        $this->signIn($this->cashier([$this->b['warehouse']], ['record_view' => 1]));
        $response = $this->recent(['scope' => 'branch', 'warehouse_id' => $this->b['warehouse']]);
        $this->assertSame([$a, $b], $this->ids($response));
        $this->assertTrue($response->json('can_view_branch'));
        $this->assertNotEmpty($response->json('sales.0.cashier_name'));

        // record_view, but not assigned to the other branch.
        $this->recent(['scope' => 'branch', 'warehouse_id' => $this->b['other']])->assertForbidden();
        // "mine" for the manager: only the manager's own sales.
        $this->assertSame([], $this->ids($this->recent(['scope' => 'mine'])));
    }

    public function test_a_scanned_receipt_url_resolves_the_sale_and_a_forged_one_does_not(): void
    {
        $me = $this->signIn($this->cashier([$this->b['warehouse']]));
        $old = $this->sale($me, ['date' => now()->subDays(10)->toDateString()]);
        $this->sale($me);

        $this->assertSame([$old], $this->ids($this->recent(['scope' => 'mine', 'q' => $this->receiptUrl($old)])));

        $forged = url('/invoice/'.$old.'/'.str_repeat('0', 32));
        $this->assertSame([], $this->ids($this->recent(['scope' => 'mine', 'q' => $forged])));

        // Another cashier's receipt in "mine": not shown (scope rules stay).
        $theirs = $this->sale($this->cashier([$this->b['warehouse']]));
        $this->assertSame([], $this->ids($this->recent(['scope' => 'mine', 'q' => $this->receiptUrl($theirs)])));
    }

    public function test_search_matches_reference_customer_name_and_phone(): void
    {
        $me = $this->signIn($this->cashier([$this->b['warehouse']]));
        $client = DB::table('clients')->insertGetId(['name' => 'منى سامي', 'code' => 7, 'email' => 'mona@example.test', 'phone' => '01012345678']);
        $mona = $this->sale($me, ['client_id' => $client, 'Ref' => 'SL_2026_0042']);
        $this->sale($me, ['Ref' => 'SL_2026_0043']);

        $this->assertSame([$mona], $this->ids($this->recent(['q' => '0042'])));
        $this->assertSame([$mona], $this->ids($this->recent(['q' => 'منى'])));
        $this->assertSame([$mona], $this->ids($this->recent(['q' => '0101234'])));
        $this->assertSame('01012345678', $this->recent(['q' => '0042'])->json('sales.0.client_phone'));
    }

    // ---------------- line notes + salesperson ----------------

    public function test_pos_sale_saves_clean_line_notes_and_the_salesperson_and_the_receipt_returns_them(): void
    {
        $this->signIn($this->cashier([$this->b['warehouse']]));
        $agent = $this->agent();
        $lines = [
            $this->line($this->item, $this->b['unit'], 1, 349, ['note' => '  <b>تقصير</b> 3 سم  ']),
            $this->line($this->item, $this->b['unit'], 1),
        ];

        $id = $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, $lines, 698, [$this->cardPayment($this->b, 698)], ['sales_agent_id' => $agent]))
            ->assertOk()->json('id');

        $this->assertSame($agent, (int) DB::table('sales')->where('id', $id)->value('sales_agent_id'));
        $notes = DB::table('sale_details')->where('sale_id', $id)->orderBy('id')->pluck('note')->all();
        $this->assertSame(['تقصير 3 سم', null], $notes);

        $receipt = $this->getJson("/api/sales_print_invoice/{$id}")->assertOk();
        $this->assertSame(['تقصير 3 سم', null], collect($receipt->json('details'))->pluck('note')->all());
        $this->assertSame('أحمد البياع', $receipt->json('sale.sales_agent_name'));
    }

    public function test_pos_sale_rejects_an_unknown_or_inactive_salesperson_and_a_too_long_note(): void
    {
        $this->signIn($this->cashier([$this->b['warehouse']]));
        $inactive = $this->agent(['is_active' => 0]);
        $deleted = $this->agent(['deleted_at' => now()]);
        $line = [$this->line($this->item, $this->b['unit'], 1)];

        foreach ([999999, $inactive, $deleted] as $agentId) {
            $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, $line, 349, [$this->cardPayment($this->b, 349)], ['sales_agent_id' => $agentId]))
                ->assertStatus(422)->assertJsonValidationErrors('sales_agent_id');
        }

        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 349, ['note' => str_repeat('س', 256)])], 349, [$this->cardPayment($this->b, 349)]))
            ->assertStatus(422)->assertJsonValidationErrors('details.0.note');

        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(20.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        // No salesperson at all stays allowed.
        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, $line, 349, [$this->cardPayment($this->b, 349)]))->assertOk();
        $this->assertNull(DB::table('sales')->value('sales_agent_id'));
    }

    public function test_held_sale_keeps_line_notes_and_salesperson_and_gives_them_back_on_reopen(): void
    {
        $this->signIn($this->cashier([$this->b['warehouse']]));
        $agent = $this->agent();
        $payload = [
            'client_id' => $this->b['client'], 'warehouse_id' => $this->b['warehouse'], 'tax_rate' => 0, 'TaxNet' => 0,
            'discount' => 0, 'discount_Method' => '2', 'shipping' => 0, 'notes' => '', 'GrandTotal' => 698, 'sales_agent_id' => $agent,
            'details' => [
                $this->line($this->item, $this->b['unit'], 1, 349, ['imei_number' => null, 'price_type' => 'retail', 'note' => 'تضييق الوسط <i>x</i>']),
                $this->line($this->item, $this->b['unit'], 1, 349, ['imei_number' => null, 'price_type' => 'retail']),
            ],
        ];

        $this->postJson('/api/pos/create_draft', $payload)->assertOk()->assertJson(['success' => true]);
        $draftId = (int) DB::table('draft_sales')->max('id');
        $this->assertSame($agent, (int) DB::table('draft_sales')->where('id', $draftId)->value('sales_agent_id'));
        $this->assertSame(['تضييق الوسط x', null], DB::table('draft_sale_details')->where('draft_sale_id', $draftId)->orderBy('id')->pluck('note')->all());

        $opened = $this->getJson("/api/pos/data_draft_convert_sale/{$draftId}")->assertOk();
        $this->assertSame(['تضييق الوسط x', null], collect($opened->json('details'))->pluck('note')->all());
        $this->assertSame($agent, $opened->json('sale.sales_agent_id'));
        $this->assertSame($agent, $opened->json('sales_agent_id'));

        // Re-hold with a changed note and no salesperson: both replaced.
        $payload['draft_sale_id'] = $draftId;
        $payload['sales_agent_id'] = null;
        $payload['details'][0]['note'] = 'تقصير الكم';
        $this->postJson('/api/pos/create_draft', $payload)->assertOk();
        $this->assertNull(DB::table('draft_sales')->where('id', $draftId)->value('sales_agent_id'));
        $this->assertSame(['تقصير الكم', null], DB::table('draft_sale_details')->where('draft_sale_id', $draftId)->orderBy('id')->pluck('note')->all());

        // Salesperson deactivated after the hold: reopening drops it (checkout would refuse it).
        $this->postJson('/api/pos/create_draft', ['sales_agent_id' => $agent] + $payload)->assertOk();
        DB::table('sales_agents')->where('id', $agent)->update(['is_active' => 0]);
        $this->assertNull($this->getJson("/api/pos/data_draft_convert_sale/{$draftId}")->assertOk()->json('sale.sales_agent_id'));

        // Inactive salesperson on a held sale: refused.
        $payload['sales_agent_id'] = $this->agent(['is_active' => 0]);
        $this->postJson('/api/pos/create_draft', $payload)->assertStatus(422)->assertJsonValidationErrors('sales_agent_id');
    }

    public function test_cashier_with_pos_permission_can_list_active_salespeople(): void
    {
        $this->signIn($this->cashier([$this->b['warehouse']]));
        $active = $this->agent(['name' => 'كريم']);
        $this->agent(['is_active' => 0]);

        $data = $this->getJson('/api/sales_agents_list_for_select')->assertOk()->json('data');
        $this->assertSame([$active], collect($data)->pluck('id')->all());
    }
}
