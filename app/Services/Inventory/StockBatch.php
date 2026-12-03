<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\Unit;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Collects the stock changes of ONE document operation (create, edit or
 * delete of a purchase, return, adjustment, damage, transfer) and applies
 * them through StockService::move().
 *
 * Changes to the same warehouse/item are netted first, so an edit that
 * "reverses the old lines and applies the new ones" is checked on its real
 * outcome: editing a purchase from 10 to 12 pieces after 9 were sold adds 2,
 * it does not fail half-way on "-10". The stock check (no negative stock
 * unless overselling is on) therefore runs on the final balance.
 *
 * Rows are moved in a fixed order (warehouse, product, variant) so two
 * documents touching the same items lock them in the same order.
 */
final class StockBatch
{
    /** @var array<string, array{0:int,1:int,2:?int,3:float}> */
    private array $deltas = [];

    public function __construct(private string $documentType, private ?int $documentId = null) {}

    /** Add a signed change in BASE units. */
    public function add(int $warehouseId, int $productId, ?int $variantId, float $delta): self
    {
        $variantId = $variantId ?: null;
        $key = sprintf('%010d|%010d|%010d', $warehouseId, $productId, $variantId ?? 0);
        $this->deltas[$key] ??= [$warehouseId, $productId, $variantId, 0.0];
        $this->deltas[$key][3] += $delta;

        return $this;
    }

    public function forDocument(int $documentId): self
    {
        $this->documentId = $documentId;

        return $this;
    }

    /**
     * strict: never below zero, even when POS overselling is on (a write-off
     * such as damage can only remove goods the branch really holds).
     *
     * @param  array{allow_negative?:bool, reason?:string, strict?:bool}  $options
     */
    public function apply(array $options = []): void
    {
        ksort($this->deltas);
        $stock = app(StockService::class);
        $strict = ! empty($options['strict']);
        unset($options['strict']);
        foreach ($this->deltas as [$warehouseId, $productId, $variantId, $delta]) {
            if (abs($delta) < 1e-9) {
                continue;
            }
            if ($strict && $delta < 0) {
                $this->refuseBelowZero($warehouseId, $productId, $variantId, -$delta);
            }
            $stock->move($warehouseId, $productId, $variantId, round($delta, 4), $this->documentType, $this->documentId, $options);
        }
        $this->deltas = [];
    }

    private function refuseBelowZero(int $warehouseId, int $productId, ?int $variantId, float $wanted): void
    {
        if (DB::table('products')->where('id', $productId)->value('type') === 'is_service') {
            return;
        }
        $row = DB::table('product_warehouse')
            ->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('product_variant_id', $variantId), fn ($q) => $q->whereNull('product_variant_id'))
            ->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->first();
        $available = $row ? (float) $row->qte : 0.0;
        if ($row && (int) ($row->manage_stock ?? 1) !== 1) {
            return;
        }
        if ($available - $wanted < -1e-9) {
            $name = (string) DB::table('products')->where('id', $productId)->value('name');
            if ($variantId) {
                $name .= ' ('.DB::table('product_variants')->where('id', $variantId)->value('name').')';
            }
            $fmt = fn ($n) => rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
            throw ValidationException::withMessages(['stock' => app()->getLocale() === 'en'
                ? "Not enough stock for {$name}: available {$fmt($available)}, requested {$fmt($wanted)}."
                : "الكمية غير متاحة في المخزون: {$name} — المتاح {$fmt($available)}، المطلوب {$fmt($wanted)}.",
            ]);
        }
    }

    /** Net change per item (for tests / callers that need to inspect it). */
    public function deltas(): array
    {
        return array_values($this->deltas);
    }

    /**
     * Base-unit quantity of a purchase-side line (purchase, purchase return,
     * transfer): the line's unit, or the product's purchase unit when the
     * line has none.
     */
    public static function purchaseBaseQuantity(float $quantity, $unitId, int $productId): float
    {
        $unit = $unitId ? Unit::find($unitId) : null;
        if (! $unit) {
            $unitPurchaseId = Product::whereKey($productId)->value('unit_purchase_id');
            $unit = $unitPurchaseId ? Unit::find($unitPurchaseId) : null;
        }

        return app(StockService::class)->toBaseUnits($quantity, $unit);
    }
}
