<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\StoreCoupon;
use App\Models\StoreSetting;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Lifecycle of an online order once it exists: confirm (→ one Sale + stock
 * deduction) and cancel. Every state change re-reads the order with a row
 * lock inside the transaction, so two admins (or an admin and a gateway
 * callback) acting at the same moment cannot both apply it.
 */
class OnlineOrderService
{
    public function __construct(
        private StockService $stock,
        private StockReservationService $reservations,
        private StoreCouponService $coupons
    ) {
    }

    /**
     * Confirm a pending order: create its Sale (+ payment when already paid),
     * deduct stock from the chosen warehouse and link the Sale on the order.
     * Idempotent: confirming an already-confirmed order returns its Sale.
     *
     * @return array{sale: Sale, already_confirmed: bool}
     */
    public function confirm(int $orderId, ?int $requestedWarehouseId = null): array
    {
        if ($requestedWarehouseId && ! Warehouse::whereKey($requestedWarehouseId)->whereNull('deleted_at')->exists()) {
            throw new CheckoutException('Selected warehouse not found.', 422);
        }

        return DB::transaction(function () use ($orderId, $requestedWarehouseId) {
            $order = OnlineOrder::whereKey($orderId)->lockForUpdate()->firstOrFail();

            if ($order->status !== 'pending') {
                $saleId = (int) ($order->getAttribute('sale_id') ?? 0);
                if ($order->status === 'confirmed' && $saleId && ($sale = Sale::find($saleId))) {
                    return ['sale' => $sale, 'already_confirmed' => true];
                }

                throw new CheckoutException('Only pending orders can be confirmed.', 422);
            }

            $warehouseId = $this->confirmWarehouseId($order, $requestedWarehouseId);
            $order->load('items');

            $needs = $this->baseNeeds($order);
            $shortages = $this->lockAndFindShortages($needs, $warehouseId, (int) $order->id);
            if ($shortages) {
                throw new CheckoutException('Insufficient stock for one or more items.', 422, ['items' => $shortages]);
            }

            $sale = $this->createSale($order, $warehouseId);

            foreach ($needs as $need) {
                $this->stock->move($warehouseId, $need['product_id'], $need['product_variant_id'], -$need['qty'], 'online_order', (int) $order->id, [
                    'label' => $need['name'],
                    'reason' => 'Online order '.$order->ref.' → sale '.$sale->Ref,
                ]);
            }

            // The stock is really gone now: the hold is consumed.
            $this->reservations->release((int) $order->id);

            $order->status = 'confirmed';
            $order->warehouse_id = $warehouseId;
            $order->setAttribute('sale_id', $sale->id);
            $order->save();

            return ['sale' => $sale, 'already_confirmed' => false];
        });
    }

    /**
     * Cancel a pending order (admin, customer, failed/abandoned gateway
     * payment): status → cancelled, its stock hold and coupon use are
     * released. Locks the order first; returns false (and changes nothing)
     * when the order is no longer pending — e.g. it was confirmed meanwhile.
     *
     * @param  array  $extra  extra columns to set, e.g. ['payment_status' => 'failed']
     */
    public function cancel(int $orderId, array $extra = []): bool
    {
        return DB::transaction(function () use ($orderId, $extra) {
            $order = OnlineOrder::whereKey($orderId)->lockForUpdate()->first();
            if (! $order || $order->status !== 'pending') {
                return false;
            }

            foreach ($extra as $column => $value) {
                $order->setAttribute($column, $value);
            }
            $order->status = 'cancelled';
            $order->save();

            $this->reservations->release((int) $order->id);
            $this->coupons->release((int) $order->id);

            return true;
        });
    }

