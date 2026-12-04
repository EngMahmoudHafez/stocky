<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryTransferTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        DB::table('product_warehouse')->insert(['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'warehouse_id' => $this->b['other'], 'qte' => 0, 'manage_stock' => 1]);
        $this->signIn($this->owner(['transfer_receive']));
    }

    private function line(float $qty, array $extra = []): array
    {
        return $extra + [
            'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'purchase_unit_id' => $this->b['unit'],
            'quantity' => $qty, 'Unit_cost' => 150, 'tax_percent' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_Method' => '2', 'subtotal' => 150 * $qty,
        ];
    }

    private function payload(array $lines, string $statut = 'completed'): array
    {
        return ['transfer' => [
            'date' => now()->toDateString(), 'from_warehouse' => $this->b['warehouse'], 'to_warehouse' => $this->b['other'],
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'statut' => $statut, 'notes' => '',
        ], 'GrandTotal' => 0, 'details' => $lines];
    }

    /** A transfer from before the receiving workflow (receipt_status NULL). */
    private function legacyTransfer(float $qty, string $approval, string $statut = 'completed'): int
    {
        $id = DB::table('transfers')->insertGetId([
            'user_id' => auth()->id(), 'Ref' => 'TR_'.uniqid(), 'date' => now()->toDateString(),
            'from_warehouse_id' => $this->b['warehouse'], 'to_warehouse_id' => $this->b['other'], 'items' => 1,
            'statut' => $statut, 'approval_status' => $approval, 'GrandTotal' => 0,
        ]);
        DB::table('transfer_details')->insert([
            'transfer_id' => $id, 'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'],
            'purchase_unit_id' => $this->b['unit'], 'quantity' => $qty, 'cost' => 150, 'total' => 150 * $qty,
        ]);

        return $id;
    }

    public function test_dispatch_and_receipt_write_ledger_rows(): void
    {
        $id = $this->postJson('/api/transfers', $this->payload([$this->line(3)]))->assertOk()->json('id');
        $this->postJson("/api/transfers/{$id}/approve")->assertOk();

        $this->assertSame(2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'transfer', 'document_id' => $id, 'warehouse_id' => $this->b['warehouse'], 'quantity' => -3]);

        $detail = DB::table('transfer_details')->where('transfer_id', $id)->value('id');
        $this->postJson("/api/transfers/{$id}/receive", [
            'request_id' => (string) Str::uuid(), 'version' => 0, 'action' => 'receive',
            'lines' => [['detail_id' => $detail, 'counted_quantity' => 3]],
        ])->assertOk();

        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'transfer', 'document_id' => $id, 'warehouse_id' => $this->b['other'], 'quantity' => 3]);
    }

    public function test_approving_a_legacy_transfer_needs_the_stock(): void
    {
        $id = $this->legacyTransfer(7, 'pending');

        $this->postJson("/api/transfers/{$id}/approve")->assertStatus(422);

        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_approving_a_legacy_transfer_moves_stock_with_ledger(): void
    {
        $id = $this->legacyTransfer(4, 'pending');

        $this->postJson("/api/transfers/{$id}/approve")->assertOk();

        $this->assertSame(1.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'transfer', 'document_id' => $id, 'quantity' => 4]);
    }

    public function test_deleting_a_completed_legacy_transfer_moves_goods_back_unless_sold(): void
    {
        $id = $this->legacyTransfer(4, 'approved');
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 1);
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['other'], 2); // 2 sold at the branch

        $this->deleteJson("/api/transfers/{$id}")->assertStatus(422);
        $this->assertSame(2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));

        $this->setStock($this->item['product'], $this->item['variant'], $this->b['other'], 4);
        $this->deleteJson("/api/transfers/{$id}")->assertOk();
        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(0.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_editing_a_completed_legacy_transfer_moves_only_the_difference(): void
    {
        $id = $this->legacyTransfer(4, 'approved');
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['warehouse'], 1);
        $this->setStock($this->item['product'], $this->item['variant'], $this->b['other'], 4);
        $detail = DB::table('transfer_details')->where('transfer_id', $id)->value('id');

        $this->putJson("/api/transfers/{$id}", $this->payload([$this->line(3, ['id' => $detail, 'no_unit' => 1])]))->assertOk();

        $this->assertSame(2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'transfer', 'document_id' => $id, 'warehouse_id' => $this->b['other'], 'quantity' => -1]);
    }

    public function test_branch_user_cannot_change_a_legacy_transfer_of_another_branch(): void
    {
        $id = $this->legacyTransfer(4, 'approved');
        $this->signIn($this->branchUser(['transfer_edit', 'transfer_delete', 'transfer_view'], [$this->b['other']]));

        $this->deleteJson("/api/transfers/{$id}")->assertForbidden();
        $this->assertNull(DB::table('transfers')->where('id', $id)->value('deleted_at'));
    }
}
