<?php

namespace App\Services;

use App\Models\StockMovement;
use App\Models\Unit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ONE way to change product_warehouse.qte.
 *
 * Every document that moves stock (sale, POS sale, returns, purchases,
 * adjustments, damage, transfers, online orders) used to read the row,
 * change the number in PHP and save it — no lock, no stock check on the
 * server, no record of who did it. Two branches selling the last piece at
 * the same moment both "succeeded" and one deduction was lost.
 *
 * move():
 * - must run inside a DB transaction (the caller's document transaction);
 * - locks the row (SELECT … FOR UPDATE), so concurrent moves queue up;
 * - refuses to go below zero unless overselling is allowed in POS settings
 *   or the caller passes ['allow_negative' => true] (e.g. reversing a
 *   document whose stock has since been sold);
 * - applies the change with an atomic UPDATE;
 * - writes a stock_movements row (who, what document, delta, balance after).
 *
 * Quantities are in BASE units: convert with toBaseUnits() first.
 */
final class StockService
{
    /**
     * @param  float  $delta  signed base-unit quantity (+ adds stock, - removes it)
     * @param  string  $documentType  e.g. 'sale', 'sale_return', 'purchase', 'adjustment'
     * @param  array{allow_negative?:bool, reason?:string, label?:string, create_missing?:bool}  $options
     * @return float  balance after the move
     */
    public function move(int $warehouseId, int $productId, ?int $variantId, float $delta, string $documentType, ?int $documentId = null, array $options = []): float
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('StockService::move() must run inside a DB transaction.');
        }
        if (abs($delta) < 1e-9 || $this->isService($productId)) {
            return $this->balance($warehouseId, $productId, $variantId);
        }

        $row = $this->lockedRow($warehouseId, $productId, $variantId);
        if (! $row) {
            if ($delta < 0 && ! $this->negativeAllowed($options)) {
                $this->refuse($productId, $variantId, 0.0, -$delta, $options);
            }
            if (($options['create_missing'] ?? true) === false) {
                throw new \RuntimeException("No stock row for product {$productId} in warehouse {$warehouseId}.");
            }
            DB::table('product_warehouse')->insert([
                'product_id' => $productId, 'warehouse_id' => $warehouseId, 'product_variant_id' => $variantId,
                'qte' => 0, 'manage_stock' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = $this->lockedRow($warehouseId, $productId, $variantId);
        }

        $current = (float) $row->qte;
        $managed = ! property_exists($row, 'manage_stock') || (int) ($row->manage_stock ?? 1) === 1;
        if ($delta < 0 && $managed && $current + $delta < -1e-9 && ! $this->negativeAllowed($options)) {
            $this->refuse($productId, $variantId, $current, -$delta, $options);
        }

        DB::table('product_warehouse')->where('id', $row->id)->update([
            'qte' => DB::raw('qte + '.number_format($delta, 4, '.', '')),
            'updated_at' => now(),
        ]);
        $after = round($current + $delta, 4);

        StockMovement::create([
            'warehouse_id' => $warehouseId, 'product_id' => $productId, 'product_variant_id' => $variantId,
            'quantity' => $delta, 'quantity_after' => $after,
            'document_type' => $documentType, 'document_id' => $documentId,
            'user_id' => Auth::id(), 'reason' => $options['reason'] ?? null, 'created_at' => now(),
        ]);

        return $after;
    }

    /**
     * Make the balance equal $target (stock pulled from an external channel,
     * counts): the difference from the locked current balance is moved and
     * logged like any other movement. Never refused for going negative.
     *
     * @return float  balance after
     */
    public function setBalance(int $warehouseId, int $productId, ?int $variantId, float $target, string $documentType, ?int $documentId = null, array $options = []): float
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('StockService::setBalance() must run inside a DB transaction.');
        }
        $row = $this->lockedRow($warehouseId, $productId, $variantId);
        $current = $row ? (float) $row->qte : 0.0;

        return $this->move($warehouseId, $productId, $variantId, round($target - $current, 4), $documentType, $documentId, ['allow_negative' => true] + $options);
    }

    /**
     * Convert a document quantity to base units: a sale/purchase unit with
     * operator '*' (box of 12) multiplies, '/' (gram of a kg) divides; a
     * pack multiplies on top.
     */
    public function toBaseUnits(float $quantity, ?Unit $unit, float $packMultiplier = 1.0): float
    {
        $qty = $quantity * ($packMultiplier > 0 ? $packMultiplier : 1.0);
        if (! $unit || ! (float) $unit->operator_value) {
            return $qty;
        }

        return $unit->operator === '/' ? $qty / (float) $unit->operator_value : $qty * (float) $unit->operator_value;
    }

    /** Current balance (no lock). */
    public function balance(int $warehouseId, int $productId, ?int $variantId): float
    {
        return (float) $this->rowQuery($warehouseId, $productId, $variantId)->value('qte');
    }

    public static function oversellingAllowed(): bool
    {
        return (bool) (DB::table('pos_settings')->whereNull('deleted_at')->value('allow_overselling') ?? false);
    }

    private function negativeAllowed(array $options): bool
    {
        return ! empty($options['allow_negative']) || self::oversellingAllowed();
    }

    private function lockedRow(int $warehouseId, int $productId, ?int $variantId): ?object
    {
        return $this->rowQuery($warehouseId, $productId, $variantId)->lockForUpdate()->first();
    }

    private function rowQuery(int $warehouseId, int $productId, ?int $variantId)
    {
        return DB::table('product_warehouse')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
            ->whereNull('deleted_at')
            ->orderBy('id');
    }

    private function isService(int $productId): bool
    {
        return DB::table('products')->where('id', $productId)->value('type') === 'is_service';
    }

    /** Throws a 422 naming the item, in Arabic and English. */
    private function refuse(int $productId, ?int $variantId, float $available, float $wanted, array $options): void
    {
        $name = $options['label'] ?? (string) DB::table('products')->where('id', $productId)->value('name');
        if ($variantId) {
            $variant = DB::table('product_variants')->where('id', $variantId)->value('name');
            $name = $variant ? "{$name} ({$variant})" : $name;
        }
        $fmt = fn ($n) => rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');

        throw ValidationException::withMessages([
            'stock' => app()->getLocale() === 'en'
                ? "Not enough stock for {$name}: available {$fmt($available)}, requested {$fmt($wanted)}."
                : "الكمية غير متاحة في المخزون: {$name} — المتاح {$fmt($available)}، المطلوب {$fmt($wanted)}.",
        ]);
    }
}
