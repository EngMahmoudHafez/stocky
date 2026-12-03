<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryDamageTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 3);
    }

    private function payload(int $warehouse, float $qty, array $lineExtra = [], ?array $item = null): array
    {
        $item ??= $this->item;

        return ['warehouse_id' => $warehouse, 'date' => now()->toDateString(), 'notes' => 'تلف رطوبة', 'details' => [
            $lineExtra + ['id' => 0, 'product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'quantity' => $qty],
        ]];
    }

    private function lastId(): int
    {
        return (int) DB::table('damages')->max('id');
    }

    public function test_damage_takes_stock_out_with_a_ledger_row(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 2))->assertOk();

        $this->assertSame(1.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'damage', 'document_id' => $this->lastId(), 'quantity' => -2]);
    }

    public function test_damage_larger_than_stock_is_refused_not_clamped(): void
    {
        // It used to clamp the row to 0 and keep "5 damaged"; deleting that
        // damage then added 5 back and created 2 pieces out of nothing.
        $this->signIn($this->owner());

        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 5))->assertStatus(422);

        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(0, DB::table('damages')->count());

        // POS "allow overselling" is about selling; it does not let a branch
        // write off goods it does not have.
        DB::table('pos_settings')->update(['allow_overselling' => 1]);
        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 5))->assertStatus(422);
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_editing_a_damage_above_stock_is_refused_and_delete_restores_exactly(): void
    {
        $this->signIn($this->owner());
        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 2))->assertOk();
        $id = $this->lastId();
        $detail = DB::table('damage_details')->where('damage_id', $id)->value('id');

        $this->putJson("/api/damages/{$id}", $this->payload($this->b['warehouse'], 4, ['id' => $detail]))->assertStatus(422);
        $this->assertSame(1.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        $this->putJson("/api/damages/{$id}", $this->payload($this->b['warehouse'], 3, ['id' => $detail]))->assertOk();
        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        $this->deleteJson("/api/damages/{$id}")->assertOk();
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_damage_quantity_must_be_positive(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 0))->assertStatus(422);
        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], -1))->assertStatus(422);
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_branch_user_cannot_record_or_change_damage_in_another_branch(): void
    {
        DB::table('product_warehouse')->insert(['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'warehouse_id' => $this->b['other'], 'qte' => 9, 'manage_stock' => 1]);
        $this->signIn($this->owner());
        $this->postJson('/api/damages', $this->payload($this->b['other'], 1))->assertOk();
        $otherDamage = $this->lastId();

        $this->signIn($this->branchUser(['damage_view', 'adjustment_edit', 'adjustment_delete'], [$this->b['warehouse']]));

        $this->postJson('/api/damages', $this->payload($this->b['other'], 1))->assertForbidden();
        $this->deleteJson("/api/damages/{$otherDamage}")->assertForbidden();
        $detail = DB::table('damage_details')->where('damage_id', $otherDamage)->value('id');
        $this->putJson("/api/damages/{$otherDamage}", $this->payload($this->b['warehouse'], 1, ['id' => $detail]))->assertForbidden();

        $this->assertSame(8.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_damaging_an_assembled_combo_does_not_take_its_components_again(): void
    {
        $this->signIn($this->owner());
        $component = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 4);
        $combo = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 2, ['type' => 'is_combo', 'name' => 'طقم']);
        DB::table('combined_products')->insert(['product_id' => $combo['product'], 'combined_product_id' => $component['product'], 'quantity' => 2]);

        $this->postJson('/api/damages', $this->payload($this->b['warehouse'], 1, [], $combo))->assertOk();

        $this->assertSame(1.0, $this->stockOf($combo['product'], null, $this->b['warehouse']));
        $this->assertSame(4.0, $this->stockOf($component['product'], null, $this->b['warehouse']));
    }
}
