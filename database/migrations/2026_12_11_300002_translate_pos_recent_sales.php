<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase 7: recent-sales drawer (reprint / return / exchange) and the
 * customer strip in the cart header (price tier, balance, credit limit,
 * points, salesperson). Upserts by (locale, key); rows the client edited
 * (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Pos_recent_sales' => ['ar' => 'آخر الفواتير', 'en' => 'Recent sales'],
        'Pos_recent_mine' => ['ar' => 'فواتيري', 'en' => 'My sales'],
        'Pos_recent_branch' => ['ar' => 'كل الفرع', 'en' => 'Whole branch'],
        'Pos_recent_search' => ['ar' => 'رقم الفاتورة، اسم أو موبايل العميل، أو امسح الإيصال', 'en' => 'Receipt no., customer name or phone, or scan the receipt'],
        'Pos_recent_window_hint' => ['ar' => 'فواتير النهارده والوردية. اكتب أو امسح الإيصال عشان تدور في القديم.', 'en' => "Today's and this shift's sales. Type or scan a receipt to find older ones."],
        'Pos_recent_empty' => ['ar' => 'مفيش فواتير لسه النهارده', 'en' => 'No sales yet today'],
        'Pos_recent_not_found' => ['ar' => 'مفيش فاتورة بالبيانات دي', 'en' => 'No sale matches this'],
        'Pos_recent_load_failed' => ['ar' => 'معرفناش نحمّل الفواتير، جرّب تاني', 'en' => "Couldn't load the sales, try again"],
        'Pos_recent_reprint' => ['ar' => 'اطبع تاني', 'en' => 'Reprint'],
        'Pos_recent_return' => ['ar' => 'مرتجع', 'en' => 'Return'],
        'Pos_recent_exchange' => ['ar' => 'استبدال', 'en' => 'Exchange'],
        'Pos_recent_returned' => ['ar' => 'عليها مرتجع', 'en' => 'Has a return'],
        'Pos_tier_retail' => ['ar' => 'قطاعي', 'en' => 'Retail'],
        'Pos_tier_wholesale' => ['ar' => 'جملة', 'en' => 'Wholesale'],
        'Pos_strip_owes' => ['ar' => 'عليه', 'en' => 'Owes'],
        'Pos_strip_in_credit' => ['ar' => 'ليه رصيد', 'en' => 'In credit'],
        'Pos_strip_credit_limit' => ['ar' => 'حد الآجل', 'en' => 'Credit limit'],
        'Pos_strip_credit_left' => ['ar' => 'المتاح', 'en' => 'Available'],
        'Pos_strip_over_limit' => ['ar' => 'وصل للحد', 'en' => 'Limit reached'],
        'Pos_strip_salesperson' => ['ar' => 'البيّاع', 'en' => 'Salesperson'],
        'Pos_line_note' => ['ar' => 'ملاحظة على الصنف', 'en' => 'Item note'],
        'Pos_line_note_placeholder' => ['ar' => 'مثلاً: تقصير 3 سم', 'en' => 'e.g. shorten by 3 cm'],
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
