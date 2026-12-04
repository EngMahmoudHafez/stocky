<?php

namespace App\Services;

use App\Models\product_warehouse;
use App\Models\Transfer;
use App\Models\TransferDetail;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferReceiving
{
    public function dispatch(Transfer $transfer, int $userId): void
    {
        $this->lockWarehouse($transfer->from_warehouse_id);
        Warehouse::whereNull('deleted_at')->findOrFail($transfer->to_warehouse_id);
        $details = $transfer->details()->with('product')->orderBy('product_id')->orderBy('product_variant_id')->get();
        if ($details->isEmpty()) {
            $this->invalid('details', 'empty');
        }

        foreach ($details as $detail) {
            $this->dispatchLine($transfer, $detail);
        }

        $transfer->receipt_status = Transfer::IN_TRANSIT;
        $transfer->statut = 'sent';
        $transfer->dispatched_by = $userId;
        $transfer->dispatched_at = now();
        $transfer->approval_status = 'approved';
        $transfer->save();
    }

    private function dispatchLine(Transfer $transfer, TransferDetail $detail): void
    {
        if ($detail->product?->is_batch_tracked) {
            $this->invalid('details', 'batch_workflow');
        }

        $unit = Unit::find($detail->purchase_unit_id ?? $detail->product?->unit_purchase_id);
        $stock = $this->stockRow($detail, $transfer->from_warehouse_id);

        if (! $unit || $unit->operator_value <= 0 || $detail->quantity <= 0 || ! $stock?->manage_stock) {
            $this->invalid('details', 'invalid_stock');
        }

        $stockQuantity = round($unit->operator === '/'
            ? $detail->quantity / $unit->operator_value
            : $detail->quantity * $unit->operator_value, 3);
        if ($stockQuantity <= 0 || $stock->qte < $stockQuantity) {
            $this->invalid('details', 'insufficient_stock');
        }

        // Through StockService so the dispatch is in the stock ledger.
        app(StockService::class)->move($transfer->from_warehouse_id, $detail->product_id, $detail->product_variant_id,
            -$stockQuantity, 'transfer', $transfer->id, ['reason' => 'dispatch']);
        $detail->dispatched_stock_quantity = $stockQuantity;
        $detail->save();
    }

    public function record(Transfer $transfer, int $userId, array $receipt): void
    {
        if ($transfer->receipts()->where('request_id', $receipt['request_id'])->exists()) {
            return;
        }
        abort_unless($transfer->awaitsReceipt() && $transfer->receipt_version === (int) $receipt['version'], 409, __('transfers.stale_receipt'));

        $this->lockWarehouse($transfer->to_warehouse_id);
        $pending = $transfer->details()->whereColumn('received_quantity', '<', 'quantity')->orderBy('id')->get();
        $counts = collect($receipt['lines'] ?? [])->pluck('counted_quantity', 'detail_id');
        $reject = $receipt['action'] === 'reject';
        $pendingIds = $pending->pluck('id');
        if ($counts->keys()->diff($pendingIds)->isNotEmpty() || (! $reject && $counts->count() !== $pendingIds->count())) {
            $this->invalid('lines', 'missing_counts');
        }

        $notes = trim($receipt['notes'] ?? '');
        if ($notes === '' && ($reject || $counts->sum() <= 0)) {
            $this->invalid('notes', 'notes_required');
        }

        $lines = $pending->map(fn (TransferDetail $detail) => $this->recordLine(
            $transfer,
            $detail,
            isset($counts[$detail->id]) ? (float) $counts[$detail->id] : null,
            $reject
        ));

        $transfer->receipts()->create([
            'user_id' => $userId,
            'request_id' => $receipt['request_id'],
            'action' => $receipt['action'],
            'notes' => $notes ?: null,
            'lines' => $lines->all(),
        ]);

        $this->updateReceiptStatus($transfer, $lines->sum('remaining_quantity'), $reject);
    }

    private function recordLine(Transfer $transfer, TransferDetail $detail, ?float $counted, bool $reject): array
    {
        $remaining = round($detail->quantity - $detail->received_quantity, 3);
        $accepted = $reject ? 0 : min($remaining, $counted);

        if ($accepted > 0) {
            $previous = $detail->received_quantity;
            $detail->received_quantity = round($previous + $accepted, 3);
            $stockQuantity = $this->stockAt($detail, $detail->received_quantity) - $this->stockAt($detail, $previous);
            $this->creditDestination($transfer, $detail, round($stockQuantity, 3));
            $detail->save();
        }

        return [
            'detail_id' => $detail->id,
            'expected_quantity' => $remaining,
            'counted_quantity' => $counted,
            'accepted_quantity' => $accepted,
            'variance' => $counted === null ? null : round($counted - $remaining, 3),
            'remaining_quantity' => round($remaining - $accepted, 3),
        ];
    }

    private function updateReceiptStatus(Transfer $transfer, float $remaining, bool $reject): void
    {
        $transfer->receipt_status = match (true) {
            $reject => Transfer::RECEIPT_REJECTED,
            $remaining <= 0 => Transfer::RECEIVED,
            $transfer->details()->where('received_quantity', '>', 0)->exists() => Transfer::PARTIALLY_RECEIVED,
            default => Transfer::IN_TRANSIT,
        };
        $transfer->statut = $transfer->receipt_status === Transfer::RECEIVED ? 'completed' : 'sent';
        $transfer->receipt_version++;
        $transfer->save();
    }

    /**
     * Close a rejected / short-received transfer. The source was debited at
     * dispatch; each outstanding line is either returned to the source
     * (transfer_return, +qty) or written off as transit loss (transfer_loss:
     * a +qty/-qty pair at the source so the ledger shows the write-off while
     * the balance stays unchanged), valued at the item's current cost.
     *
     * Idempotent per request_id; the caller locks the transfer and checks
     * transfer_edit + source-warehouse access.
     *
     * @param  array{request_id:string, version:int, notes?:?string, lines:array<array{detail_id:int, resolution:string}>}  $resolution
     */
    public function resolve(Transfer $transfer, int $userId, array $resolution): void
    {
        if ($transfer->receipts()->where('request_id', $resolution['request_id'])->exists()) {
            return;
        }
        abort_unless($transfer->awaitsResolution() && $transfer->receipt_version === (int) $resolution['version'], 409, __('transfers.not_resolvable'));

        $this->lockWarehouse($transfer->from_warehouse_id);
        $outstanding = $transfer->details()->with('product')->orderBy('product_id')->orderBy('product_variant_id')->orderBy('id')->get()
            ->filter(fn (TransferDetail $detail) => $detail->outstandingQuantity() > 0)->values();
        $choices = collect($resolution['lines'] ?? [])->pluck('resolution', 'detail_id');
        if ($outstanding->isEmpty() || $choices->keys()->map(fn ($id) => (int) $id)->sort()->values()->all() !== $outstanding->pluck('id')->sort()->values()->all()) {
            $this->invalid('lines', 'resolve_every_line');
        }

        $notes = trim((string) ($resolution['notes'] ?? ''));
        if ($notes === '' && $choices->contains('loss')) {
            $this->invalid('notes', 'loss_reason_required');
        }

        $stock = app(StockService::class);
        $lines = $outstanding->map(function (TransferDetail $detail) use ($transfer, $choices, $notes, $stock) {
            $quantity = $detail->outstandingQuantity();
            $settled = $detail->quantity - $quantity;
            $stockQuantity = round($this->stockAt($detail, $detail->quantity) - $this->stockAt($detail, $settled), 3);
            $loss = $choices[$detail->id] === 'loss';
            $unitCost = 0.0;
            $lostValue = 0.0;

            if ($loss) {
                $unitCost = $this->baseUnitCost($detail);
                $lostValue = round($stockQuantity * $unitCost, 2);
                $stock->move($transfer->from_warehouse_id, $detail->product_id, $detail->product_variant_id,
                    $stockQuantity, 'transfer_loss', $transfer->id, ['reason' => 'in transit']);
                $stock->move($transfer->from_warehouse_id, $detail->product_id, $detail->product_variant_id,
                    -$stockQuantity, 'transfer_loss', $transfer->id, ['allow_negative' => true, 'reason' => mb_substr('write-off: '.$notes, 0, 255)]);
                $detail->lost_quantity = round((float) $detail->lost_quantity + $quantity, 3);
                $detail->lost_value = round((float) $detail->lost_value + $lostValue, 2);
            } else {
                $stock->move($transfer->from_warehouse_id, $detail->product_id, $detail->product_variant_id,
                    $stockQuantity, 'transfer_return', $transfer->id, ['reason' => 'return to source']);
                $detail->returned_quantity = round((float) $detail->returned_quantity + $quantity, 3);
            }
            $detail->save();

            return [
                'detail_id' => $detail->id,
                'expected_quantity' => $quantity,
                'resolution' => $loss ? 'loss' : 'return',
                'stock_quantity' => $stockQuantity,
                'unit_cost' => $unitCost,
                'lost_value' => $lostValue,
            ];
        });

        $transfer->receipts()->create([
            'user_id' => $userId,
            'request_id' => $resolution['request_id'],
            'action' => 'resolve',
            'notes' => $notes ?: null,
            'lines' => $lines->all(),
        ]);

        $transfer->receipt_status = Transfer::RESOLVED;
        $transfer->statut = 'completed';
        $transfer->resolved_by = $userId;
        $transfer->resolved_at = now();
        $transfer->receipt_version++;
        $transfer->save();
    }

    /** Current cost of one base unit (variant cost, else product cost). */
    private function baseUnitCost(TransferDetail $detail): float
    {
        $variantCost = $detail->product_variant_id
            ? (float) DB::table('product_variants')->where('id', $detail->product_variant_id)->value('cost')
            : 0.0;

        return $variantCost > 0 ? $variantCost : (float) ($detail->product?->cost ?? 0);
    }

    private function creditDestination(Transfer $transfer, TransferDetail $detail, float $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        // StockService creates the destination row when it is missing.
        app(StockService::class)->move($transfer->to_warehouse_id, $detail->product_id, $detail->product_variant_id,
            $quantity, 'transfer', $transfer->id, ['reason' => 'receive']);
    }

    private function stockAt(TransferDetail $detail, float $quantity): float
    {
        // Round the cumulative credit so split receipts add up to the original dispatch.
        return round($detail->dispatched_stock_quantity * ($quantity / $detail->quantity), 3);
    }

    private function stockRow(TransferDetail $detail, int $warehouseId): ?product_warehouse
    {
        return product_warehouse::whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $detail->product_id)
            ->where('product_variant_id', $detail->product_variant_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function lockWarehouse(int $warehouseId): void
    {
        Warehouse::whereNull('deleted_at')->lockForUpdate()->findOrFail($warehouseId);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('transfers.'.$message)]);
    }
}
