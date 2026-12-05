<?php

namespace App\Services;

use App\Models\OnlineOrder;
use App\Models\StoreSetting;

/**
 * W2-C: WhatsApp click-to-chat links (wa.me) — no API, no sending from the
 * server. The message text is URL-encoded with rawurlencode so Arabic, new
 * lines, "&" and "#" survive intact.
 */
class StoreWhatsApp
{
    /** Floating "chat with us" link for the storefront (product page: includes the product name + link). */
    public function chatUrl(?StoreSetting $s, ?string $productName = null, ?string $productUrl = null): ?string
    {
        $number = EgyptianPhone::whatsappAny($s?->whatsapp_number);
        if (! $number) {
            return null;
        }
        $text = $productName
            ? __('storefront.wa_product_message', ['product' => $productName]).($productUrl ? "\n".$productUrl : '')
            : __('storefront.wa_general_message', ['store' => $s->store_name ?: config('app.name')]);

        return self::link($number, $text);
    }

    /**
     * Admin "confirm on WhatsApp": opens a chat with the customer, prefilled
     * with an Arabic confirmation (order number, item count, total, address).
     * Null when the customer phone is not a usable mobile number.
     */
    public function confirmUrl(OnlineOrder $order, ?StoreSetting $s = null): ?string
    {
        $number = EgyptianPhone::whatsappAny($order->customer_phone);
        if (! $number) {
            return null;
        }
        $s ??= StoreSetting::first();
        $order->loadMissing('items');
        $count = (float) $order->items->sum('qty');
        $total = (float) $order->total;
        $fmt = fn (float $n) => fmod($n, 1.0) == 0.0 ? number_format($n, 0, '.', ',') : number_format($n, 2, '.', ',');
        $address = trim(implode('، ', array_filter([trim((string) $order->shipping_address), trim((string) $order->shipping_city)])));

        $lines = [
            __('storefront.wa_confirm_hello', ['name' => trim((string) $order->customer_name) ?: __('storefront.wa_confirm_customer', [], 'ar')], 'ar'),
            __('storefront.wa_confirm_intro', ['store' => $s?->store_name ?: config('app.name'), 'ref' => $order->ref], 'ar'),
            '• '.__('storefront.wa_confirm_items', ['count' => $fmt($count)], 'ar'),
            '• '.__('storefront.wa_confirm_total', ['total' => $fmt($total), 'currency' => $s?->currency_code ?: ''], 'ar')
                .($order->payment_method === 'cod' ? ' '.__('storefront.wa_confirm_cod', [], 'ar') : ''),
        ];
        if ($address !== '') {
            $lines[] = '• '.__('storefront.wa_confirm_address', ['address' => $address], 'ar');
        }
        $lines[] = __('storefront.wa_confirm_ask', [], 'ar');

        return self::link($number, implode("\n", $lines));
    }

    public static function link(string $digits, string $text): string
    {
        return 'https://wa.me/'.$digits.'?text='.rawurlencode($text);
    }
}
