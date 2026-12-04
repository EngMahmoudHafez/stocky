<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\Unit;

/**
 * Moves the stock of a sale / sale-return document's lines through
 * StockService (row lock, server-side stock check, ledger).
 *
 * A line is anything with product_id, product_variant_id, quantity,
 * sale_unit_id and pack_multiplier (request array or detail model). The
 * quantity is converted to base units with the line's unit (falling back to
 * the product's sale unit) and pack multiplier. Lines of the same
 * product/variant are summed, and rows are moved in (product, variant)
 * order so two documents never lock the same rows in opposite order.
 *
 * Removing stock for a 'sale' respects online-store reservations (see
 * StockService 'respect_reservations'); returns and reversals do not.
 *
 * Must run inside the document's DB transaction.
 */
final class SaleStock
{
    public function __construct(private StockService $stock) {}

    /**
     * @param  iterable<array|\ArrayAccess>  $lines
     * @param  int  $sign  -1 removes stock (sale / undo a return), +1 adds it back
     */
    public function move(int $warehouseId, iterable $lines, int $sign, string $documentType, ?int $documentId, array $options = []): void
    {
        $moves = [];
        foreach ($lines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $variantId = self::variantId($line['product_variant_id'] ?? null);
            $qty = $this->baseQuantity($line);
            if ($qty <= 0) {
                continue;
            }
            $key = sprintf('%010d:%010d', $productId, $variantId ?? 0);
            $moves[$key] ??= ['product' => $productId, 'variant' => $variantId, 'qty' => 0.0];
            $moves[$key]['qty'] += $qty;
        }
        ksort($moves);
        if ($sign < 0 && $documentType === 'sale') {
            $options += ['respect_reservations' => true];
        }

        foreach ($moves as $move) {
            $this->stock->move($warehouseId, $move['product'], $move['variant'], $sign * $move['qty'], $documentType, $documentId, $options);
        }
    }

    /** Line quantity in base units (unit conversion × pack multiplier). */
    public function baseQuantity(array|\ArrayAccess $line): float
    {
        return $this->stock->toBaseUnits((float) ($line['quantity'] ?? 0), $this->unitFor($line), self::packMultiplier($line));
    }

    /** Base units contained in ONE line unit (e.g. a pack of 3 → 3). */
    public function basePerLineUnit(array|\ArrayAccess $line): float
    {
        return $this->stock->toBaseUnits(1.0, $this->unitFor($line), self::packMultiplier($line));
    }

    public function unitFor(array|\ArrayAccess $line): ?Unit
    {
        $unitId = $line['sale_unit_id'] ?? null;
        if ($unitId !== null && $unitId !== '' && ($unit = Unit::find((int) $unitId))) {
            return $unit;
        }
        $product = Product::with('unitSale')->find((int) ($line['product_id'] ?? 0));

        return $product?->unitSale;
    }

    public static function packMultiplier(array|\ArrayAccess $line): float
    {
        $multiplier = (float) ($line['pack_multiplier'] ?? 1);

        return $multiplier > 0 ? $multiplier : 1.0;
    }

    public static function variantId(mixed $value): ?int
    {
        return $value === null || $value === '' || (int) $value <= 0 ? null : (int) $value;
    }
}
