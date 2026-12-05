<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POS lookups: the size × colour picker (VariantMatrixModal) and the price
 * check / stock across branches (PriceCheckModal). New keys only (prefixed
 * Pos_matrix_ / Pos_price_check_ / Pos_lookup_). Upserts by (locale, key);
 * rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        // Size × colour picker
        'Pos_matrix_title' => ['ar' => 'اختار المقاس واللون', 'en' => 'Pick size & colour'],
        'Pos_matrix_color' => ['ar' => 'اللون', 'en' => 'Colour'],
        'Pos_matrix_size' => ['ar' => 'المقاس', 'en' => 'Size'],
        'Pos_matrix_variant' => ['ar' => 'الصنف', 'en' => 'Variant'],
        'Pos_matrix_stock' => ['ar' => 'المتاح', 'en' => 'In stock'],
        'Pos_matrix_qty' => ['ar' => 'الكمية', 'en' => 'Qty'],
        'Pos_matrix_sold_out' => ['ar' => 'خلصان', 'en' => 'Sold out'],
        'Pos_matrix_pieces' => ['ar' => '{count} قطعة', 'en' => '{count} pcs'],
        'Pos_matrix_total' => ['ar' => 'الإجمالي', 'en' => 'Total'],
        'Pos_matrix_clear' => ['ar' => 'صفّر الكميات', 'en' => 'Clear'],
        'Pos_matrix_add' => ['ar' => 'ضيف للفاتورة', 'en' => 'Add to cart'],
        'Pos_matrix_add_count' => ['ar' => 'ضيف {count} قطعة', 'en' => 'Add {count} pcs'],
        'Pos_matrix_tier_note' => ['ar' => 'بأسعار شريحة {name}', 'en' => '{name} tier prices'],
        'Pos_matrix_oversell_note' => ['ar' => 'البيع من غير رصيد مسموح', 'en' => 'Selling without stock is allowed'],
        'Pos_matrix_empty' => ['ar' => 'مفيش ألوان أو مقاسات للصنف ده', 'en' => 'This product has no variants'],
        'Pos_matrix_load_failed' => ['ar' => 'معرفناش نحمّل الألوان والمقاسات', 'en' => 'Could not load sizes and colours'],
        'Pos_lookup_retry' => ['ar' => 'جرّب تاني', 'en' => 'Try again'],

        // Price check / stock across branches
        'Pos_price_check' => ['ar' => 'استعلام سعر', 'en' => 'Price check'],
        'Pos_price_check_read_only' => ['ar' => 'للاستعلام بس، مش بيضيف حاجة للفاتورة', 'en' => 'Lookup only; nothing is added to the cart'],
        'Pos_price_check_placeholder' => ['ar' => 'اكتب اسم الصنف أو الكود، أو امسح الباركود', 'en' => 'Type a name or code, or scan a barcode'],
        'Pos_price_check_hint' => ['ar' => 'دوّر على صنف عشان تشوف سعره ورصيده في الفروع', 'en' => 'Search for an item to see its prices and stock in each branch'],
        'Pos_price_check_no_results' => ['ar' => 'مفيش نتايج', 'en' => 'No results'],
        'Pos_price_check_all_variants' => ['ar' => 'كل الألوان والمقاسات', 'en' => 'All variants'],
        'Pos_price_check_retail' => ['ar' => 'سعر القطاعي', 'en' => 'Retail price'],
        'Pos_price_check_wholesale' => ['ar' => 'سعر الجملة', 'en' => 'Wholesale price'],
        'Pos_price_check_min' => ['ar' => 'أقل سعر بيع', 'en' => 'Minimum price'],
        'Pos_price_check_discount' => ['ar' => 'خصم {value}', 'en' => '{value} off'],
        'Pos_price_check_tiers' => ['ar' => 'أسعار الشرائح', 'en' => 'Tier prices'],
        'Pos_price_check_stock_by_branch' => ['ar' => 'الرصيد في الفروع', 'en' => 'Stock by branch'],
        'Pos_price_check_branch' => ['ar' => 'الفرع', 'en' => 'Branch'],
        'Pos_price_check_qty' => ['ar' => 'الرصيد', 'en' => 'Stock'],
        'Pos_price_check_total' => ['ar' => 'الإجمالي', 'en' => 'Total'],
        'Pos_price_check_not_stocked' => ['ar' => 'مش متسجل', 'en' => 'Not stocked'],
        'Pos_price_check_load_failed' => ['ar' => 'معرفناش نجيب بيانات الصنف', 'en' => 'Could not load the item'],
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
