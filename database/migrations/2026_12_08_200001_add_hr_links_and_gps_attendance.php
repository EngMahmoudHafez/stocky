<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B), foundation + GPS attendance. Additive only:
 * - employees.user_id (login account of the employee, for self-service and
 *   clock-in) and employees.warehouse_id (the branch the employee works in);
 * - warehouses.latitude / longitude / geofence_radius (metres);
 * - attendances: branch and clock-in/out coordinates, accuracy and distance;
 * - hr_settings: small key/value table for HR switches (GPS enforcement,
 *   payroll deduction rules), so the shared settings table is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table) {
                if (! Schema::hasColumn('employees', 'user_id')) {
                    $table->unsignedInteger('user_id')->nullable()->index();
                }
                if (! Schema::hasColumn('employees', 'warehouse_id')) {
                    $table->unsignedInteger('warehouse_id')->nullable()->index();
                }
            });
        }

        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                if (! Schema::hasColumn('warehouses', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('warehouses', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('warehouses', 'geofence_radius')) {
                    $table->unsignedInteger('geofence_radius')->nullable();
                }
            });
        }

        if (Schema::hasTable('attendances')) {
            Schema::table('attendances', function (Blueprint $table) {
                if (! Schema::hasColumn('attendances', 'warehouse_id')) {
                    $table->unsignedInteger('warehouse_id')->nullable();
                }
                foreach (['clock_in', 'clock_out'] as $side) {
                    if (! Schema::hasColumn('attendances', $side.'_lat')) {
                        $table->decimal($side.'_lat', 10, 7)->nullable();
                        $table->decimal($side.'_lng', 10, 7)->nullable();
                        $table->decimal($side.'_accuracy', 8, 1)->nullable();
                        $table->decimal($side.'_distance', 10, 1)->nullable();
                    }
                }
            });
        }

        if (! Schema::hasTable('hr_settings')) {
            Schema::create('hr_settings', function (Blueprint $table) {
                $table->increments('id');
                $table->string('key', 64)->unique();
                $table->string('value', 191)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_settings');
        foreach ([
            'attendances' => ['warehouse_id', 'clock_in_lat', 'clock_in_lng', 'clock_in_accuracy', 'clock_in_distance',
                'clock_out_lat', 'clock_out_lng', 'clock_out_accuracy', 'clock_out_distance'],
            'warehouses' => ['latitude', 'longitude', 'geofence_radius'],
            'employees' => ['user_id', 'warehouse_id'],
        ] as $tableName => $columns) {
            $existing = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($tableName, $c)));
            if ($existing) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($existing));
            }
        }
    }
};
