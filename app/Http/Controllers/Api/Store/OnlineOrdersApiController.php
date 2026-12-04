<?php

namespace App\Http\Controllers\Api\Store;

use App\Http\Controllers\Controller;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\StoreSetting;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\CheckoutException;
use App\Services\OnlineOrderInvoiceService;
use App\Services\OnlineOrderService;
use App\Services\ShipmentTracking;
use App\Services\StockReservationService;
use DB;
use Illuminate\Http\Request;

class OnlineOrdersApiController extends Controller
{
    /**
     * GET /store/orders/{id}/invoice — admin downloads an order invoice.
     */
    public function invoice(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', StoreSetting::class);

        $order = OnlineOrder::findOrFail($id);

        try {
            return app(OnlineOrderInvoiceService::class)
                ->pdf($order)
                ->download('invoice-'.$order->ref.'.pdf');
        } catch (CheckoutException $e) {
            return $e->toResponse();
        }
    }

    /**
     * GET /store/orders
     * Query: page, per_page, q (Ref or customer), from, to, sort, dir
     * Note: online orders don’t have per-row status yet — we return "ordered".
     */
    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', StoreSetting::class);
        $q = trim((string) $request->query('q', ''));
        $from = $request->query('from');            // YYYY-MM-DD
        $to = $request->query('to');              // YYYY-MM-DD
        $statusFilter = trim((string) $request->query('status', ''));
        $preorderFilter = $request->query('preorder', '');
        $sort = $request->query('sort', 'created_at');
        $dir = $request->query('dir', 'desc');
        $per = max(1, min(200, (int) $request->query('per_page', 10)));

        $allowedSort = ['date', 'created_at', 'total', 'ref', 'id'];

        $orders = OnlineOrder::query()
            ->with('client')
            ->when($q !== '', function ($qq) use ($q) {
                $qq->where(function ($w) use ($q) {
                    $w->where('ref', 'like', "%{$q}%")
                        ->orWhereHas('client', function ($c) use ($q) {
                            $c->where('name', 'like', "%{$q}%")
                                ->orWhere('email', 'like', "%{$q}%")
                                ->orWhere('phone', 'like', "%{$q}%");
                        });
                });
            })
            ->when($statusFilter !== '' && in_array($statusFilter, OnlineOrder::STATUSES, true),
                fn ($qq) => $qq->where('status', $statusFilter))
            ->when($preorderFilter === 'yes', fn ($qq) => $qq->where('has_preorder_items', true))
            ->when($preorderFilter === 'no', fn ($qq) => $qq->where(function ($w) {
                $w->where('has_preorder_items', false)->orWhereNull('has_preorder_items');
            }))
            ->when($from, fn ($qq) => $qq->whereDate('date', '>=', $from))
            ->when($to, fn ($qq) => $qq->whereDate('date', '<=', $to))
            ->when(in_array($sort, $allowedSort, true),
                fn ($qq) => $qq->orderBy($sort, $dir),
                fn ($qq) => $qq->latest())
            ->paginate($per);

