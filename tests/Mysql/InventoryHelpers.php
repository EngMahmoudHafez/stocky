<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Shared builders for the phase-1 inventory tests. */
trait InventoryHelpers
{
    protected function supplier(): int
    {
        return DB::table('providers')->insertGetId(['name' => 'مورد القماش', 'code' => random_int(1000, 99999)]);
    }

    protected function boxUnit(int $baseUnit, float $pieces = 12): int
    {
        return DB::table('units')->insertGetId(['name' => 'كرتونة', 'ShortName' => 'ك', 'base_unit' => $baseUnit, 'operator' => '*', 'operator_value' => $pieces]);
    }

    /** A user limited to the given warehouses holding the given permissions. */
    protected function branchUser(array $permissions, array $warehouseIds, array $attributes = []): User
    {
        $user = $this->userWith($permissions, $attributes + ['record_view' => 1]);
        foreach ($warehouseIds as $id) {
            DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $id]);
        }

        return $user;
    }

    protected function setStock(int $productId, ?int $variantId, int $warehouseId, float $qty): void
    {
        DB::table('product_warehouse')
            ->where(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'product_variant_id' => $variantId])
            ->update(['qte' => $qty]);
    }

    protected function purchaseLine(array $item, int $unitId, float $qty, float $unitCost = 150, array $extra = []): array
    {
        return $extra + [
            'id' => 0, 'product_id' => $item['product'], 'product_variant_id' => $item['variant'] ?? null,
            'quantity' => $qty, 'Unit_cost' => $unitCost, 'purchase_unit_id' => $unitId,
            'tax_percent' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_Method' => '2',
            'subtotal' => $qty * $unitCost, 'imei_number' => null,
        ];
    }

    protected function purchasePayload(int $supplier, int $warehouse, array $lines, array $extra = []): array
    {
        $total = array_sum(array_column($lines, 'subtotal'));

        return $extra + [
            'date' => now()->toDateString(), 'supplier_id' => $supplier, 'warehouse_id' => $warehouse,
            'statut' => 'received', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0,
            'shipping' => 0, 'GrandTotal' => $total, 'details' => $lines,
        ];
    }

    protected function lastPurchaseId(): int
    {
        return (int) DB::table('purchases')->max('id');
    }

    /** Detail lines of a stored purchase in the shape the edit form sends back. */
    protected function storedPurchaseLines(int $purchaseId, array $overrides = []): array
    {
        return DB::table('purchase_details')->where('purchase_id', $purchaseId)->orderBy('id')->get()
            ->map(fn ($d) => ($overrides[$d->id] ?? []) + [
                'id' => $d->id, 'product_id' => $d->product_id, 'product_variant_id' => $d->product_variant_id,
                'quantity' => (float) $d->quantity, 'Unit_cost' => (float) $d->cost, 'purchase_unit_id' => $d->purchase_unit_id,
                'tax_percent' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_Method' => '2',
                'subtotal' => (float) $d->total, 'imei_number' => null, 'no_unit' => 1,
            ])->all();
    }

    /** A single (non-variant) product stocked in a warehouse. */
    protected function stockedSingle(int $warehouseId, int $unitId, float $qty, array $productAttrs = []): array
    {
        $product = DB::table('products')->insertGetId($productAttrs + [
            'type' => 'is_single', 'code' => uniqid('S'), 'name' => 'شراب قطن', 'Type_barcode' => 'CODE128',
            'cost' => 20, 'price' => 50, 'wholesale_price' => 0, 'min_price' => 0,
            'category_id' => DB::table('categories')->value('id'),
            'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 0, 'is_active' => 1,
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $product, 'warehouse_id' => $warehouseId, 'product_variant_id' => null, 'qte' => $qty, 'manage_stock' => 1,
        ]);

        return ['product' => $product, 'variant' => null];
    }
}