    /**
     * A gateway payment landed on a pending order (or one just reopened from
     * "cancelled"): its stock hold must not expire any more, and a reopened
     * order takes back the coupon use its cancellation gave back. Runs in the
     * caller's transaction with the order row locked.
     *
     * - Hold still intact (no row expired) → kept without expiry.
     * - Hold gone or partly expired (another order may have taken that stock
     *   since) → re-reserved against what is free now, without expiry.
     *
     * Returns flag reasons for what could not be restored; the payment itself
     * is never undone (money moved: a person reviews the order).
     *
     * @return string[]
     */
    public function holdForPayment(OnlineOrder $order, bool $reopened): array
    {
        $flags = [];

        $rows = DB::table('stock_reservations')->where('online_order_id', $order->id)->lockForUpdate()->get(['expires_at']);
        $intact = $rows->isNotEmpty() && $rows->every(fn ($r) => $r->expires_at === null || now()->lt($r->expires_at));
        if ($intact) {
            $this->reservations->keep((int) $order->id);
        } else {
            $this->reservations->release((int) $order->id);
            $items = $order->items()->get()->map(fn ($i) => [
                'product_id' => (int) $i->product_id, 'product_variant_id' => $i->product_variant_id ? (int) $i->product_variant_id : null,
                'qty' => (float) $i->qty, 'is_preorder' => (bool) $i->is_preorder, 'product_name' => null,
            ])->all();
            $warehouseIds = StoreSetting::storeWarehouseIds() ?: array_filter([(int) $order->warehouse_id]);
            $booked = (int) ($order->warehouse_id ?: ($warehouseIds[0] ?? 0));
            if ($items && $warehouseIds && $booked) {
                $allowOverselling = (bool) (StoreSetting::query()->value('allow_overselling') ?? false);
                if ($this->reservations->reserve($order, $items, $warehouseIds, $booked, null, $allowOverselling)) {
                    $flags[] = 'paid_stock_short';
                }
            }
        }

        if ($reopened && $order->coupon_code && (float) $order->discount > 0) {
            $coupon = StoreCoupon::whereRaw('LOWER(code) = ?', [mb_strtolower((string) $order->coupon_code)])->first();
            try {
                if (! $coupon) {
                    throw new CheckoutException(__('messages.CouponInvalid'), 422);
                }
                $this->coupons->redeem((int) $coupon->id, $order->client_id ? (int) $order->client_id : null, (int) $order->id, (float) $order->discount);
            } catch (CheckoutException $e) {
                $flags[] = 'paid_coupon_unavailable';
            }
        }

        return $flags;
    }

    /**
     * Warehouse the sale is booked under and stock is drawn from: the
     * admin's explicit choice, then the order's booked warehouse, then the
     * store default, then the first warehouse.
     */
    private function confirmWarehouseId(OnlineOrder $order, ?int $requested): int
    {
        $warehouseId = (int) ($requested ?: ($order->warehouse_id ?: (DB::table('store_settings')->value('default_warehouse_id') ?: 0)));
        if (! $warehouseId) {
            $warehouseId = (int) Warehouse::whereNull('deleted_at')->value('id');
        }
        if (! $warehouseId) {
            throw new CheckoutException('No warehouse configured.', 422);
        }

        return $warehouseId;
    }

    /**
     * Base-unit quantity per product/variant (pre-order lines excluded),
     * summed across duplicate lines of the same variant, in a stable order
     * so concurrent confirms lock rows in the same sequence.
     *
     * @return array<string, array{product_id:int, product_variant_id:?int, qty:float, name:string}>
     */
    public function baseNeeds(OnlineOrder $order): array
    {
        $needs = [];
        foreach ($order->items as $it) {
            if ($it->is_preorder || ! $it->product_id) {
                continue;
            }
            $product = Product::find($it->product_id);
            $qty = $this->stock->toBaseUnits((float) $it->qty, $this->saleUnitForProduct($product));
            $key = $it->product_id.':'.($it->product_variant_id ?: 'p');
            if (! isset($needs[$key])) {
                $name = $product?->name ?? ('#'.$it->product_id);
                if ($it->product_variant_id && ($vName = DB::table('product_variants')->where('id', $it->product_variant_id)->value('name'))) {
                    $name .= ' - '.$vName;
                }
                $needs[$key] = [
                    'product_id' => (int) $it->product_id,
                    'product_variant_id' => $it->product_variant_id ? (int) $it->product_variant_id : null,
                    'qty' => 0.0,
                    'name' => $name,
                ];
            }
            $needs[$key]['qty'] += $qty;
        }
        uasort($needs, fn ($a, $b) => [$a['product_id'], $a['product_variant_id'] ?? 0] <=> [$b['product_id'], $b['product_variant_id'] ?? 0]);

        return $needs;
    }

    /**
     * Lock the stock rows in the warehouse and list what cannot be
     * fulfilled. Stock held by OTHER pending orders in this warehouse is
     * not available to this one, except what its own hold already covers
     * (so when on-hand fell below the holds, e.g. a POS sale, the first
     * order confirmed still gets its piece).
     */
    private function lockAndFindShortages(array $needs, int $warehouseId, int $orderId): array
    {
        if (StockService::oversellingAllowed()) {
            return [];
        }

        $shortages = [];
        foreach ($needs as $need) {
            $onHand = (float) product_warehouse::where('warehouse_id', $warehouseId)
                ->where('product_id', $need['product_id'])
                ->when($need['product_variant_id'], fn ($q) => $q->where('product_variant_id', $need['product_variant_id']), fn ($q) => $q->whereNull('product_variant_id'))
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->sum('qte');
            $others = $this->reservations->reservedByOthersIn($warehouseId, $need['product_id'], $need['product_variant_id'], $orderId);
            $own = $this->reservations->reservedByOrderIn($warehouseId, $need['product_id'], $need['product_variant_id'], $orderId);
            // The order's own hold covers its need; only the uncovered part
            // must fit in what others do not hold. On hand must cover it all.
            $uncovered = max(0.0, $need['qty'] - $own);
            $have = min($onHand, $own + max(0.0, $onHand - $others));

            if ($onHand + 1e-9 < $need['qty'] || $onHand - $others + 1e-9 < $uncovered) {
                $shortages[] = [
                    'product_id' => $need['product_id'],
                    'product_variant_id' => $need['product_variant_id'],
                    'name' => $need['name'],
                    'required' => $need['qty'],
                    'available' => $have,
                ];
            }
        }

        return $shortages;
    }

