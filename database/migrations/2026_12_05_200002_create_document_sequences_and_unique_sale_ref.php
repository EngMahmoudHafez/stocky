<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice / payment numbers were "last Ref + 1" read without a lock, so two
 * cashiers saving at the same moment got the same number.
 *
 * - document_sequences: one locked counter row per numbering series
 *   (App\Services\DocumentSequence), seeded lazily from the existing refs.
 * - sales.Ref becomes unique — but only if the existing data has no
 *   duplicates. Existing rows are never rewritten: when duplicates exist the
 *   index is skipped and they are logged (laravel.log) for a manual clean-up;
 *   after fixing them, roll back this one migration and run it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_sequences')) {
            Schema::create('document_sequences', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 100)->unique();
                $table->unsignedBigInteger('last_value')->default(0);
                $table->timestamps();
            });
        }

        if ($this->hasIndex('sales', 'sales_ref_unique')) {
            return;
        }
        $duplicates = DB::table('sales')->select('Ref', DB::raw('COUNT(*) as copies'))
            ->groupBy('Ref')->havingRaw('COUNT(*) > 1')->limit(50)->get();
        if ($duplicates->isNotEmpty()) {
            Log::warning('sales.Ref unique index NOT created: duplicate invoice numbers exist. Fix them, then roll back and re-run this migration.', [
                'migration' => '2026_12_05_200002_create_document_sequences_and_unique_sale_ref',
                'duplicates' => $duplicates->map(fn ($row) => $row->Ref.' x'.$row->copies)->all(),
            ]);

            return;
        }
        Schema::table('sales', function (Blueprint $table) {
            $table->unique('Ref', 'sales_ref_unique');
        });
    }

    public function down(): void
    {
        if ($this->hasIndex('sales', 'sales_ref_unique')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropUnique('sales_ref_unique');
            });
        }
        Schema::dropIfExists('document_sequences');
    }

    private function hasIndex(string $table, string $index): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => strcasecmp($i['name'], $index) === 0);
    }
};
