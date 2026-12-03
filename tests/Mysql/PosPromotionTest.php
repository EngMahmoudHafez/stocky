<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 5: promotions are recorded on the real POS payment path (server recomputes them). */
class PosPromotionTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 10);
        $this->signIn($this->owner());
    }

    private function promotion(?string $code): int
    {
        $id = DB::table('promotions')->insertGetId([
            'name' => 'خصم العيد', 'code' => $code, 'kind' => 'discount', 'discount_type' => 'percentage',
            'discount_value' => 10, 'is_active' => 1, 'product_scope' => 'all',
        ]);
        DB::table('promotion_warehouse')->insert(['promotion_id' => $id, 'warehouse_id' => $this->b['warehouse']]);

        return $id;
    }

    private function pos(float $total, array $extra = [])
    {
        $line = $this->line($this->item, $this->b['unit'], 1);

        return $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$line], $total, [$this->cardPayment($this->b, $total)], $extra));
    }

    public function test_code_promotion_sent_by_the_payment_modal_is_recorded(): void
    {
        $promotion = $this->promotion('EID10');

        $this->pos(314.1, ['promotion_code' => 'EID10'])->assertOk();

        $this->assertDatabaseHas('sales', ['promotion_discount' => 34.9, 'promotion_code' => 'EID10', 'GrandTotal' => 314.1]);
        $this->assertDatabaseHas('promotion_usages', ['promotion_id' => $promotion, 'discount_amount' => 34.9]);
    }

    public function test_automatic_promotion_needs_no_client_context(): void
    {
        $this->promotion(null);

        // The old modal sent no promotion_* fields: the server used to see a 0 subtotal and record nothing.
        $this->pos(314.1)->assertOk();

        $this->assertDatabaseHas('sales', ['promotion_discount' => 34.9]);
        $this->assertDatabaseCount('promotion_usages', 1);
    }

    public function test_a_code_the_server_does_not_accept_cannot_lower_the_total(): void
    {
        $this->promotion('EID10');

        $this->pos(314.1, ['promotion_code' => 'WRONG'])->assertStatus(422)->assertJsonValidationErrors('GrandTotal');
    }
}