    private function createSale(OnlineOrder $order, int $warehouseId): Sale
    {
        $alreadyPaid = ($order->payment_status ?? '') === 'paid';
        $grandTotal = (float) $order->total;

        $sale = Sale::create([
            'date' => $order->date ?: now()->toDateString(),
            'time' => $order->time ?: now()->format('H:i:s'),
            'Ref' => $this->nextSaleRef(),
            'is_pos' => 0,
            'client_id' => $order->client_id,
            'warehouse_id' => $warehouseId,
            'statut' => 'completed',
            'shipping_status' => null,
            'discount' => (float) ($order->discount ?? 0),
            'shipping' => (float) ($order->shipping_cost ?? 0),
            'TaxNet' => (float) ($order->tax ?? 0),
            'tax_rate' => (float) ($order->tax_rate ?? 0),
            'GrandTotal' => $grandTotal,
            'paid_amount' => $alreadyPaid ? $grandTotal : 0,
            'payment_statut' => $alreadyPaid ? 'paid' : 'unpaid',
            'notes' => null,
            'user_id' => optional(Auth::user())->id,
        ]);

        if ($alreadyPaid) {
            DB::table('payment_sales')->insert([
                'user_id' => optional(Auth::user())->id ?? 0,
                'date' => $sale->date,
                'Ref' => $this->nextPaymentRef(),
                'sale_id' => $sale->id,
                'account_id' => null,
                'montant' => $grandTotal,
                'change' => 0,
                'payment_method_id' => $this->resolvePaymentMethodId($order->payment_method ?? 'cod'),
                'notes' => 'Auto-created from online order '.($order->ref ?? '#'.$order->id),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($order->items as $it) {
            $product = Product::find($it->product_id);
            $unit = $this->saleUnitForProduct($product);
            $qty = (float) $it->qty;
            $lineTotal = $it->line_total !== null ? (float) $it->line_total : round((float) $it->price * $qty, 2);

            // Stocky reads a detail as (price − discount) [+ TaxNet % when
            // tax_method is exclusive]. Orders placed with the unified price
            // keep the list price, the per-unit discount and the product tax,
            // so that maths gives back exactly the unit price charged. Older
            // orders (no list_price) record the charged price as-is, so the
            // product discount is never applied a second time.
            $listPrice = $it->getAttribute('list_price');
            $priced = $listPrice !== null
                ? ['price' => (float) $listPrice, 'discount' => (float) $it->discount, 'TaxNet' => (float) $it->TaxNet, 'tax_method' => (string) ($it->tax_method ?: '1')]
                : ['price' => (float) $it->price, 'discount' => 0.0, 'TaxNet' => 0.0, 'tax_method' => '1'];

            SaleDetail::create($priced + [
                'date' => $sale->date,
                'sale_id' => $sale->id,
                'sale_unit_id' => $unit ? $unit->id : null,
                'quantity' => $qty,
                'discount_method' => '2',
                'product_id' => (int) $it->product_id,
                'product_variant_id' => $it->product_variant_id ?: null,
                'total' => $lineTotal,
            ]);
        }

        return $sale;
    }

    public function saleUnitForProduct(?Product $p): ?Unit
    {
        if (! $p) {
            return null;
        }
        $unitId = $p->unit_sale_id ?? $p->unit_id ?? null;

        return $unitId ? Unit::find($unitId) : null;
    }

    /** Map the online payment_method to a payment_methods.id (created on the fly when missing). */
    private function resolvePaymentMethodId(string $method): int
    {
        $nameMap = ['credit_card' => 'Credit Card', 'mobile_money' => 'Mobile Money', 'cod' => 'Cash on Delivery'];
        $name = $nameMap[$method] ?? $nameMap['cod'];

        // Credit Card is id=1 in the original seed.
        if ($method === 'credit_card') {
            return 1;
        }

        $row = DB::table('payment_methods')->whereNull('deleted_at')->whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
        if ($row) {
            return (int) $row->id;
        }

        return (int) DB::table('payment_methods')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Same locked series as every other sale payment (INV/SL_…). */
    private function nextPaymentRef(): string
    {
        return app(\App\Http\Controllers\PaymentSalesController::class)->getNumberOrder();
    }

    /** Same locked series as POS / invoice sales: sales.Ref is unique. */
    private function nextSaleRef(): string
    {
        return app(\App\Http\Controllers\SalesController::class)->getNumberOrder();
    }
}
