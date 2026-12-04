<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C (storefront) admin labels: guest checkout, WhatsApp, shipment
 * tracking, colour swatches, back-in-stock requests. All keys are new
 * (prefixed Store_). Upserts by (locale, key); rows the client edited
 * (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Store_guest_order' => ['ar' => 'طلب زائر', 'en' => 'Guest order'],
        'Store_confirm_on_whatsapp' => ['ar' => 'تأكيد على واتساب', 'en' => 'Confirm on WhatsApp'],
        'Store_shipment_tracking' => ['ar' => 'بيانات الشحن', 'en' => 'Shipment tracking'],
        'Store_carrier' => ['ar' => 'شركة الشحن', 'en' => 'Carrier'],
        'Store_tracking_number' => ['ar' => 'رقم التتبع', 'en' => 'Tracking number'],
        'Store_save_and_mark_shipped' => ['ar' => 'حفظ وتحويله لـ «اتشحن»', 'en' => 'Save and mark shipped'],
        'Store_track_shipment' => ['ar' => 'تتبّع الشحنة', 'en' => 'Track shipment'],
        'Store_guest_checkout' => ['ar' => 'الطلب من غير حساب (زائر)', 'en' => 'Guest checkout'],
        'Store_guest_checkout_help' => ['ar' => 'العميل يطلب باسمه وموبايله وعنوانه من غير ما يعمل حساب. الدفع عند الاستلام بس.', 'en' => 'Customers order with name, mobile and address, without an account. Cash on delivery only.'],
        'Store_guest_daily_cap' => ['ar' => 'أقصى عدد طلبات للموبايل في اليوم', 'en' => 'Max orders per mobile per day'],
        'Store_guest_daily_cap_help' => ['ar' => 'حماية من الطلبات الوهمية: نفس رقم الموبايل ميطلبش أكتر من كده في اليوم.', 'en' => 'Protects against fake orders: the same mobile cannot place more than this per day.'],
        'Store_whatsapp_number' => ['ar' => 'رقم واتساب المحل', 'en' => 'Business WhatsApp number'],
        'Store_whatsapp_number_help' => ['ar' => 'بيظهر زرار واتساب في المتجر. اكتب الرقم زي 01001234567 أو بكود الدولة. سيبه فاضي عشان تخفي الزرار.', 'en' => 'Shows a WhatsApp button on the store. Enter 01001234567 or with the country code. Leave empty to hide the button.'],
        'Store_shipping_carriers' => ['ar' => 'شركات الشحن', 'en' => 'Shipping carriers'],
        'Store_add_carrier' => ['ar' => 'إضافة شركة شحن', 'en' => 'Add carrier'],
        'Store_shipping_carriers_help' => ['ar' => 'لينك التتبع اختياري: حط {number} مكان رقم الشحنة، مثلاً https://example.com/track/{number}. لازم يبدأ بـ https://', 'en' => 'The tracking link is optional: put {number} where the tracking number goes, e.g. https://example.com/track/{number}. Must start with https://'],
        'Store_color_swatches' => ['ar' => 'ألوان المنتجات', 'en' => 'Colour swatches'],
        'Store_add_color' => ['ar' => 'إضافة لون', 'en' => 'Add colour'],
        'Store_color_swatches_help' => ['ar' => 'الألوان المعروفة (أسود، أبيض، كحلي…) بتظهر لوحدها. ضيف هنا الألوان الخاصة بالمحل باسمها زي ما هي مكتوبة في المنتجات.', 'en' => 'Common colours (black, white, navy…) work automatically. Add your own colour names here exactly as written on the products.'],
        'Store_color_name' => ['ar' => 'اسم اللون', 'en' => 'Colour name'],
        'Store_back_in_stock_requests' => ['ar' => 'طلبات «نبّهني لما يتوفر»', 'en' => 'Back-in-stock requests'],
        'Store_back_in_stock_help' => ['ar' => 'العملاء اللي طلبوا يتبلغوا لما المقاس أو اللون يرجع. الإيميل بيتبعت لوحده كل ساعة أول ما المخزون يرجع.', 'en' => 'Customers waiting for a size or colour to come back. The email goes out automatically every hour once stock returns.'],
        'Store_waiting_customers' => ['ar' => 'عملاء مستنيين', 'en' => 'Waiting'],
        'Store_notified_customers' => ['ar' => 'اتبلغوا', 'en' => 'Notified'],
        'Store_last_request' => ['ar' => 'آخر طلب', 'en' => 'Last request'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('translations')) {
            return;
        }
        $customized = Schema::hasColumn('translations', 'is_customized')
            ? DB::table('translations')->where('is_customized', 1)->get(['locale', 'key'])->map(fn ($r) => $r->locale.'|'.$r->key)->all()
            : [];

        $rows = [];
        foreach (self::ROWS as $key => $values) {
            foreach ($values as $locale => $value) {
                if (! in_array($locale.'|'.$key, $customized, true)) {
                    $rows[] = ['locale' => $locale, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        if ($rows) {
            DB::table('translations')->upsert($rows, ['locale', 'key'], ['value', 'updated_at']);
        }
    }

    public function down(): void
    {
        // Labels only; nothing to undo.
    }
};
