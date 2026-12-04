<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Labels for Phase 4 forms & products: the size × color grid in the product
 * form, bulk price update, colour/size product import. Upserts by
 * (locale, key); rows the client edited (is_customized = 1) are left alone,
 * and running it again is harmless.
 */
return new class extends Migration
{
    private const ROWS = [
        // Size × color grid (product form)
        'Generate_Combinations' => ['ar' => 'توليد كل التركيبات', 'en' => 'Generate all combinations'],
        'Variant_Grid_Hint' => [
            'ar' => 'اكتب الألوان والمقاسات (Enter أو فاصلة بعد كل واحد). هيتضاف كل لون مع كل مقاس مرة واحدة، والتركيبات الموجودة مش هتتكرر.',
            'en' => 'Type the colors and sizes (Enter or comma after each). Every color is added with every size in one go; existing combinations are skipped.',
        ],
        'Variant_Colors' => ['ar' => 'الألوان', 'en' => 'Colors'],
        'Variant_Sizes' => ['ar' => 'المقاسات', 'en' => 'Sizes'],
        'Variant_Colors_Placeholder' => ['ar' => 'مثلاً: أسود، أبيض، كحلي', 'en' => 'e.g. Black, White, Navy'],
        'Variant_Sizes_Placeholder' => ['ar' => 'مثلاً: S، M، L، XL', 'en' => 'e.g. S, M, L, XL'],
        'Common_Sizes' => ['ar' => 'مقاسات جاهزة', 'en' => 'Common sizes'],
        'Default_Cost' => ['ar' => 'التكلفة لكل تركيبة', 'en' => 'Cost for each variant'],
        'Default_Price' => ['ar' => 'سعر البيع لكل تركيبة', 'en' => 'Price for each variant'],
        'Variant_Exists' => ['ar' => 'موجودة', 'en' => 'Exists'],
        'Variant_New' => ['ar' => 'جديدة', 'en' => 'New'],
        'Add_N_Combinations' => ['ar' => 'إضافة {n} تركيبة', 'en' => 'Add {n} variants'],
        'Combinations_Added' => ['ar' => 'اتضاف {n} تركيبة. راجع الأسعار والأكواد قبل الحفظ.', 'en' => '{n} variants added. Check prices and codes before saving.'],
        'No_New_Combinations' => ['ar' => 'كل التركيبات دي موجودة بالفعل', 'en' => 'All these combinations already exist'],
        'Enter_Colors_And_Sizes' => ['ar' => 'اكتب لون واحد ومقاس واحد على الأقل', 'en' => 'Enter at least one color and one size'],
        'Enter_Default_Cost_Price' => ['ar' => 'اكتب التكلفة وسعر البيع (أكبر من صفر) الأول', 'en' => 'Enter a cost and a price (above zero) first'],
        'Too_Many_Variants_Save' => [
            'ar' => 'الصنف ده فيه {n} تركيبة ({fields} حقل) والسيرفر بيقبل {limit} بس، فالحفظ ممكن يمسح تركيبات. ماتحفظش؛ اطلب من الدعم يزوّد max_input_vars على السيرفر.',
            'en' => 'This product has {n} variants ({fields} fields) but the server accepts only {limit}, so saving could delete variants. Do not save; ask support to raise max_input_vars on the server.',
        ],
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
