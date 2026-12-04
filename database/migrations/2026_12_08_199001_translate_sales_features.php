<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: screen texts of the sales features (exchange, discount
 * approval, audit log, customer price tiers). Upserts by (locale, key);
 * rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        // Permissions
        'Sales_controls' => ['ar' => 'تحكم المبيعات', 'en' => 'Sales controls'],
        'exchange_credit' => ['ar' => 'ترك فرق الاستبدال رصيد للعميل', 'en' => 'Leave the exchange difference as customer credit'],

        // Exchange (استبدال)
        'POS_Exchange' => ['ar' => 'استبدال', 'en' => 'Exchange'],
        'Exchange_search_hint' => ['ar' => 'دوّر على الفاتورة الأصلية برقمها أو امسح باركود الإيصال', 'en' => 'Find the original sale by its reference or scan the receipt barcode'],
        'Exchange_pick_lines' => ['ar' => 'اختار القطع اللي راجعة والكمية', 'en' => 'Pick the pieces coming back and their quantity'],
        'Exchange_qty_left' => ['ar' => 'المتبقي', 'en' => 'Left'],
        'Exchange_reason' => ['ar' => 'سبب الاستبدال', 'en' => 'Exchange reason'],
        'Exchange_reason_placeholder' => ['ar' => 'مثلًا: المقاس صغير، عايز لون تاني', 'en' => 'e.g. size too small, wants another colour'],
        'Exchange_continue' => ['ar' => 'كمّل واختار الأصناف الجديدة', 'en' => 'Continue and add the new items'],
        'Exchange_need_lines' => ['ar' => 'اختار قطعة واحدة على الأقل راجعة', 'en' => 'Pick at least one piece coming back'],
        'Exchange_need_reason' => ['ar' => 'اكتب سبب الاستبدال', 'en' => 'Enter the exchange reason'],
        'Exchange_banner' => ['ar' => 'استبدال من فاتورة', 'en' => 'Exchange from sale'],
        'Exchange_cancel' => ['ar' => 'إلغاء الاستبدال', 'en' => 'Cancel exchange'],
        'Exchange_returned_value' => ['ar' => 'قيمة المرتجع', 'en' => 'Returned value'],
        'Exchange_new_items_value' => ['ar' => 'قيمة الأصناف الجديدة', 'en' => 'New items value'],
        'Exchange_customer_pays' => ['ar' => 'العميل يدفع الفرق', 'en' => 'Customer pays'],
        'Exchange_shop_refunds' => ['ar' => 'يرجع للعميل', 'en' => 'Back to the customer'],
        'Exchange_even' => ['ar' => 'مفيش فرق فلوس', 'en' => 'No money difference'],
        'Exchange_settle_title' => ['ar' => 'تسوية الاستبدال', 'en' => 'Settle the exchange'],
        'Exchange_refund_cash' => ['ar' => 'رد الفرق من الدرج', 'en' => 'Refund the difference from the drawer'],
        'Exchange_refund_credit' => ['ar' => 'يتسجل رصيد للعميل', 'en' => 'Keep it as customer credit'],
        'Exchange_refund_mode_needed' => ['ar' => 'اختار إزاي هيرجع الفرق للعميل', 'en' => 'Choose how the difference goes back to the customer'],
        'Exchange_confirm' => ['ar' => 'تأكيد الاستبدال', 'en' => 'Confirm exchange'],
        'Exchange_success' => ['ar' => 'تم الاستبدال', 'en' => 'Exchange saved'],
        'Exchange_offline' => ['ar' => 'الاستبدال محتاج اتصال بالإنترنت', 'en' => 'An exchange needs an internet connection'],
        'Exchange_receipt_title' => ['ar' => 'استبدال من فاتورة', 'en' => 'Exchange from sale'],
        'Exchange_customer_paid' => ['ar' => 'دفع العميل الفرق', 'en' => 'Customer paid the difference'],
        'Exchange_refunded' => ['ar' => 'اترد للعميل', 'en' => 'Refunded to the customer'],
        'Exchange_credit_left' => ['ar' => 'اتسجل رصيد للعميل', 'en' => 'Left as customer credit'],
        'Audit_Log' => ['ar' => 'سجل العمليات', 'en' => 'Activity log'],
        'Audit_when' => ['ar' => 'الوقت', 'en' => 'When'],
        'Audit_user' => ['ar' => 'المستخدم', 'en' => 'User'],
        'Audit_action' => ['ar' => 'العملية', 'en' => 'Action'],
        'Audit_document' => ['ar' => 'المستند', 'en' => 'Document'],
        'Audit_branch' => ['ar' => 'الفرع', 'en' => 'Branch'],
        'Audit_details' => ['ar' => 'التفاصيل', 'en' => 'Details'],
        'Audit_more' => ['ar' => 'عرض الكل', 'en' => 'Show all'],
        'Audit_all' => ['ar' => 'الكل', 'en' => 'all'],
        'Audit_lines' => ['ar' => 'سطر', 'en' => 'lines'],
        'Audit_group_sale' => ['ar' => 'فواتير البيع', 'en' => 'Sales'],
        'Audit_group_sale_return' => ['ar' => 'المرتجعات', 'en' => 'Returns'],
        'Audit_group_exchange' => ['ar' => 'الاستبدال', 'en' => 'Exchanges'],
        'Audit_group_payment_sale' => ['ar' => 'دفعات البيع', 'en' => 'Sale payments'],
        'Audit_group_discount' => ['ar' => 'الخصومات', 'en' => 'Discounts'],
        'Audit_group_adjustment' => ['ar' => 'تسويات المخزون', 'en' => 'Stock adjustments'],
        'Audit_group_damage' => ['ar' => 'التالف', 'en' => 'Damages'],
        'Audit_group_transfer' => ['ar' => 'التحويلات', 'en' => 'Transfers'],
        'Audit_group_product' => ['ar' => 'الأصناف', 'en' => 'Products'],
        'Audit_group_role' => ['ar' => 'الصلاحيات', 'en' => 'Roles'],
        'Audit_group_user' => ['ar' => 'المستخدمين', 'en' => 'Users'],
        'Audit_sale_price_override' => ['ar' => 'تغيير سعر يدوي', 'en' => 'Manual price change'],
        'Audit_sale_update' => ['ar' => 'تعديل فاتورة بيع', 'en' => 'Sale edited'],
        'Audit_sale_delete' => ['ar' => 'حذف فاتورة بيع', 'en' => 'Sale deleted'],
        'Audit_sale_return_create' => ['ar' => 'مرتجع جديد', 'en' => 'Return created'],
        'Audit_sale_return_update' => ['ar' => 'تعديل مرتجع', 'en' => 'Return edited'],
        'Audit_sale_return_delete' => ['ar' => 'حذف مرتجع', 'en' => 'Return deleted'],
        'Audit_exchange_create' => ['ar' => 'استبدال', 'en' => 'Exchange'],
        'Audit_payment_sale_delete' => ['ar' => 'حذف دفعة بيع', 'en' => 'Sale payment deleted'],
        'Audit_payment_sale_return_delete' => ['ar' => 'حذف دفعة مرتجع', 'en' => 'Return refund deleted'],
        'Audit_adjustment_create' => ['ar' => 'تسوية مخزون جديدة', 'en' => 'Stock adjustment created'],
        'Audit_adjustment_delete' => ['ar' => 'حذف تسوية مخزون', 'en' => 'Stock adjustment deleted'],
        'Audit_damage_create' => ['ar' => 'تسجيل تالف', 'en' => 'Damage recorded'],
        'Audit_damage_delete' => ['ar' => 'حذف تالف', 'en' => 'Damage deleted'],
        'Audit_transfer_resolve' => ['ar' => 'تسوية تحويل', 'en' => 'Transfer resolved'],
        'Audit_product_bulk_price' => ['ar' => 'تعديل أسعار جماعي', 'en' => 'Bulk price update'],
        'Audit_role_create' => ['ar' => 'دور جديد', 'en' => 'Role created'],
        'Audit_role_update' => ['ar' => 'تعديل صلاحيات دور', 'en' => 'Role permissions changed'],
        'Audit_role_delete' => ['ar' => 'حذف دور', 'en' => 'Role deleted'],
        'Audit_user_activate' => ['ar' => 'تفعيل مستخدم', 'en' => 'User activated'],
        'Audit_user_deactivate' => ['ar' => 'إيقاف مستخدم', 'en' => 'User deactivated'],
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
