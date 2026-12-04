<?php

namespace App\Services;

use App\Models\Client;
use App\Models\OnlineOrder;
use App\Models\StoreCoupon;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\DB;

/**
 * W2-C: ordering without a store account (cash on delivery only).
 *
 * - Off by default (store_settings.guest_checkout_enabled).
 * - The phone must be an Egyptian mobile; it is stored canonical (01XXXXXXXXX).
 * - At most guest_daily_order_cap guest orders per phone per day (on top of
 *   the route's 10/min per IP).
 * - Coupons limited per customer need a login: a guest phone proves nothing,
 *   so such a limit could be dodged with another number.
 * - The order is linked to an existing client with that phone (the client
 *   row is NOT modified — anyone can type a phone number), otherwise a new
 *   client is created, like the branch "walk-in" customers.
 */
class GuestCheckout
{
    public function enabled(?StoreSetting $s = null): bool
    {
        $s ??= StoreSetting::first();

        return (bool) ($s?->guest_checkout_enabled ?? false);
    }

    public function dailyCap(?StoreSetting $s = null): int
    {
        $s ??= StoreSetting::first();

        return max(1, (int) ($s?->guest_daily_order_cap ?: 3));
    }

    public function ordersToday(string $phone): int
    {
        return OnlineOrder::where('is_guest', true)
            ->where('customer_phone', $phone)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
    }

    /** True when the code names a coupon that is limited per customer. */
    public function couponNeedsLogin(?string $code): bool
    {
        $code = trim((string) $code);
        if ($code === '') {
            return false;
        }

        return StoreCoupon::whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->whereNotNull('per_customer_limit')
            ->exists();
    }

    /**
     * The client the guest order belongs to: an existing (not deleted) client
     * with the same mobile number, else a new one.
     */
    public function resolveClient(array $customer): Client
    {
        $existing = Client::whereNull('deleted_at')
            ->whereIn('phone', EgyptianPhone::storedForms($customer['phone']))
            ->orderBy('id')
            ->first();
        if ($existing) {
            return $existing;
        }

        // Same numbering as store registration / the clients screen (next code).
        return Client::create([
            'name' => $customer['name'],
            'code' => (int) DB::table('clients')->max('code') + 1,
            'phone' => $customer['phone'],
            'email' => $customer['email'] !== '' ? $customer['email'] : null,
            'adresse' => $customer['address'],
            'city' => $customer['city'] ?: null,
            'country' => $customer['country'] ?: null,
        ]);
    }
}
