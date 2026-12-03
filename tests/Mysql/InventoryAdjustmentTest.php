<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryAdjustmentTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    private array $single;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->single = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 10);
    }

    private function line(array $item, float $qty, string $type, array $extra = []): array
    {
        return $extra + ['id' => 0, 'product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'quantity' => $qty, 'type' => $type];
    }

    private function payload(int $warehouse, array $lines): array
    {
        return ['warehouse_id' => $warehouse, 'date' => now()->toDateString(), 'notes' => '', 'details' => $lines];
    }

    private function lastId(): int
    {
        return (int) DB::table('adjustments')->max('id');
    }

    public function test_add_and_sub_lines_move_stock_with_a_ledger_row(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [
            $this->line($this->item, 3, 'add'), $this->line($this->single, 4, 'sub'),
        ]))->assertOk();

        $this->assertSame(8.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(6.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'adjustment', 'document_id' => $this->lastId(), 'quantity' => -4]);
    }

    public function test_sub_line_cannot_take_more_than_is_in_stock(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($this->item, 6, 'sub')]))
            ->assertStatus(422);

        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(0, DB::table('adjustments')->count());
    }

    public function test_new_sub_line_for_a_variant_added_during_edit_is_applied(): void
    {
        // update() checked $value['product_variant_id'] (the last OLD line)
        // instead of the new line, so a variant "sub" line added after a
        // single-product line fell into the single/combo branch and did nothing.
        $this->signIn($this->owner());
        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($this->single, 1, 'add')]))->assertOk();
        $id = $this->lastId();
        $old = DB::table('adjustment_details')->where('adjustment_id', $id)->value('id');

        $this->putJson("/api/adjustments/{$id}", $this->payload($this->b['warehouse'], [
            $this->line($this->single, 1, 'add', ['id' => $old]), $this->line($this->item, 2, 'sub'),
        ]))->assertOk();

        $this->assertSame(11.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_deleting_an_add_adjustment_whose_stock_was_sold_is_refused(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($this->item, 10, 'add')]))->assertOk();
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 4);

        $this->deleteJson('/api/adjustments/'.$this->lastId())->assertStatus(422);
        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_adding_a_combo_assembles_it_from_its_components(): void
    {
        $this->signIn($this->owner());
        $combo = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 0, ['type' => 'is_combo', 'name' => 'طقم شرابات']);
        DB::table('combined_products')->insert(['product_id' => $combo['product'], 'combined_product_id' => $this->single['product'], 'quantity' => 2]);

        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($combo, 3, 'add')]))->assertOk();
        $this->assertSame(3.0, $this->stockOf($combo['product'], null, $this->b['warehouse']));
        $this->assertSame(4.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));

        // 6 more would need 12 components; only 4 left
        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($combo, 6, 'add')]))->assertStatus(422);
        $this->assertSame(4.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));
    }

    public function test_lines_need_a_positive_quantity_and_a_known_type(): void
    {
        $this->signIn($this->owner());

        foreach ([[0, 'add'], [-2, 'add'], ['x', 'sub'], [2, 'other']] as [$qty, $type]) {
            $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [
                ['id' => 0, 'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'quantity' => $qty, 'type' => $type],
            ]))->assertStatus(422);
        }
        $this->assertSame(0, DB::table('adjustments')->count());
    }

    public function test_branch_user_cannot_adjust_another_branch(): void
    {
        $this->signIn($this->branchUser(['adjustment_add', 'adjustment_edit'], [$this->b['warehouse']]));

        $this->postJson('/api/adjustments', $this->payload($this->b['other'], [$this->line($this->item, 3, 'add')]))
            ->assertForbidden();

        $this->postJson('/api/adjustments', $this->payload($this->b['warehouse'], [$this->line($this->item, 3, 'add')]))->assertOk();
        $id = $this->lastId();
        $old = DB::table('adjustment_details')->where('adjustment_id', $id)->value('id');
        $this->putJson("/api/adjustments/{$id}", $this->payload($this->b['other'], [$this->line($this->item, 3, 'add', ['id' => $old])]))
            ->assertForbidden();

        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }
}
