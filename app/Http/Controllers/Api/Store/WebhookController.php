<?php

namespace App\Http\Controllers\Api\Store;

use App\Http\Controllers\Controller;
use App\Models\OnlineOrder;
use App\Services\FlutterwaveService;
use App\Services\OnlineOrderService;
use App\Services\PayPalService;
use App\Services\PaystackService;
use App\Services\RazorpayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Online-store payment gateway webhooks — the backstop the SaaS version has:
 * when the customer pays but the browser redirect never lands (tab closed,
 * network drop), the gateway's server-to-server event still marks the order
 * paid. Also records refunds/chargebacks issued from the gateway dashboard.
 *
 * Signature verification lives in the gateway services (PayPal
 * verify-webhook-signature API / Paystack HMAC-SHA512); an invalid signature
 * is rejected with 400 and nothing is touched. Processing is idempotent —
 * the browser-return handlers and these webhooks can arrive in any order.
 */
class WebhookController extends Controller
{
    public function paypal(Request $request, PayPalService $paypal)
    {
        $result = $paypal->verifyWebhook(
            $request->getContent(),
            (string) $request->header('PAYPAL-TRANSMISSION-SIG', '')
        );

        return $this->process('paypal', $result);
    }

    public function paystack(Request $request, PaystackService $paystack)
    {
        $result = $paystack->verifyWebhook(
            $request->getContent(),
            (string) $request->header('x-paystack-signature', '')
        );

        return $this->process('paystack', $result);
    }

    public function flutterwave(Request $request, FlutterwaveService $flutterwave)
    {
        $result = $flutterwave->verifyWebhook(
            $request->getContent(),
            (string) $request->header('verif-hash', '')
        );

        return $this->process('flutterwave', $result);
    }

    public function razorpay(Request $request, RazorpayService $razorpay)
    {
        $result = $razorpay->verifyWebhook(
            $request->getContent(),
            (string) $request->header('X-Razorpay-Signature', '')
        );

        return $this->process('razorpay', $result);
    }

    private function process(string $gateway, array $result)
    {
        if (empty($result['valid'])) {
            return response('Invalid signature.', 400);
        }

        Log::info("Store webhook received: {$gateway} / {$result['event_type']}", [
            'online_order_id' => $result['online_order_id'] ?? null,
            'status' => $result['status'],
        ]);

        if ($result['status'] === 'paid') {
            $this->handlePaid($gateway, $result);
        } elseif ($result['status'] === 'refunded') {
            $this->handleRefunded($gateway, $result);
        } elseif ($result['status'] === 'failed') {
            $this->handleFailed($gateway, $result);
        }

        // Always 200 for verified events, even unhandled types — otherwise the
        // gateway keeps retrying deliveries forever.
        return response('OK', 200);
    }

