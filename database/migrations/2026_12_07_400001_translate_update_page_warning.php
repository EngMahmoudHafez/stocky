<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Update settings page: replaces the vendor's "download from CodeCanyon and
 * overwrite the files" steps, which would wipe this customised system.
 * Upserts by (locale, key); rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Update_vendor_warning_title' => ['ar' => 'متنزّلش النسخة الأصلية من CodeCanyon', 'en' => 'Do not install the stock CodeCanyon release'],
        'Update_vendor_warning_body' => ['ar' => 'النظام ده متعدّل بالكامل (الأمان، سجل المخزون، الحسابات، الترجمة). رفع النسخة الأصلية فوقه هيمسح كل التعديلات دي. التحديثات بتيجي من المطوّر بس.', 'en' => 'This system is heavily customised (security, stock ledger, accounting, translations). Uploading the stock release over it would erase all of that. Updates come from the developer only.'],
        'Update_step_backup' => ['ar' => 'قبل أي تحديث خد نسخة احتياطية من قاعدة البيانات والملفات من شاشة النسخ الاحتياطي:', 'en' => 'Before any update, back up the database and files from the backup screen:'],
        'Update_step_developer' => ['ar' => 'المطوّر بيرفع التحديث ويشغّل خطواته (الترحيلات وتنظيف الكاش) حسب ملف التحديث المرفق.', 'en' => 'The developer uploads the update and runs its steps (migrations, cache clear) as described in its deploy note.'],
        'Update_step_refresh' => ['ar' => 'بعد التحديث كل المستخدمين يعملوا تحديث للصفحة (Ctrl+F5).', 'en' => 'After the update, every user refreshes the page (Ctrl+F5).'],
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
