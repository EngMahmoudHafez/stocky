<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product specs («المواصفات»): one value per attribute for the whole product
 * (الخامة: قطن، الماركة الأصلية: سامسونج، الوزن: 1 كجم…), as opposed to
 * variant axes, which differ between a product's variants.
 *
 * «الخامة» and «الموسم» become built-in attributes (code material / season)
 * linked from the products.material / .season columns, which keep being
 * written for the admin list, reports and import.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_spec_values')) {
            Schema::create('product_spec_values', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('product_id');
                $table->unsignedBigInteger('catalog_attribute_id');
                $table->unsignedBigInteger('catalog_attribute_value_id');
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();
                $table->unique(['product_id', 'catalog_attribute_id'], 'psv_product_attribute_unique');
                $table->index('catalog_attribute_value_id', 'psv_value_index');
                $table->index('catalog_attribute_id', 'psv_attribute_index');
            });
        }

        $this->backfill();
    }

    private function backfill(): void
    {
        if (! Schema::hasTable('catalog_attributes') || ! Schema::hasColumn('products', 'material') || ! Schema::hasColumn('products', 'season')) {
            return;
        }

        $now = now();
        $next = (int) DB::table('catalog_attributes')->max('sort_order');
        DB::table('catalog_attributes')->insertOrIgnore([
            ['name' => 'الخامة', 'name_en' => 'Material', 'code' => 'material', 'type' => 'select', 'is_filterable' => 1, 'sort_order' => $next + 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'الموسم', 'name_en' => 'Season', 'code' => 'season', 'type' => 'select', 'is_filterable' => 1, 'sort_order' => $next + 2, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $attributes = DB::table('catalog_attributes')->whereIn('code', ['material', 'season'])->pluck('id', 'code');

        $live = fn () => DB::table('products')->whereNull('deleted_at');

        foreach (['material', 'season'] as $position => $field) {
            $attributeId = (int) $attributes[$field];
            $values = $live()->whereNotNull($field)->where($field, '<>', '')->distinct()->orderBy($field)->pluck($field);
            $next = (int) DB::table('catalog_attribute_values')->where('catalog_attribute_id', $attributeId)->max('sort_order');
            $rows = [];
            foreach ($values as $value) {
                $value = trim((string) $value);
                if ($value === '' || mb_strlen($value) > 100) {
                    continue;
                }
                $rows[] = ['catalog_attribute_id' => $attributeId, 'value' => $value, 'sort_order' => ++$next, 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('catalog_attribute_values')->insertOrIgnore($chunk);
            }
            $valueIds = DB::table('catalog_attribute_values')->where('catalog_attribute_id', $attributeId)
                ->whereNull('deleted_at')->pluck('id', 'value')->mapWithKeys(fn ($id, $v) => [mb_strtolower($v) => $id]);

            $live()->whereNotNull($field)->where($field, '<>', '')->select('id', "$field as value")->orderBy('id')
                ->chunk(500, function ($products) use ($attributeId, $valueIds, $position, $now) {
                    $links = [];
                    foreach ($products as $product) {
                        $valueId = $valueIds[mb_strtolower(trim((string) $product->value))] ?? null;
                        if ($valueId) {
                            $links[] = [
                                'product_id' => $product->id, 'catalog_attribute_id' => $attributeId,
                                'catalog_attribute_value_id' => $valueId, 'position' => $position,
                                'created_at' => $now, 'updated_at' => $now,
                            ];
                        }
                    }
                    DB::table('product_spec_values')->insertOrIgnore($links);
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_spec_values');
        DB::table('catalog_attributes')->whereIn('code', ['material', 'season'])->get(['id'])->each(function ($a) {
            DB::table('catalog_attribute_values')->where('catalog_attribute_id', $a->id)->delete();
            DB::table('catalog_attributes')->where('id', $a->id)->delete();
        });
    }
};
