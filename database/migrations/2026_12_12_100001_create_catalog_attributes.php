<?php

use App\Services\Catalog\SizeOrder;
use App\Services\StoreSwatches;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dynamic product attributes (خصائص المنتجات), so the catalogue is no longer
 * tied to clothing:
 *
 *   catalog_attributes             what the shop defines: «اللون», «السعة», «النكهة»…
 *   catalog_attribute_values       the values of a list/colour attribute (with an optional hex)
 *   product_catalog_attributes     which attributes a product uses, and how
 *                                  (role 'axis' = makes variants, 'spec' = describes it)
 *   product_variant_attribute_values  each variant's value on each axis
 *
 * product_variants.name stays the stored label (receipts, reports, POS and the
 * WooCommerce push read it), and the color/size columns keep being written for
 * the two built-in attributes, so nothing that reads them changes.
 *
 * Backfill: the built-in «اللون» (code color) and «المقاس» (code size), their
 * values from the variants' color/size columns, and the links. Additive and
 * idempotent; variants that only have a free-text name stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('catalog_attributes')) {
            Schema::create('catalog_attributes', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 100);
                $table->string('name_en', 100)->nullable();
                $table->string('code', 60)->nullable()->unique(); // built-in attributes only (color, size)
                $table->string('type', 20)->default('select');     // select | color
                $table->string('unit', 30)->nullable();            // shown after the value: «128 جيجا»
                $table->boolean('is_filterable')->default(true);   // offered as an online-store filter
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('catalog_attribute_values')) {
            Schema::create('catalog_attribute_values', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('catalog_attribute_id');
                $table->string('value', 100);
                $table->string('value_en', 100)->nullable();
                $table->string('hex', 9)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
                $table->unique(['catalog_attribute_id', 'value'], 'cav_attribute_value_unique');
            });
        }

        if (! Schema::hasTable('product_catalog_attributes')) {
            Schema::create('product_catalog_attributes', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('product_id');
                $table->unsignedInteger('catalog_attribute_id');
                $table->string('role', 10)->default('axis'); // axis | spec
                $table->unsignedTinyInteger('position')->default(0);
                $table->timestamps();
                $table->unique(['product_id', 'catalog_attribute_id'], 'pca_product_attribute_unique');
                $table->index('catalog_attribute_id', 'pca_attribute_index');
            });
        }

        if (! Schema::hasTable('product_variant_attribute_values')) {
            Schema::create('product_variant_attribute_values', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('product_variant_id');
                $table->unsignedInteger('catalog_attribute_id');
                $table->unsignedInteger('catalog_attribute_value_id');
                $table->timestamps();
                $table->unique(['product_variant_id', 'catalog_attribute_id'], 'pvav_variant_attribute_unique');
                $table->index('catalog_attribute_value_id', 'pvav_value_index');
            });
        }

        $this->backfill();
    }

    private function backfill(): void
    {
        if (! Schema::hasColumn('product_variants', 'color') || ! Schema::hasColumn('product_variants', 'size')) {
            return;
        }

        $now = now();
        DB::table('catalog_attributes')->insertOrIgnore([
            ['name' => 'اللون', 'name_en' => 'Color', 'code' => 'color', 'type' => 'color', 'is_filterable' => 1, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'المقاس', 'name_en' => 'Size', 'code' => 'size', 'type' => 'select', 'is_filterable' => 1, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $attributes = DB::table('catalog_attributes')->whereIn('code', ['color', 'size'])->pluck('id', 'code');

        $swatches = $this->storeSwatches();
        $live = fn () => DB::table('product_variants as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereNull('v.deleted_at')->whereNull('p.deleted_at')->where('p.type', 'is_variant');

        foreach (['color', 'size'] as $position => $field) {
            $attributeId = (int) $attributes[$field];
            $values = $live()->whereNotNull("v.$field")->where("v.$field", '<>', '')
                ->distinct()->orderBy("v.$field")->pluck("v.$field")->all();
            if ($field === 'size') {
                $values = SizeOrder::sort($values); // S, M, L… not alphabetical
            }
            $rows = [];
            foreach ($values as $i => $value) {
                $value = trim((string) $value);
                if ($value === '' || mb_strlen($value) > 100) {
                    continue;
                }
                $rows[] = [
                    'catalog_attribute_id' => $attributeId, 'value' => $value,
                    'hex' => $field === 'color' ? StoreSwatches::hexFor($value, $swatches) : null,
                    'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('catalog_attribute_values')->insertOrIgnore($chunk);
            }
            $valueIds = DB::table('catalog_attribute_values')->where('catalog_attribute_id', $attributeId)
                ->whereNull('deleted_at')->pluck('id', 'value')->mapWithKeys(fn ($id, $v) => [mb_strtolower($v) => $id]);

            $live()->whereNotNull("v.$field")->where("v.$field", '<>', '')
                ->select('v.id', 'v.product_id', "v.$field as value")->orderBy('v.id')
                ->chunk(500, function ($variants) use ($attributeId, $valueIds, $position, $now) {
                    $links = [];
                    $axes = [];
                    foreach ($variants as $variant) {
                        $valueId = $valueIds[mb_strtolower(trim((string) $variant->value))] ?? null;
                        if (! $valueId) {
                            continue;
                        }
                        $links[] = [
                            'product_variant_id' => $variant->id, 'catalog_attribute_id' => $attributeId,
                            'catalog_attribute_value_id' => $valueId, 'created_at' => $now, 'updated_at' => $now,
                        ];
                        $axes[$variant->product_id] = [
                            'product_id' => $variant->product_id, 'catalog_attribute_id' => $attributeId,
                            'role' => 'axis', 'position' => $position, 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                    DB::table('product_variant_attribute_values')->insertOrIgnore($links);
                    DB::table('product_catalog_attributes')->insertOrIgnore(array_values($axes));
                });
        }
    }

    /** The store's own colour → hex map (store settings), if there is one. */
    private function storeSwatches(): array
    {
        try {
            if (Schema::hasTable('store_settings') && Schema::hasColumn('store_settings', 'color_swatches')) {
                $raw = DB::table('store_settings')->value('color_swatches');
                $map = is_string($raw) ? json_decode($raw, true) : $raw;

                return StoreSwatches::sanitize(is_array($map) ? $map : []);
            }
        } catch (Throwable) {
        }

        return [];
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variant_attribute_values');
        Schema::dropIfExists('product_catalog_attributes');
        Schema::dropIfExists('catalog_attribute_values');
        Schema::dropIfExists('catalog_attributes');
    }
};
