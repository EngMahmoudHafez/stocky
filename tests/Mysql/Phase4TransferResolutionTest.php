<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A rejected or short-received transfer used to leave the outstanding
 * quantity in limbo: debited from the source at dispatch, never credited
 * anywhere. The sender now resolves it: back to the source, or written off
 * as transit loss (valued at cost).
 */
class Phase4TransferResolutionTest extends MysqlTestCase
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

    /** Creates, approves (dispatches) a transfer of $qty pieces; returns [transferId, detailId]. */
    private function dispatched(float $qty): array
    {
        $id = $this->postJson('/api/transfers', ['transfer' => [
            'date' => now()->toDateString(), 'from_warehouse' => $this->b['warehouse'], 'to_warehouse' => $this->b['other'],
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0, 'statut' => 'completed', 'notes' => '',
        ], 'GrandTotal' => 150 * $qty, 'details' => [[
            'product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'purchase_unit_id' => $this->b['unit'],
            'quantity' => $qty, 'Unit_cost' => 150, 'tax_percent' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_Method' => '2', 'subtotal' => 150 * $qty,
        ]]])->assertOk()->json('id');
        $this->postJson("/api/transfers/{$id}/approve")->assertOk();

        return [$id, (int) DB::table('transfer_details')->where('transfer_id', $id)->value('id')];
    }

    private function receipt(int $id, array $body)
    {
        return $this->postJson("/api/transfers/{$id}/receive", $body + [
            'request_id' => (string) Str::uuid(),
            'version' => (int) DB::table('transfers')->where('id', $id)->value('receipt_version'),
        ]);
    }

    private function resolve(int $id, array $lines, array $extra = [])
    {
        return $this->postJson("/api/transfers/{$id}/resolve", $extra + [
            'request_id' => (string) Str::uuid(),
            'version' => (int) DB::table('transfers')->where('id', $id)->value('receipt_version'),
            'lines' => $lines,
        ]);
    }

    private function source(): float
    {
        return $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']);
    }

    private function destination(): float
    {
        return $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']);
    }

    public function test_rejected_transfer_returned_to_sender_restores_the_source(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'الكرتونة وصلت غلط'])->assertOk();
        $this->assertSame(2.0, $this->source());

        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']])->assertOk();

        $this->assertSame(5.0, $this->source());
        $this->assertSame(0.0, $this->destination());
        $this->assertDatabaseHas('stock_movements', ['document_type' => 'transfer_return', 'document_id' => $id, 'warehouse_id' => $this->b['warehouse'], 'quantity' => 3]);
        $this->assertSame('resolved', DB::table('transfers')->where('id', $id)->value('receipt_status'));
        $this->assertEquals(3, DB::table('transfer_details')->where('id', $detail)->value('returned_quantity'));

        // Closed: nothing more can be received.
        $this->receipt($id, ['action' => 'receive', 'lines' => [['detail_id' => $detail, 'counted_quantity' => 3]]])->assertStatus(409);
        $this->assertSame(0.0, $this->destination());
    }

    public function test_short_receipt_written_off_leaves_the_source_unchanged_and_records_the_loss(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'receive', 'lines' => [['detail_id' => $detail, 'counted_quantity' => 2]]])->assertOk();
        $this->assertSame('partially_received', DB::table('transfers')->where('id', $id)->value('receipt_status'));

        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'loss']], ['notes' => 'قطعة ضاعت مع السواق'])->assertOk();

        $this->assertSame(2.0, $this->source());
        $this->assertSame(2.0, $this->destination());
        $row = DB::table('transfer_details')->where('id', $detail)->first();
        $this->assertEquals(1, $row->lost_quantity);
        $this->assertEquals(150, $row->lost_value); // 1 piece at cost 150
        $this->assertSame(-1.0, (float) DB::table('stock_movements')->where(['document_type' => 'transfer_loss', 'document_id' => $id])->where('quantity', '<', 0)->sum('quantity'));
        $this->assertSame(0.0, (float) DB::table('stock_movements')->where(['document_type' => 'transfer_loss', 'document_id' => $id])->sum('quantity'));
        $this->assertSame('resolved', DB::table('transfers')->where('id', $id)->value('receipt_status'));

        $show = $this->getJson("/api/transfers/{$id}")->assertOk();
        $this->assertEquals(150, $show->json('transfer.loss_value'));
        $this->assertFalse($show->json('transfer.can_resolve'));
    }

    public function test_a_write_off_needs_a_reason(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'مرفوض'])->assertOk();

        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'loss']])->assertStatus(422)->assertJsonValidationErrors('notes');

        $this->assertSame('receipt_rejected', DB::table('transfers')->where('id', $id)->value('receipt_status'));
    }

    public function test_every_outstanding_line_must_be_resolved(): void
    {
        [$id] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'مرفوض'])->assertOk();

        $this->resolve($id, [])->assertStatus(422);
        $this->assertSame(2.0, $this->source());
    }

    public function test_double_submit_resolves_once(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'مرفوض'])->assertOk();
        $version = (int) DB::table('transfers')->where('id', $id)->value('receipt_version');
        $body = ['request_id' => (string) Str::uuid(), 'version' => $version, 'lines' => [['detail_id' => $detail, 'resolution' => 'return']]];

        $this->postJson("/api/transfers/{$id}/resolve", $body)->assertOk();
        $this->postJson("/api/transfers/{$id}/resolve", $body)->assertOk();
        // A second, different request on a closed transfer is refused.
        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']], ['version' => $version])->assertStatus(409);

        $this->assertSame(5.0, $this->source());
        $this->assertSame(1, DB::table('stock_movements')->where(['document_type' => 'transfer_return', 'document_id' => $id])->count());
        $this->assertSame(1, DB::table('transfer_receipts')->where(['transfer_id' => $id, 'action' => 'resolve'])->count());
    }

    public function test_a_transfer_still_in_transit_without_any_receipt_cannot_be_resolved(): void
    {
        [$id, $detail] = $this->dispatched(3);

        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']])->assertStatus(409);
        $this->assertSame(2.0, $this->source());
    }

    public function test_without_transfer_edit_permission_or_source_access_it_is_forbidden(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'مرفوض'])->assertOk();

        // Destination receiver: can view and receive, but cannot edit transfers.
        $this->signIn($this->branchUser(['transfer_view', 'transfer_receive'], [$this->b['other']]));
        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']])->assertForbidden();

        // Editor limited to the destination branch: no access to the source.
        $this->signIn($this->branchUser(['transfer_view', 'transfer_edit', 'transfer_receive'], [$this->b['other']]));
        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']])->assertForbidden();

        $this->assertSame(2.0, $this->source());
        $this->assertSame('receipt_rejected', DB::table('transfers')->where('id', $id)->value('receipt_status'));
    }

    public function test_source_branch_editor_can_resolve(): void
    {
        [$id, $detail] = $this->dispatched(3);
        $this->receipt($id, ['action' => 'reject', 'notes' => 'مرفوض'])->assertOk();

        $this->signIn($this->branchUser(['transfer_view', 'transfer_edit'], [$this->b['warehouse']]));
        $this->resolve($id, [['detail_id' => $detail, 'resolution' => 'return']])->assertOk();

        $this->assertSame(5.0, $this->source());
    }
}