    private function handlePaid(string $gateway, array $result): void
    {
        $order = $this->findOrder($gateway, $result);
        if (! $order) {
            Log::warning("Store webhook ({$gateway}): order not found for paid event.", $result);

            return;
        }

        // Idempotent with the browser-return capture/verify path.
        if ($order->payment_status === 'paid') {
            return;
        }

        // A validly signed event only proves the GATEWAY saw a payment — not
        // that it paid THIS order. Anyone can start a tiny payment with
        // someone else's online_order_id in the metadata, so the order must
        // have been sent to this gateway at checkout, the gateway reference
        // must be the one stored then, and the amount and currency must be
        // what the order costs. Otherwise a cash-on-delivery order could be
        // flagged paid and shipped without collecting.
        $mismatch = $this->paymentMismatch($gateway, $order, $result);
        if ($mismatch !== null) {
            Log::warning("Store webhook ({$gateway}): paid event ignored for order {$order->id} — {$mismatch}.", $result);

            return;
        }

        // Locked: the browser-return path, the expiry sweep or an admin cancel
        // may act on the same order at the same moment.
        $marked = DB::transaction(function () use ($gateway, $result, $order) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $order || $order->payment_status === 'paid') {
                return false;
            }

            // If the order was auto-cancelled (e.g. verify failed transiently)
            // but the money actually moved, reopen it for fulfilment.
            $reopened = $order->status === 'cancelled';
            $order->fill([
                'payment_status' => 'paid',
                'status' => $reopened ? 'pending' : $order->status,
            ] + match ($gateway) {
                'paypal' => ['paypal_capture_id' => $result['transaction_id'] ?: $order->paypal_capture_id],
                'paystack' => ['paystack_transaction_id' => $result['transaction_id'] ?: $order->paystack_transaction_id],
                'flutterwave' => ['flutterwave_transaction_id' => $result['transaction_id'] ?: $order->flutterwave_transaction_id],
                'razorpay' => ['razorpay_payment_id' => $result['transaction_id'] ?: $order->razorpay_payment_id],
                default => [],
            });

            // Paid: the stock hold no longer expires; a reopened order takes its
            // hold and coupon use back. What cannot be restored flags the order.
            if ($order->status === 'pending') {
                $flags = app(OnlineOrderService::class)->holdForPayment($order, $reopened);
                if ($flags) {
                    $reasons = array_filter(explode(',', (string) $order->flag_reason));
                    $order->is_flagged = true;
                    $order->flag_reason = implode(',', array_unique(array_merge($reasons, $flags)));
                    Log::warning("Store webhook ({$gateway}): order {$order->id} paid but flagged for review: ".implode(',', $flags));
                }
            }
            $order->save();

            return true;
        });
        if (! $marked) {
            return;
        }
        $order->refresh();

        // Deferred order emails (skipped at creation for redirect gateways).
        $checkout = app(CheckoutController::class);
        $checkout->sendOrderEmail($order);
        $checkout->notifyAdminsOfOrder($order);
    }

    /** Why a paid event does not belong to this order, or null when it does. */
    private function paymentMismatch(string $gateway, OnlineOrder $order, array $result, bool $checkAmount = true): ?string
    {
        if ((string) $order->payment_method !== $gateway) {
            return "order payment method is '{$order->payment_method}'";
        }

        $txn = (string) ($result['transaction_id'] ?? '');
        $ref = (string) ($result['gateway_payment_id'] ?? '');
        $stored = match ($gateway) {
            'paystack' => [(string) $order->paystack_reference],
            'flutterwave' => [(string) $order->flutterwave_tx_ref],
            'razorpay' => [(string) $order->razorpay_payment_link_id],
            'paypal' => [(string) $order->paypal_order_id, (string) $order->paypal_capture_id],
            default => [],
        };
        $stored = array_values(array_filter($stored, fn ($v) => $v !== ''));
        $seen = array_filter([$txn, $ref, (string) ($result['related_order_id'] ?? '')], fn ($v) => $v !== '');
        if (! $stored || ! array_intersect($stored, $seen)) {
            return 'gateway reference does not match the one created at checkout';
        }

        if (! $checkAmount) {
            return null;
        }

        if (! isset($result['amount']) || abs((float) $result['amount'] - (float) $order->total) > 0.01) {
            return 'amount '.var_export($result['amount'] ?? null, true).' does not match order total '.$order->total;
        }

        $currency = strtoupper((string) ($result['currency'] ?? ''));
        if ($currency !== '' && $currency !== strtoupper(\App\Models\Currency::RETAIL_CODE)) {
            return "currency {$currency} does not match the store currency";
        }

        return null;
    }

    private function handleRefunded(string $gateway, array $result): void
    {
        $order = $this->findOrder($gateway, $result);
        if (! $order) {
            Log::warning("Store webhook ({$gateway}): order not found for refund event.", $result);

            return;
        }

        if ($order->payment_status !== 'refunded') {
            $changes = ['payment_status' => 'refunded'];
            // Already turned into a Sale (confirmed/shipped/delivered): the
            // Sale, stock and revenue do not follow a dashboard refund, so
            // flag the order for an admin to review instead of diverging silently.
            if (in_array($order->status, ['confirmed', 'shipped', 'delivered'], true)) {
                $reasons = array_filter(explode(',', (string) $order->flag_reason));
                $reasons[] = 'gateway_refund_after_confirm';
                $changes += ['is_flagged' => true, 'flag_reason' => implode(',', array_unique($reasons))];
                Log::warning("Store webhook ({$gateway}): order {$order->id} refunded on the gateway after it was {$order->status} — flagged for review.");
            }
            $order->update($changes);
            Log::info("Store webhook ({$gateway}): order {$order->id} marked refunded.");
        }
    }

    private function handleFailed(string $gateway, array $result): void
    {
        $order = $this->findOrder($gateway, $result);

        // Same ownership check as a paid event (no amount on a failure): a
        // failed attempt carrying someone else's order id must not flag it.
        if ($order && $this->paymentMismatch($gateway, $order, $result, false) !== null) {
            return;
        }

        // Never downgrade a paid order on a late/failed retry event.
        if ($order && $order->payment_status === 'pending') {
            $order->update(['payment_status' => 'failed']);
        }
    }

    /**
     * Resolve the order: by the online_order_id carried in the gateway
     * metadata first, falling back to the stored gateway ids (capture id /
     * reference / transaction id) for events that carry no metadata.
     */
    private function findOrder(string $gateway, array $result): ?OnlineOrder
    {
        if (! empty($result['online_order_id'])) {
            $order = OnlineOrder::find($result['online_order_id']);
            if ($order) {
                return $order;
            }
        }

        $txn = (string) ($result['transaction_id'] ?? '');
        $ref = (string) ($result['gateway_payment_id'] ?? '');

        // No identifiers at all: an empty where() would match ANY order.
        if ($txn === '' && $ref === '') {
            return null;
        }

        if ($gateway === 'paypal') {
            return OnlineOrder::where(function ($q) use ($txn, $ref) {
                $q->when($txn !== '', fn ($w) => $w->orWhere('paypal_capture_id', $txn)->orWhere('paypal_order_id', $txn));
                $q->when($ref !== '', fn ($w) => $w->orWhere('paypal_capture_id', $ref)->orWhere('paypal_order_id', $ref));
            })->first();
        }

        if ($gateway === 'flutterwave') {
            return OnlineOrder::where(function ($q) use ($txn, $ref) {
                $q->when($txn !== '', fn ($w) => $w->orWhere('flutterwave_transaction_id', $txn)->orWhere('flutterwave_tx_ref', $txn));
                $q->when($ref !== '', fn ($w) => $w->orWhere('flutterwave_tx_ref', $ref)->orWhere('flutterwave_transaction_id', $ref));
            })->first();
        }

        if ($gateway === 'razorpay') {
            return OnlineOrder::where(function ($q) use ($txn, $ref) {
                $q->when($txn !== '', fn ($w) => $w->orWhere('razorpay_payment_id', $txn)->orWhere('razorpay_payment_link_id', $txn));
                $q->when($ref !== '', fn ($w) => $w->orWhere('razorpay_payment_link_id', $ref)->orWhere('razorpay_payment_id', $ref));
            })->first();
        }

        return OnlineOrder::where(function ($q) use ($txn, $ref) {
            $q->when($txn !== '', fn ($w) => $w->orWhere('paystack_transaction_id', $txn)->orWhere('paystack_reference', $txn));
            $q->when($ref !== '', fn ($w) => $w->orWhere('paystack_reference', $ref)->orWhere('paystack_transaction_id', $ref));
        })->first();
    }
}