        $data = $orders->getCollection()->map(function (OnlineOrder $o) {
            return [
                'id' => $o->id,
                'code' => $o->ref,
                'customer_name' => $o->customer_name ?: optional($o->client)->name,
                'status' => $o->status,
                'has_preorder_items' => (bool) $o->has_preorder_items,
                'total' => (float) $o->total,
                'payment_method' => $o->payment_method ?? 'cod',
                'payment_status' => $o->payment_status ?? 'pending',
                'is_flagged' => (bool) $o->is_flagged,
                'flag_reason' => $o->flag_reason,
                'is_guest' => (bool) $o->is_guest,
                'tracking_number' => $o->tracking_number,
                'created_at' => optional($o->created_at)->toDateTimeString() ?? (string) $o->date,
            ];
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'total' => $orders->total(),
                'page' => $orders->currentPage(),
                'pages' => $orders->lastPage(),
            ],
        ]);
    }

    /**
     * GET /store/orders/{id}
     * Returns header + items for details view
     */
    public function show(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', StoreSetting::class);
        $order = OnlineOrder::with(['items.product', 'items.productVariant', 'client', 'warehouse'])
            ->findOrFail($id);

        $subtotal = $order->subtotal !== null && (float) $order->subtotal > 0
            ? (float) $order->subtotal
            : (float) $order->items->sum(function ($i) {
                return (float) $i->price * (float) $i->qty;
            });

        return response()->json([
            'id' => $order->id,
            'code' => $order->ref,
            'status' => $order->status,
            'has_preorder_items' => (bool) $order->has_preorder_items,
            'shipping_status' => null,
            'customer_name' => $order->customer_name ?: optional($order->client)->name,
            'customer_email' => $order->customer_email ?: optional($order->client)->email,
            'customer_phone' => $order->customer_phone ?: optional($order->client)->phone,
            'customer_address' => $order->shipping_address ?: optional($order->client)->adresse,
            'shipping_city' => $order->shipping_city,
            'shipping_state' => $order->shipping_state,
            'shipping_zip' => $order->shipping_zip,
            'shipping_country' => $order->shipping_country,

            // NEW
            'warehouse_id' => $order->warehouse_id,
            'warehouse_name' => optional($order->warehouse)->name,

            'subtotal' => $subtotal,
            'tax' => (float) $order->tax,
            'tax_rate' => (float) $order->tax_rate,
            'shipping' => (float) $order->shipping_cost,
            'shipping_method_name' => $order->shipping_method_name,
            'discount' => (float) $order->discount,
            'coupon_code' => $order->coupon_code,
            'total' => (float) $order->total,

            'is_flagged' => (bool) $order->is_flagged,
            'flag_reason' => $order->flag_reason,

            // Phase 4 – W2-C: guest orders + shipment tracking
            'is_guest' => (bool) $order->is_guest,
            'carrier_name' => $order->carrier_name,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url,
            'shipped_at' => optional($order->shipped_at)->toDateTimeString(),
            'carriers' => app(ShipmentTracking::class)->carriers(),
            'whatsapp_confirm_url' => app(\App\Services\StoreWhatsApp::class)->confirmUrl($order),

            'payment_method' => $order->payment_method ?? 'cod',
            'payment_status' => $order->payment_status ?? 'pending',

            'items' => $order->items->map(function ($d) {
                $name = optional($d->product)->name ?? ('#'.$d->product_id);
                $variant = optional($d->productVariant)->name;

                return [
                    'id' => $d->id,
                    'product_id' => $d->product_id,
                    'product_variant_id' => $d->product_variant_id,
                    'name' => $variant ? ($name.' - '.$variant) : $name,
                    'qty' => (float) $d->qty,
                    'price' => (float) $d->price,
                    'line_total' => (float) $d->line_total,
                    'is_preorder' => (bool) $d->is_preorder,
                ];
            })->values(),
        ]);
    }

    /**
     * GET /store/orders/{id}/confirm-options — warehouses the admin can book
     * the sale under, each with its availability for this order's items
     * (pre-order lines excluded). Store-enabled warehouses are listed first.
     * Powers the confirm dialog.
     */
    public function confirmOptions(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'view', StoreSetting::class);

        $order = OnlineOrder::with(['items.product', 'items.productVariant'])->findOrFail($id);

        // Base quantities needed per line (sale-unit aware).
        $lines = [];
        foreach ($order->items as $it) {
            if ($it->is_preorder) {
                continue;
            }
            $product = $it->product;
            $unit = $this->saleUnitForProduct($product);
            $name = $product?->name ?? ('#'.$it->product_id);
            if ($it->productVariant?->name) {
                $name .= ' - '.$it->productVariant->name;
            }
            $lines[] = [
                'product_id' => (int) $it->product_id,
                'product_variant_id' => $it->product_variant_id ? (int) $it->product_variant_id : null,
                'name' => $name,
                'required' => $this->requiredBaseQty($it->qty, $unit),
            ];
        }

        $storeIds = StoreSetting::storeWarehouseIds();
        $warehouses = Warehouse::whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->sortBy(fn ($w) => in_array((int) $w->id, $storeIds, true) ? 0 : 1)
            ->values();

        // qte keyed by warehouse:product:variant (summed across duplicate rows),
        // minus what OTHER pending orders hold in that warehouse.
        $stock = [];
        if ($lines) {
            $productIds = array_column($lines, 'product_id');
            product_warehouse::where('deleted_at', '=', null)
                ->whereIn('warehouse_id', $warehouses->pluck('id'))
                ->whereIn('product_id', $productIds)
                ->get(['warehouse_id', 'product_id', 'product_variant_id', 'qte'])
                ->each(function ($r) use (&$stock) {
                    $key = $r->warehouse_id.':'.$r->product_id.':'.($r->product_variant_id ?: 'p');
                    $stock[$key] = ($stock[$key] ?? 0.0) + (float) $r->qte;
                });
            $reservations = app(StockReservationService::class);
            foreach ($warehouses as $w) {
                foreach ($reservations->reservedMap([(int) $w->id], $productIds, (int) $order->id) as $pv => $held) {
                    $stock[$w->id.':'.$pv] = ($stock[$w->id.':'.$pv] ?? 0.0) - $held;
                }
            }
        }

        $options = $warehouses->map(function ($w) use ($lines, $stock, $storeIds) {
            $shortages = [];
            foreach ($lines as $l) {
                $key = $w->id.':'.$l['product_id'].':'.($l['product_variant_id'] ?: 'p');
                $available = $stock[$key] ?? 0.0;
                if ($available < $l['required']) {
                    $shortages[] = [
                        'name' => $l['name'],
                        'required' => $l['required'],
                        'available' => $available,
                    ];
                }
            }

            return [
                'id' => (int) $w->id,
                'name' => $w->name,
                'store_enabled' => in_array((int) $w->id, $storeIds, true),
                'can_fulfil' => empty($shortages),
                'shortages' => $shortages,
            ];
        })->values();

        return response()->json([
            'order_warehouse_id' => $order->warehouse_id ? (int) $order->warehouse_id : null,
            'warehouses' => $options,
        ]);
    }

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'manageOrders', StoreSetting::class);
        $data = $request->validate([
            'status' => ['required', \Illuminate\Validation\Rule::in(OnlineOrder::STATUSES)],
            // Confirm only: the warehouse the admin books the sale under.
            'warehouse_id' => ['nullable', 'integer'],
        ]);

        $order = OnlineOrder::with(['items'])->findOrFail($id);
        $newStatus = $data['status'];

        // Fast path: no-op
        if ($order->status === $newStatus) {
            return response()->json(['ok' => true, 'status' => $order->status]);
        }

        // Reject any transition that is not part of the defined lifecycle.
        if (! OnlineOrder::canTransition($order->status, $newStatus)) {
            return response()->json([
                'error' => __('messages.InvalidStatusTransition', [
                    'from' => $order->status,
                    'to' => $newStatus,
                ]),
            ], 422);
        }

        // ---- SHIP / DELIVER (fulfilment; stock already committed at confirm) ----
        if (in_array($newStatus, ['shipped', 'delivered'], true)) {
            $order->status = $newStatus;
            if ($newStatus === 'delivered') {
                $order->delivered_at = now(); // starts the return window
            }
            if ($newStatus === 'shipped') {
                $order->shipped_at = now();
            }
            $order->save();

            if ($newStatus === 'shipped') {
                app(ShipmentTracking::class)->sendShippedEmail($order);
            }

            return response()->json(['ok' => true, 'status' => $newStatus]);
        }

        // ---- CANCEL (only from pending) ----
        // Releases the order's stock hold and coupon use; refuses when the
        // order was confirmed meanwhile.
        if ($newStatus === 'cancelled') {
            if (! app(OnlineOrderService::class)->cancel((int) $order->id)) {
                return response()->json(['error' => 'Only pending orders can be cancelled.'], 422);
            }

            return response()->json(['ok' => true, 'status' => 'cancelled']);
        }

        // ---- CONFIRM (only from pending) → create Sale, decrement stock ----
        // The service re-reads the order under a row lock inside its
        // transaction, so two confirms at the same moment cannot both create
        // a Sale (the second one gets the first one's Sale back).
        if ($newStatus === 'confirmed') {
            try {
                $result = app(OnlineOrderService::class)->confirm((int) $order->id, (int) ($data['warehouse_id'] ?? 0) ?: null);
            } catch (CheckoutException $e) {
                return $e->toResponse();
            }

            return response()->json([
                'ok' => true,
                'status' => 'confirmed',
                'sale_id' => $result['sale']->id,
                'sale_ref' => $result['sale']->Ref,
            ]);
        }

        // Fallback (shouldn’t hit)
        return response()->json(['error' => 'Unsupported transition.'], 422);
    }

    /**
     * PATCH /store/orders/{id}/tracking — Phase 4 – W2-C. Carrier + tracking
     * number (the link is built from the carrier's template in the store
     * settings). ship=true also moves a confirmed order to "shipped" and
     * emails the customer.
     */
    public function tracking(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'manageOrders', StoreSetting::class);
        $data = $request->validate([
            'carrier_name' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100', 'regex:/^[\pL\pN\-_.\/# ]+$/u'],
            'ship' => ['nullable', 'boolean'],
        ]);

        $tracking = app(ShipmentTracking::class);
        $justShipped = ! empty($data['ship']);
        try {
            $order = DB::transaction(function () use ($id, $data, $tracking, $justShipped) {
                $order = OnlineOrder::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($order->status === 'cancelled') {
                    throw new CheckoutException(__('storefront.tracking_cancelled_order'), 422);
                }
                if ($justShipped && $order->status !== 'confirmed') {
                    throw new CheckoutException(__('messages.InvalidStatusTransition', ['from' => $order->status, 'to' => 'shipped']), 422);
                }

                $carrier = trim((string) ($data['carrier_name'] ?? '')) ?: null;
                $number = trim((string) ($data['tracking_number'] ?? '')) ?: null;
                $order->carrier_name = $carrier;
                $order->tracking_number = $number;
                $order->tracking_url = $tracking->urlFor($carrier, $number);
                if ($justShipped) {
                    $order->status = 'shipped';
                    $order->shipped_at = now();
                }
                $order->save();

                return $order;
            });
        } catch (CheckoutException $e) {
            return $e->toResponse();
        }
        if ($justShipped) {
            $tracking->sendShippedEmail($order);
        }

        return response()->json([
            'ok' => true,
            'status' => $order->status,
            'carrier_name' => $order->carrier_name,
            'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url,
            'shipped_at' => optional($order->shipped_at)->toDateTimeString(),
        ]);
    }

    /**
     * Convert a sold quantity into "base" stock quantity by applying the sale unit operator.
     * Mirrors your normal sale logic:
     * - if unit.operator == '/' → qty / unit.operator_value
     * - else                   → qty * unit.operator_value
     */
    protected function requiredBaseQty($qty, ?Unit $unit): float
    {
        $q = (float) $qty;
        if (! $unit) {
            return $q;
        }
        $op = $unit->operator ?? '*';
        $v = (float) ($unit->operator_value ?: 1);
        if ($v <= 0) {
            $v = 1;
        }

        return $op === '/' ? ($q / $v) : ($q * $v);
    }

    /**
     * Best-effort: pick a sale unit from the product if present.
     * Tries common attribute names safely; returns null if none.
     */
    protected function saleUnitForProduct(?Product $p): ?Unit
    {
        if (! $p) {
            return null;
        }
        $unitId = $p->sale_unit_id ?? $p->unit_sale_id ?? $p->unit_id ?? null;

        return $unitId ? Unit::find($unitId) : null;
    }
}
