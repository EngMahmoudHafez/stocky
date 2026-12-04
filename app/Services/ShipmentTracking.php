<?php

namespace App\Services;

use App\Http\Controllers\BaseController;
use App\Mail\StoreOrderShipped;
use App\Models\OnlineOrder;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * W2-C: carrier + tracking number on online orders.
 *
 * Carriers come from store_settings.shipping_carriers
 * ([{name, tracking_url}]). A template must be an http(s) URL containing
 * {number}; the tracking number is URL-encoded into it.
 */
class ShipmentTracking
{
    /** @return array<int, array{name: string, tracking_url: string}> */
    public static function sanitizeCarriers($list): array
    {
        if (is_string($list)) {
            $list = json_decode($list, true);
        }
        $out = [];
        foreach ((array) $list as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) {
                continue;
            }
            $tpl = trim((string) ($row['tracking_url'] ?? ''));
            $out[] = ['name' => $name, 'tracking_url' => self::validTemplate($tpl) ? $tpl : ''];
        }

        return array_slice($out, 0, 30);
    }

    public static function validTemplate(string $tpl): bool
    {
        return $tpl !== '' && mb_strlen($tpl) <= 400 && str_contains($tpl, '{number}')
            && preg_match('#^https?://[^\s"<>]+$#i', $tpl) === 1;
    }

    public function carriers(?StoreSetting $s = null): array
    {
        $s ??= StoreSetting::first();

        return self::sanitizeCarriers($s?->shipping_carriers ?? []);
    }

    /** Tracking link for a carrier name + number, or null when the carrier has no template. */
    public function urlFor(?string $carrier, ?string $number, ?StoreSetting $s = null): ?string
    {
        $carrier = trim((string) $carrier);
        $number = trim((string) $number);
        if ($carrier === '' || $number === '') {
            return null;
        }
        foreach ($this->carriers($s) as $c) {
            if (mb_strtolower($c['name']) === mb_strtolower($carrier) && $c['tracking_url'] !== '') {
                return str_replace('{number}', rawurlencode($number), $c['tracking_url']);
            }
        }

        return null;
    }

    /**
     * "Your order is on its way" to the customer (best effort, sync — no queue
     * worker is guaranteed). In the store's language.
     */
    public function sendShippedEmail(OnlineOrder $order): void
    {
        if (! $order->customer_email || ! filter_var($order->customer_email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            $s = StoreSetting::first();
            app(BaseController::class)->Set_config_mail();
            $locale = in_array($s?->language, \App\Models\Language::SUPPORTED_LOCALES, true) ? $s->language : 'ar';
            Mail::to($order->customer_email)->locale($locale)->send(new StoreOrderShipped($order, $s?->store_name, $s ? $s->storeUrl('online_store/order-lookup') : url('/online_store/order-lookup')));
        } catch (\Throwable $e) {
            Log::warning('Order shipped email failed for '.$order->ref.': '.$e->getMessage());
        }
    }
}
