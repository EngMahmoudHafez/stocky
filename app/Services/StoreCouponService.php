<?php

namespace App\Services;

use App\Models\StoreCoupon;
use App\Models\StoreCouponRedemption;
use Illuminate\Support\Facades\DB;

/**
 * Recording and giving back coupon uses for online orders.
 *
 * CheckoutService::resolveCoupon() validates a code for the quote; the
 * limits are only final here, inside the order transaction, with the
 * coupon row locked — so two customers cannot both take the last use.
 */
class StoreCouponService
{
    /**
     * Record one use of the coupon for an order. Must run inside the order
     * transaction. Throws CheckoutException when the coupon is disabled or
     * its usage / per-customer limit was reached meanwhile.
     */
    public function redeem(int $couponId, ?int $clientId, int $orderId, float $discount): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('StoreCouponService::redeem() must run inside a DB transaction.');
        }

        $coupon = StoreCoupon::whereKey($couponId)->lockForUpdate()->first();
        if (! $coupon || ! $coupon->enabled) {
            throw new CheckoutException(__('messages.CouponInvalid'), 422);
        }
        if ($coupon->usage_limit !== null && (int) $coupon->used_count >= (int) $coupon->usage_limit) {
            throw new CheckoutException(__('messages.CouponUsedUp'), 422);
        }
        if ($coupon->per_customer_limit !== null && $clientId) {
            // Locking read: sees uses committed while we waited for the coupon lock.
            $mine = StoreCouponRedemption::where('coupon_id', $coupon->id)->where('client_id', $clientId)
                ->lockForUpdate()->get(['id'])->count();
            if ($mine >= (int) $coupon->per_customer_limit) {
                throw new CheckoutException(__('messages.CouponPerCustomerLimit'), 422);
            }
        }

        StoreCouponRedemption::create([
            'coupon_id' => $coupon->id,
            'client_id' => $clientId,
            'online_order_id' => $orderId,
            'discount' => $discount,
        ]);
        StoreCoupon::whereKey($coupon->id)->increment('used_count');
    }

    /** Give back the coupon use(s) of a cancelled order. */
    public function release(int $orderId): void
    {
        $redemptions = StoreCouponRedemption::where('online_order_id', $orderId)->get(['id', 'coupon_id']);
        foreach ($redemptions->groupBy('coupon_id') as $couponId => $rows) {
            $coupon = StoreCoupon::withoutGlobalScopes()->whereKey($couponId)->lockForUpdate()->first();
            if ($coupon) {
                StoreCoupon::withoutGlobalScopes()->whereKey($couponId)
                    ->update(['used_count' => DB::raw('GREATEST(0, CAST(used_count AS SIGNED) - '.(int) $rows->count().')')]);
            }
            StoreCouponRedemption::whereIn('id', $rows->pluck('id'))->delete();
        }
    }
}
