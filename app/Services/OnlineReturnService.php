<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderReturn;
use App\Models\Product;
use App\Models\Unit;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cancellations, returns and refunds for online orders.
 *
 * Eligibility is enforced here (order state + return window + returnable items).
 * Customers may only *request*; a refund is only ever performed by an admin
 * through approve(), never by the customer.
 */
class OnlineReturnService
{
    public function __construct(private WalletService $wallets, private OnlineOrderService $orders)
    {
    }

    /** A product is returnable unless flagged non-returnable or it is a service. */
    public function isProductReturnable(?Product $product): bool
    {
        if (! $product) {
            return false;
        }
        if ((string) $product->type === 'is_service') {
            return false;
        }

        return (bool) ($product->is_returnable ?? true);
    }

    /** Can this order be cancelled by the customer right now? */
    public function cancelEligibility(OnlineOrder $order): array
    {
        $s = StoreSetting::first();

        if (! ($s->allow_cancellations ?? true)) {
            return ['ok' => false, 'reason' => 'cancellations_disabled'];
        }
        if ($order->status !== 'pending') {
            return ['ok' => false, 'reason' => 'not_cancellable_status'];
        }
        if ($order->returns()->whereIn('status', ['requested', 'approved'])->exists()) {
            return ['ok' => false, 'reason' => 'request_already_open'];
        }

        return ['ok' => true, 'reason' => null];
    }

