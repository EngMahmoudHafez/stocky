<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 6: a branch user can only sell from the warehouses assigned to them. */
class SalesBranchScopeTest extends MysqlTestCase
{
    use SalesPosHelpers;

    public function test_pos_and_sale_form_refuse_a_warehouse_the_user_is_not_assigned_to(): void
    {
        $b = $this->retailBasics();
        $here = $this->stockedVariant($b['warehouse'], $b['unit'], 5);
        $there = $this->stockedVariant($b['other'], $b['unit'], 5);
        $user = $this->userWith(['Pos_view', 'Sales_add', 'Sales_view']);
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $b['warehouse']]);
        $this->signIn($user);

        $elsewhere = ['warehouse_id' => $b['other']];
        $this->postJson('/api/pos/create_pos', $this->posPayload($b, [$this->line($there, $b['unit'], 1)], 349, [$this->cardPayment($b, 349)], $elsewhere))
            ->assertForbidden();
        $this->postJson('/api/sales', $this->salePayload($b, [$this->line($there, $b['unit'], 1)], 349, $elsewhere))->assertForbidden();
        $this->assertSame(5.0, $this->stockOf($there['product'], $there['variant'], $b['other']));

        $this->postJson('/api/pos/create_pos', $this->posPayload($b, [$this->line($here, $b['unit'], 1)], 349, [$this->cardPayment($b, 349)]))->assertOk();
        $this->postJson('/api/sales', $this->salePayload($b, [$this->line($here, $b['unit'], 1)], 349))->assertOk();
    }
}
