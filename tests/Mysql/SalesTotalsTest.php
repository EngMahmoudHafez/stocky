<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Task 2: totals, prices, permissions, points and credit limit are enforced by the server. */
class SalesTotalsTest extends MysqlTestCase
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

    private function cashier(array $extra = []): User
    {
        $user = $this->userWith(array_merge(['Pos_view', 'Sales_add', 'Sales_view'], $extra));
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $this->b['warehouse']]);

        return $this->signIn($user);
    }

    private function pos(array $lines, float $total, array $extra = [], ?float $paid = null)
    {
        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, $lines, $total, [$this->cardPayment($this->b, $paid ?? $total)], $extra));
    }

    public function test_pos_rejects_a_grand_total_that_does_not_match_the_lines(): void
    {
        $this->signIn($this->owner());

        $this->pos([$this->line($this->item, $this->b['unit'], 2)], 100)->assertStatus(422)->assertJsonValidationErrors('GrandTotal');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_requires_positive_quantities(): void
    {
        $this->signIn($this->owner());

        $this->pos([$this->line($this->item, $this->b['unit'], 0)], 0)->assertStatus(422)->assertJsonValidationErrors('details.0.quantity');
        $this->pos([], 0)->assertStatus(422)->assertJsonValidationErrors('details');
    }

    public function test_pos_stores_server_computed_line_totals_and_tax(): void
    {
        $this->signIn($this->owner());
        // 2 × (349 − 10%) = 628.20, order tax 10% → 691.02
        $line = $this->line($this->item, $this->b['unit'], 2, 349, ['discount' => 10, 'discount_Method' => '1', 'subtotal' => 1]);

        $this->pos([$line], 691.02, ['tax_rate' => 10, 'TaxNet' => 0])->assertOk();

        $this->assertDatabaseHas('sale_details', ['total' => 628.2]);
        $this->assertDatabaseHas('sales', ['GrandTotal' => 691.02, 'TaxNet' => 62.82, 'payment_statut' => 'paid']);
    }

    public function test_price_below_minimum_is_rejected_even_for_the_owner(): void
    {
        $this->signIn($this->owner());
        DB::table('product_variants')->where('id', $this->item['variant'])->update(['min_price' => 300]);

        $this->pos([$this->line($this->item, $this->b['unit'], 1, 299)], 299)->assertStatus(422)->assertJsonValidationErrors('details');
        $this->pos([$this->line($this->item, $this->b['unit'], 1, 300)], 300)->assertOk();
    }

    public function test_changing_the_price_needs_edit_product_sale(): void
    {
        $this->cashier();
        $this->pos([$this->line($this->item, $this->b['unit'], 1, 320)], 320)->assertStatus(422)->assertJsonValidationErrors('details');
        $this->pos([$this->line($this->item, $this->b['unit'], 1, 349)], 349)->assertOk();

        $this->cashier(['edit_product_sale']);
        $this->pos([$this->line($this->item, $this->b['unit'], 1, 320)], 320)->assertOk();
    }

    public function test_order_discount_needs_edit_tax_discount_shipping_sale(): void
    {
        $this->cashier();
        $this->pos([$this->line($this->item, $this->b['unit'], 1)], 339, ['discount' => 10])->assertStatus(422)->assertJsonValidationErrors('discount');

        $this->cashier(['edit_tax_discount_shipping_sale']);
        $this->pos([$this->line($this->item, $this->b['unit'], 1)], 339, ['discount' => 10])->assertOk();
    }

    public function test_points_discount_needs_enough_points(): void
    {
        $this->signIn($this->owner());
        DB::table('settings')->update(['point_to_amount_rate' => 1]);
        DB::table('clients')->where('id', $this->b['client'])->update(['is_royalty_eligible' => 1, 'points' => 10]);

        $this->pos([$this->line($this->item, $this->b['unit'], 1)], 249, ['used_points' => 100, 'discount_from_points' => 100])
            ->assertStatus(422)->assertJsonValidationErrors('used_points');
        $this->assertSame(10.0, (float) DB::table('clients')->where('id', $this->b['client'])->value('points'));

        $this->pos([$this->line($this->item, $this->b['unit'], 1)], 339, ['used_points' => 10, 'discount_from_points' => 10])->assertOk();
        $this->assertDatabaseHas('sales', ['used_points' => 10, 'discount_from_points' => 10, 'GrandTotal' => 339]);
        $this->assertSame(0.0, (float) DB::table('clients')->where('id', $this->b['client'])->value('points'));
    }

    public function test_credit_limit_is_enforced_on_pos_and_sale_form(): void
    {
        $this->signIn($this->owner());
        DB::table('clients')->where('id', $this->b['client'])->update(['credit_limit' => 500]);

        // POS: 698 invoice, 100 paid → 598 on credit > 500
        $this->pos([$this->line($this->item, $this->b['unit'], 2)], 698, [], 100)->assertStatus(422)->assertJsonValidationErrors('credit_limit');
        // Sale form, fully deferred
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 698))
            ->assertStatus(422)->assertJsonValidationErrors('credit_limit');

        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))->assertOk();
        // previous balance 349 + 349 > 500
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349))
            ->assertStatus(422)->assertJsonValidationErrors('credit_limit');
    }

    public function test_sale_form_rejects_a_tampered_total_and_needs_permissions(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 2)], 10))
            ->assertStatus(422)->assertJsonValidationErrors('GrandTotal');

        $user = $this->userWith(['Sales_add', 'Sales_view'], ['is_all_warehouses' => 1]);
        $this->signIn($user);
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 359, ['shipping' => 10]))
            ->assertStatus(422)->assertJsonValidationErrors('discount');
        $this->postJson('/api/sales', $this->salePayload($this->b, [$this->line($this->item, $this->b['unit'], 1, 300)], 300))
            ->assertStatus(422)->assertJsonValidationErrors('details');
    }
}
