<?php

namespace App\Services\Inventory;

use App\Models\Transfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refuses (422) to delete a product, a variant or a warehouse while stock is
 * still recorded against it or a stock transfer that involves it is still
 * open. Deleting used to soft-delete the product_warehouse rows with their
 * quantities, so the goods vanished from every report and could never be
 * counted, sold or transferred again.
 */
final class DeleteGuard
{
    /** Product (all variants) or one variant of it. */
    public static function product(int $productId, ?int $variantId = null): void
    {
        $name = (string) DB::table('products')->where('id', $productId)->value('name');
        if ($variantId) {
            $name .= ' ('.DB::table('product_variants')->where('id', $variantId)->value('name').')';
        }

        $stock = DB::table('product_warehouse')->whereNull('deleted_at')->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId))
            ->whereRaw('ABS(qte) > 0.0005');
        if ($stock->exists()) {
            throw ValidationException::withMessages(['stock' => __('inventory.has_stock', [
                'item' => $name, 'qty' => self::fmt((float) (clone $stock)->sum('qte')),
            ])]);
        }

        $open = DB::table('transfer_details')->where('transfer_details.product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('transfer_details.product_variant_id', $variantId))
            ->join('transfers', 'transfers.id', '=', 'transfer_details.transfer_id')
            ->where(fn ($q) => self::openTransfers($q));
        if ($open->exists()) {
            throw ValidationException::withMessages(['stock' => __('inventory.has_open_transfer', ['item' => $name])]);
        }
    }

    public static function warehouse(int $warehouseId): void
    {
        $name = (string) DB::table('warehouses')->where('id', $warehouseId)->value('name');

        $count = DB::table('product_warehouse')->whereNull('deleted_at')->where('warehouse_id', $warehouseId)
            ->whereRaw('ABS(qte) > 0.0005')->count();
        if ($count > 0) {
            throw ValidationException::withMessages(['warehouse' => __('inventory.warehouse_has_stock', ['item' => $name, 'count' => $count])]);
        }

        $open = DB::table('transfers')
            ->where(fn ($q) => $q->where('transfers.from_warehouse_id', $warehouseId)->orWhere('transfers.to_warehouse_id', $warehouseId))
            ->where(fn ($q) => self::openTransfers($q));
        if ($open->exists()) {
            throw ValidationException::withMessages(['warehouse' => __('inventory.warehouse_open_transfer', ['item' => $name])]);
        }
    }

    /**
     * A transfer is open while goods are still to be dispatched or received:
     * receiving workflow states awaiting_dispatch / in_transit /
     * partially_received, or a legacy transfer that is pending or sent and
     * not rejected.
     */
    private static function openTransfers(Builder $q): void
    {
        $q->whereNull('transfers.deleted_at')->where(fn ($q) => $q
            ->whereIn('transfers.receipt_status', [Transfer::AWAITING_DISPATCH, Transfer::IN_TRANSIT, Transfer::PARTIALLY_RECEIVED])
            ->orWhere(fn ($q) => $q->whereNull('transfers.receipt_status')
                ->whereIn('transfers.statut', ['pending', 'sent'])
                ->where(fn ($q) => $q->whereNull('transfers.approval_status')->orWhere('transfers.approval_status', '!=', 'rejected'))));
    }

    private static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }
}
