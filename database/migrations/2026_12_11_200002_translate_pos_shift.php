<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 POS cashier shift: the shift drawer (paid-in / paid-out, close)
 * and the printed X / Z report. Upserts by (locale, key); rows the client
 * edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Shift_Title' => ['ar' => 'الوردية', 'en' => 'Shift'],
        'Shift_Open' => ['ar' => 'مفتوحة', 'en' => 'Open'],
        'Shift_Closed' => ['ar' => 'مقفولة', 'en' => 'Closed'],
        'Shift_No_Open' => ['ar' => 'مفيش وردية مفتوحة.', 'en' => 'No open shift.'],
        'Shift_Open_Hint' => ['ar' => 'افتح وردية من شاشة يومية الكاشير الأول.', 'en' => 'Open a shift from the cashier shifts screen first.'],
        'Shift_Go_Treasury' => ['ar' => 'شاشة يومية الكاشير', 'en' => 'Cashier shifts screen'],
        'Shift_Reload' => ['ar' => 'تحديث', 'en' => 'Refresh'],
        'Shift_Opening' => ['ar' => 'عهدة الافتتاح', 'en' => 'Opening float'],
        'Shift_Opening_Gap' => ['ar' => 'فرق عدّ الافتتاح', 'en' => 'Opening count difference'],
        'Shift_Cash_Sales' => ['ar' => 'مبيعات نقدي', 'en' => 'Cash sales'],
        'Shift_Cash_Refunds' => ['ar' => 'مرتجعات نقدي', 'en' => 'Cash refunds'],
        'Shift_Paid_In' => ['ar' => 'إيداع في الدرج', 'en' => 'Paid in'],
        'Shift_Paid_Out' => ['ar' => 'صرف من الدرج', 'en' => 'Paid out'],
        'Shift_Handovers' => ['ar' => 'توريد للخزنة', 'en' => 'Handed to treasury'],
        'Shift_Other' => ['ar' => 'حركات قديمة', 'en' => 'Older entries'],
        'Shift_Expected' => ['ar' => 'المفروض في الدرج', 'en' => 'Expected in drawer'],
        'Shift_Counted' => ['ar' => 'النقدية المعدودة', 'en' => 'Counted cash'],
        'Shift_Difference' => ['ar' => 'الفرق', 'en' => 'Difference'],
        'Shift_Sales' => ['ar' => 'المبيعات', 'en' => 'Sales'],
        'Shift_Returns' => ['ar' => 'المرتجعات', 'en' => 'Returns'],
        'Shift_Invoices' => ['ar' => 'عدد الفواتير', 'en' => 'Invoices'],
        'Shift_Total' => ['ar' => 'الإجمالي', 'en' => 'Total'],
        'Shift_Due' => ['ar' => 'آجل', 'en' => 'Due'],
        'Shift_By_Method' => ['ar' => 'حسب طريقة الدفع', 'en' => 'By payment method'],
        'Shift_Refunds_By_Method' => ['ar' => 'المردود حسب طريقة الدفع', 'en' => 'Refunds by payment method'],
        'Shift_Cash' => ['ar' => 'نقدي', 'en' => 'Cash'],
        'Shift_Other_Method' => ['ar' => 'طريقة أخرى', 'en' => 'Other'],
        'Shift_Movements' => ['ar' => 'حركات الدرج', 'en' => 'Drawer movements'],
        'Shift_Cash_Drawer' => ['ar' => 'نقدية الدرج', 'en' => 'Cash in drawer'],
        'Shift_None' => ['ar' => 'لا يوجد', 'en' => 'None'],
        'Shift_Print_X' => ['ar' => 'طباعة تقرير X', 'en' => 'Print X report'],
        'Shift_Print_Z' => ['ar' => 'طباعة تقرير Z', 'en' => 'Print Z report'],
        'Shift_X_Report' => ['ar' => 'تقرير X (نص الوردية)', 'en' => 'X report (mid-shift)'],
        'Shift_Z_Report' => ['ar' => 'تقرير Z (قفل الوردية)', 'en' => 'Z report (end of shift)'],
        'Shift_Close' => ['ar' => 'قفل الوردية', 'en' => 'Close shift'],
        'Shift_Amount' => ['ar' => 'المبلغ', 'en' => 'Amount'],
        'Shift_Available' => ['ar' => 'المتاح للصرف', 'en' => 'Available to pay out'],
        'Shift_Reason' => ['ar' => 'السبب', 'en' => 'Reason'],
        'Shift_Reason_Placeholder' => ['ar' => 'مثلًا: فكة، مواصلات، بوفيه', 'en' => 'e.g. change, transport, tea'],
        'Shift_Note' => ['ar' => 'ملاحظة', 'en' => 'Note'],
        'Shift_Save' => ['ar' => 'تسجيل', 'en' => 'Save'],
        'Shift_Cancel' => ['ar' => 'إلغاء', 'en' => 'Cancel'],
        'Shift_Saved' => ['ar' => 'اتسجّل', 'en' => 'Saved'],
        'Shift_Failed' => ['ar' => 'حصلت مشكلة. راجع البيانات وجرّب تاني.', 'en' => 'Something went wrong. Check and retry.'],
        'Shift_Cashier' => ['ar' => 'الكاشير', 'en' => 'Cashier'],
        'Shift_Branch' => ['ar' => 'الفرع', 'en' => 'Branch'],
        'Shift_Opened_At' => ['ar' => 'الفتح', 'en' => 'Opened'],
        'Shift_Closed_At' => ['ar' => 'القفل', 'en' => 'Closed'],
        'Shift_Printed_At' => ['ar' => 'وقت الطباعة', 'en' => 'Printed'],
        'Shift_Signature' => ['ar' => 'توقيع الكاشير', 'en' => 'Cashier signature'],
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
