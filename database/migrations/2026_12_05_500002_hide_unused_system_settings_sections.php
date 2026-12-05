<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ELERAKY (Egyptian clothing retail) has no use for the Saudi ZATCA invoice
 * section, the Pharmacy (batch/expiry) section or the Demo Data generator in
 * System Settings. The SPA hides a section when settings.module_flags holds
 * its path flag set to false — the same mechanism as '/products/vehicle-fitment'.
 *
 * Only adds flags that are absent, so an admin who re-enabled a section keeps
 * it. A section whose feature is switched on stays visible regardless.
 */
return new class extends Migration
{
    public const FLAGS = ['/settings/zatca', '/settings/pharmacy', '/settings/demo-data'];

    public function up(): void
    {
        if (! Schema::hasTable('settings') || ! Schema::hasColumn('settings', 'module_flags')) {
            return;
        }

        foreach (DB::table('settings')->get(['id', 'module_flags']) as $row) {
            $flags = $row->module_flags ? json_decode($row->module_flags, true) : [];
            if (! is_array($flags)) {
                $flags = [];
            }
            $changed = false;
            foreach (self::FLAGS as $flag) {
                if (! array_key_exists($flag, $flags)) {
                    $flags[$flag] = false;
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('settings')->where('id', $row->id)->update(['module_flags' => json_encode($flags)]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('settings') || ! Schema::hasColumn('settings', 'module_flags')) {
            return;
        }

        foreach (DB::table('settings')->get(['id', 'module_flags']) as $row) {
            $flags = $row->module_flags ? json_decode($row->module_flags, true) : null;
            if (! is_array($flags)) {
                continue;
            }
            foreach (self::FLAGS as $flag) {
                if (($flags[$flag] ?? null) === false) {
                    unset($flags[$flag]);
                }
            }
            DB::table('settings')->where('id', $row->id)->update(['module_flags' => $flags ? json_encode($flags) : null]);
        }
    }
};