    /** Can this order be returned by the customer right now? */
    public function returnEligibility(OnlineOrder $order): array
    {
        $s = StoreSetting::first();
        $window = (int) ($s->return_window_days ?? 0);

        if ($window <= 0) {
            return ['ok' => false, 'reason' => 'returns_disabled'];
        }
        if ($order->status !== 'delivered') {
            return ['ok' => false, 'reason' => 'not_delivered'];
        }

        $deliveredAt = $order->delivered_at ?: $order->updated_at;
        if ($deliveredAt && $deliveredAt->copy()->addDays($window)->isPast()) {
            return ['ok' => false, 'reason' => 'window_expired'];
        }
        if ($order->returns()->whereIn('status', ['requested', 'approved'])->exists()) {
            return ['ok' => false, 'reason' => 'request_already_open'];
        }
        if (empty($this->returnableItems($order))) {
            return ['ok' => false, 'reason' => 'no_returnable_items'];
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Items on the order that may still be returned (returnable product, not a
     * service, and not already covered by a prior approved/refunded return).
     */
    public function returnableItems(OnlineOrder $order): array
    {
        $order->loadMissing('items.product');

        // qty already returned per order-item across settled returns
        $already = DB::table('online_order_return_items as ri')
            ->join('online_order_returns as r', 'r.id', '=', 'ri.return_id')
            ->where('r.order_id', $order->id)
            ->whereIn('r.status', ['requested', 'approved', 'refunded'])
            ->groupBy('ri.online_order_item_id')
            ->select('ri.online_order_item_id', DB::raw('SUM(ri.qty) as qty'))
            ->pluck('qty', 'online_order_item_id');

        $out = [];
        foreach ($order->items as $it) {
            if (! $this->isProductReturnable($it->product)) {
                continue;
            }
            $returned = (float) ($already[$it->id] ?? 0);
            $remaining = (float) $it->qty - $returned;
            if ($remaining <= 0) {
                continue;
            }
            $out[] = [
                'online_order_item_id' => $it->id,
                'product_id' => $it->product_id,
                'product_variant_id' => $it->product_variant_id,
                'name' => optional($it->product)->name ?? ('#'.$it->product_id),
                'price' => (float) $it->price,
                'qty' => $remaining,
            ];
        }

        return $out;
    }

    /**
     * Create a cancellation request. If the order is unpaid it is cancelled
     * immediately; if it was paid, a refund request is opened for admin approval.
     */
    public function requestCancellation(OnlineOrder $order, ?string $reason): OnlineOrderReturn
    {
        $elig = $this->cancelEligibility($order);
        if (! $elig['ok']) {
            throw new CheckoutException(__('messages.CancelNotAllowed'), 422, ['reason' => $elig['reason']]);
        }

        $isPaid = ($order->payment_status ?? '') === 'paid';

        return DB::transaction(function () use ($order, $reason, $isPaid) {
            $return = OnlineOrderReturn::create([
                'order_id' => $order->id,
                'client_id' => $order->client_id,
                'type' => 'cancellation',
                'status' => $isPaid ? 'requested' : 'approved',
                'reason' => $reason,
                'refund_amount' => $isPaid ? (float) $order->total : 0,
            ]);

            // Unpaid → cancel now (releases the stock hold and coupon use),
            // nothing to refund.
            if (! $isPaid) {
                if (! $this->orders->cancel((int) $order->id)) {
                    throw new CheckoutException(__('messages.CancelNotAllowed'), 422, ['reason' => 'not_cancellable_status']);
                }
                $order->refresh();
                $return->status = 'refunded'; // nothing to refund; closed
                $return->refunded_at = now();
                $return->save();
            }

            return $return;
        });
    }

    /**
     * Create a return request for the given items (validated as returnable).
     *
     * @param  array  $items  list of ['online_order_item_id'=>int,'qty'=>float]
     */
    public function requestReturn(OnlineOrder $order, array $items, ?string $reason): OnlineOrderReturn
    {
        $elig = $this->returnEligibility($order);
        if (! $elig['ok']) {
            throw new CheckoutException(__('messages.ReturnNotAllowed'), 422, ['reason' => $elig['reason']]);
        }

        $allowed = collect($this->returnableItems($order))->keyBy('online_order_item_id');

        $rows = [];
        $refund = 0.0;
        foreach ($items as $req) {
            $itemId = (int) ($req['online_order_item_id'] ?? 0);
            $qty = (float) ($req['qty'] ?? 0);
            $ref = $allowed->get($itemId);

            if (! $ref || $qty <= 0) {
                continue;
            }
            if ($qty > $ref['qty']) {
                throw new CheckoutException(__('messages.ReturnQtyExceedsPurchased'), 422, [
                    'online_order_item_id' => $itemId,
                    'max' => $ref['qty'],
                ]);
            }

            // The customer gets back what this line actually cost them: its
            // share of the order after the coupon, plus its share of the tax.
            $amount = $this->paidShare($order, round($qty * $ref['price'], 2));
            $refund += $amount;
            $rows[] = [
                'online_order_item_id' => $itemId,
                'product_id' => $ref['product_id'],
                'product_variant_id' => $ref['product_variant_id'],
                'qty' => $qty,
                'amount' => $amount,
            ];
        }

        if (empty($rows)) {
            throw new CheckoutException(__('messages.NoReturnableItemsSelected'), 422);
        }

        return DB::transaction(function () use ($order, $reason, $rows, $refund) {
            $return = OnlineOrderReturn::create([
                'order_id' => $order->id,
                'client_id' => $order->client_id,
                'type' => 'return',
                'status' => 'requested',
                'reason' => $reason,
                'refund_amount' => round($refund, 2),
            ]);
            foreach ($rows as $r) {
                $return->items()->create($r);
            }

            return $return;
        });
    }

    /**
     * Admin approval → performs the refund (money), restocks returned items,
     * records the SaleReturn against the order's Sale, and closes the
     * request. THIS is the only place a refund happens.
     *
     * The return row is re-read with a lock inside the transaction, so a
     * double click / two admins cannot refund twice. The refund (including
     * an admin override) can never exceed what the customer paid minus what
     * was already refunded on the order.
     */
    public function approve(OnlineOrderReturn $return, $adminUserId, ?string $adminNote, ?float $refundOverride = null): OnlineOrderReturn
    {
        if (! $return->isOpen()) {
            throw new CheckoutException(__('messages.ReturnNotOpen'), 422);
        }

        return DB::transaction(function () use ($return, $adminUserId, $adminNote, $refundOverride) {
            $return = OnlineOrderReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if (! $return->isOpen()) {
                throw new CheckoutException(__('messages.ReturnNotOpen'), 422);
            }
            $order = OnlineOrder::whereKey($return->order_id)->lockForUpdate()->firstOrFail();

            $remaining = $this->refundableLeft($order, (int) $return->id);
            if ($refundOverride !== null && round($refundOverride, 2) > $remaining + 0.009) {
                throw new CheckoutException(app()->getLocale() === 'en'
                    ? 'The refund cannot exceed what the customer paid ('.number_format($remaining, 2).' left).'
                    : 'لا يمكن أن يتجاوز المبلغ المسترد ما دفعه العميل (المتبقي '.number_format($remaining, 2).').', 422, ['max' => $remaining]);
            }
            $amount = $refundOverride !== null ? round(max(0, $refundOverride), 2) : (float) $return->refund_amount;
            $amount = round(min($amount, $remaining), 2);

            // Cancellation of a paid order → cancel it first (releases the
            // stock hold and coupon use). Refused — before any money moves —
            // if the order was confirmed meanwhile.
            if ($return->type === 'cancellation') {
                if (! $this->orders->cancel((int) $order->id)) {
                    throw new CheckoutException(__('messages.CancelNotAllowed'), 422, ['reason' => 'not_cancellable_status']);
                }
                $order->refresh();
            }

            $reference = $this->processRefund($order, $amount);

            // Physically returned items: back into stock (once, via the
            // stock ledger) and a SaleReturn on the order's Sale so revenue
            // reports net it off. Cancellations never deducted stock.
            if ($return->type === 'return') {
                $return->load('items');
                $this->restockReturnItems($return, $order);
                $this->recordSaleReturn($return, $order, $amount, $adminUserId, $reference);
            }

            $return->status = 'refunded';
            $return->admin_note = $adminNote;
            $return->processed_by = $adminUserId;
            $return->refund_amount = $amount;
            $return->refunded_at = now();
            $return->refund_reference = $reference;
            $return->save();

            // "refunded" only when the whole order came back (or a paid order
            // was cancelled); a partial return leaves payment_status alone.
            if ($amount > 0 && ($return->type === 'cancellation' || $this->fullyReturned($order))) {
                $order->payment_status = 'refunded';
                $order->save();
            }

            return $return;
        });
    }

    /**
     * What a line cost the customer: its share of the goods after the
     * order discount (coupon), plus the same share of the order tax.
     * Shipping is not refunded.
     */
    public function paidShare(OnlineOrder $order, float $lineAmount): float
    {
        $order->loadMissing('items');
        $subtotal = (float) $order->subtotal > 0 ? (float) $order->subtotal : (float) $order->items->sum('line_total');
        if ($subtotal <= 0) {
            return 0.0;
        }
        $goodsPaid = max(0, $subtotal - (float) $order->discount + (float) $order->tax);

        return round($goodsPaid * min(1, $lineAmount / $subtotal), 2);
    }

    /** Order total minus everything already refunded on the order (other requests). */
    public function refundableLeft(OnlineOrder $order, ?int $exceptReturnId = null): float
    {
        $refunded = (float) OnlineOrderReturn::where('order_id', $order->id)
            ->where('status', 'refunded')
            ->when($exceptReturnId, fn ($q) => $q->where('id', '!=', $exceptReturnId))
            ->sum('refund_amount');

        return round(max(0, (float) $order->total - $refunded), 2);
    }

    /** Every unit of every line has come back on refunded returns. */
    private function fullyReturned(OnlineOrder $order): bool
    {
        $returned = DB::table('online_order_return_items as ri')
            ->join('online_order_returns as r', 'r.id', '=', 'ri.return_id')
            ->where('r.order_id', $order->id)
            ->where('r.status', 'refunded')
            ->groupBy('ri.online_order_item_id')
            ->select('ri.online_order_item_id', DB::raw('SUM(ri.qty) as qty'))
            ->pluck('qty', 'online_order_item_id');

        foreach ($order->items()->get(['id', 'qty']) as $it) {
            if ((float) ($returned[$it->id] ?? 0) + 1e-9 < (float) $it->qty) {
                return false;
            }
        }

        return true;
    }

    /**
     * SaleReturn (+ details) against the Sale created when the order was
     * confirmed, for the amount actually refunded. Orders confirmed before
     * online_orders.sale_id existed have no link: skipped and logged.
     * The refund itself went to the wallet / gateway / by hand, so no
     * payment_sale_returns row (cash register) is written.
     */
    private function recordSaleReturn(OnlineOrderReturn $return, OnlineOrder $order, float $amount, $adminUserId, ?string $reference): void
    {
        $saleId = (int) ($order->getAttribute('sale_id') ?? 0);
        $sale = $saleId ? DB::table('sales')->where('id', $saleId)->first() : null;
        if (! $sale) {
            Log::warning("Online return {$return->id}: order {$order->ref} has no linked Sale, SaleReturn not recorded.");

            return;
        }

        $requested = (float) $return->items->sum('amount');
        $factor = $requested > 0 ? $amount / $requested : 0.0;

        $saleReturnId = DB::table('sale_returns')->insertGetId([
            'user_id' => (int) ($adminUserId ?: (auth()->id() ?? 0)),
            'date' => now()->toDateString(),
            'time' => now()->format('H:i:s'),
            'Ref' => $this->nextSaleReturnRef(),
            'sale_id' => $sale->id,
            'client_id' => (int) ($order->client_id ?: $sale->client_id),
            'warehouse_id' => (int) ($order->warehouse_id ?: $sale->warehouse_id),
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'shipping' => 0,
            'GrandTotal' => $amount,
            'paid_amount' => $amount,
            'payment_statut' => $amount > 0 ? 'paid' : 'unpaid',
            'statut' => 'received',
            'notes' => 'Online return #'.$return->id.' of order '.$order->ref.($reference ? ' — refund: '.$reference : ''),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($return->items as $ri) {
            $total = round((float) $ri->amount * $factor, 2);
            $qty = (float) $ri->qty;
            DB::table('sale_return_details')->insert([
                'sale_return_id' => $saleReturnId,
                'product_id' => (int) $ri->product_id,
                'product_variant_id' => $ri->product_variant_id ?: null,
                'sale_unit_id' => DB::table('products')->where('id', $ri->product_id)->value('unit_sale_id'),
                'price' => $qty > 0 ? round($total / $qty, 3) : 0,
                'TaxNet' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_method' => '2',
                'quantity' => $qty,
                'total' => $total,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function nextSaleReturnRef(): string
    {
        $setting = \App\Models\Setting::whereNull('deleted_at')->first();
        $prefix = ! empty($setting->sale_return_prefix) ? $setting->sale_return_prefix : 'RT';
        $last = DB::table('sale_returns')->where('Ref', 'like', $prefix.'_%')->latest('id')->first();
        $parts = $last ? explode('_', $last->Ref) : [];

        return isset($parts[1]) && is_numeric($parts[1])
            ? $parts[0].'_'.str_pad((string) ($parts[1] + 1), 4, '0', STR_PAD_LEFT)
            : $prefix.'_0001';
    }

    public function reject(OnlineOrderReturn $return, $adminUserId, ?string $adminNote): OnlineOrderReturn
    {
        if (! $return->isOpen()) {
            throw new CheckoutException(__('messages.ReturnNotOpen'), 422);
        }

        // Same row lock as approve(): a request cannot be rejected while it
        // is being refunded (or the other way round).
        return DB::transaction(function () use ($return, $adminUserId, $adminNote) {
            $return = OnlineOrderReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            if (! $return->isOpen()) {
                throw new CheckoutException(__('messages.ReturnNotOpen'), 422);
            }

            $return->status = 'rejected';
            $return->admin_note = $adminNote;
            $return->processed_by = $adminUserId;
            $return->save();

            return $return;
        });
    }

    /**
     * Perform the actual refund. For card orders a Stripe refund is attempted;
     * for COD/mobile it is a manual/recorded refund. Returns a reference string.
     */
    private function processRefund(OnlineOrder $order, float $amount): ?string
    {
        if ($amount <= 0) {
            return null;
        }

        // Refund to the customer's wallet when configured, or always for orders
        // that were themselves paid from the wallet (a wallet debit can't be
        // reversed to a card).
        $walletEnabled = (bool) (StoreSetting::query()->value('wallet_enabled') ?? false);
        $refundDestination = (string) (StoreSetting::query()->value('wallet_refund_destination') ?: 'wallet');
        if ($order->client_id
            && ($order->payment_method === 'wallet' || ($walletEnabled && $refundDestination === 'wallet'))) {
            $wallet = $this->wallets->walletFor((int) $order->client_id);
            $this->wallets->credit($wallet, $amount, 'refund', [
                'reference_type' => OnlineOrder::class,
                'reference_id' => $order->id,
                'note' => __('messages.WalletRefundNote', ['ref' => $order->ref]),
            ]);

            return 'wallet';
        }

        if ($order->payment_method === 'credit_card' && $order->stripe_payment_intent_id && config('services.stripe.secret')) {
            try {
                \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
                $refund = \Stripe\Refund::create([
                    'payment_intent' => $order->stripe_payment_intent_id,
                    'amount' => (int) round($amount * 100),
                ]);

                return 'stripe:'.$refund->id;
            } catch (\Throwable $e) {
                Log::warning('Stripe refund failed for order '.$order->ref.': '.$e->getMessage());
                throw new CheckoutException(__('messages.RefundGatewayFailed'), 502);
            }
        }

        return 'manual';
    }

    /** Put the returned quantities back into the order's warehouse (stock ledger: online_return). */
    private function restockReturnItems(OnlineOrderReturn $return, OnlineOrder $order): void
    {
        $stock = app(StockService::class);
        foreach ($return->items as $ri) {
            if (! $ri->product_id || ! $order->warehouse_id) {
                continue;
            }
            $product = Product::find($ri->product_id);
            $unitId = $product?->unit_sale_id ?: $product?->unit_id;
            $qty = $stock->toBaseUnits((float) $ri->qty, $unitId ? Unit::find($unitId) : null);
            $stock->move((int) $order->warehouse_id, (int) $ri->product_id, $ri->product_variant_id ? (int) $ri->product_variant_id : null, $qty, 'online_return', (int) $return->id, [
                'reason' => 'Online return #'.$return->id.' of order '.$order->ref,
            ]);
        }
    }
}
