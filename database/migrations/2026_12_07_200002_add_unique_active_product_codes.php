<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Product and variant codes (barcodes) unique at DB level — among LIVE rows
 * only, like the app validation: a soft-deleted product's code may be reused.
 *
 * A plain UNIQUE(code) would also block deleted rows, so each table gets a
 * virtual column active_code = IF(deleted_at IS NULL, code, NULL) (same
 * charset/collation as code: case-insensitive, trailing spaces ignored) with a
 * unique index; NULLs never collide. Virtual = no data is rewritten.
 *
 * Live system safety:
 * - existing rows are never changed;
 * - if live duplicates exist the unique index is NOT created for that table
 *   and the codes are logged (laravel.log, "active_code unique index NOT
 *   created"); fix them, then roll back this one migration and run it again;
 * - any DDL error is logged instead of aborting the deploy;
 * - MySQL / MariaDB only; the plain code indexes for exact barcode lookups
 *   already exist (2026_12_05_400002_add_report_indexes).
 */
return new class extends Migration
{
    private const TABLES = ['products', 'product_variants'];

    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, ['code', 'deleted_at'])) {
                continue;
            }
            $index = "{$table}_active_code_unique";
            if ($this->hasIndex($table, $index)) {
                continue;
            }

            $duplicates = DB::table($table)->whereNull('deleted_at')
                ->select('code', DB::raw('COUNT(*) AS copies'))
                ->groupBy('code')->havingRaw('COUNT(*) > 1')->limit(100)->get();
            if ($duplicates->isNotEmpty()) {
                Log::warning("{$table}.active_code unique index NOT created: live duplicate codes exist. Fix them, then roll back and re-run this migration.", [
                    'migration' => '2026_12_07_200002_add_unique_active_product_codes',
                    'duplicates' => $duplicates->map(fn ($row) => $row->code.' x'.$row->copies)->all(),
                ]);

                continue;
            }

            try {
                if (! Schema::hasColumn($table, 'active_code')) {
                    $column = DB::selectOne(
                        'SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                        [$table, 'code']
                    );
                    $type = $column->COLUMN_TYPE ?? 'varchar(192)';
                    $charset = $column->CHARACTER_SET_NAME ? " CHARACTER SET {$column->CHARACTER_SET_NAME}" : '';
                    $collation = $column->COLLATION_NAME ? " COLLATE {$column->COLLATION_NAME}" : '';
                    DB::statement("ALTER TABLE `{$table}` ADD COLUMN `active_code` {$type}{$charset}{$collation} AS (IF(`deleted_at` IS NULL, `code`, NULL)) VIRTUAL");
                }
                DB::statement("ALTER TABLE `{$table}` ADD UNIQUE INDEX `{$index}` (`active_code`)");
            } catch (\Throwable $e) {
                Log::warning("{$table}.active_code unique index NOT created: ".$e->getMessage(), [
                    'migration' => '2026_12_07_200002_add_unique_active_product_codes',
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $index = "{$table}_active_code_unique";
            if ($this->hasIndex($table, $index)) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
            }
            if (Schema::hasColumn($table, 'active_code')) {
                DB::statement("ALTER TABLE `{$table}` DROP COLUMN `active_code`");
            }
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => strcasecmp($i['name'], $index) === 0);
    }
};
