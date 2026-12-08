<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Category templates: the attributes a new product in a category usually
 * varies by (axes) and describes itself with (specs). The product form fills
 * them in when the category is picked; products keep their own choices.
 *
 * Categories with products start from what most of their products already
 * use (more than half), so existing shops don't begin with empty templates.
 * Variant products not linked to attributes yet count by their colour / size
 * columns, the same fallback the product form uses.
 */
return new class extends Migration
{
    private const MAX_AXES = 3;

    private const MAX_SPECS = 10;

    public function up(): void
    {
        if (! Schema::hasTable('category_catalog_attributes')) {
            Schema::create('category_catalog_attributes', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('category_id');
                $table->unsignedInteger('catalog_attribute_id');
                $table->string('role', 10); // axis | spec
                $table->unsignedTinyInteger('position')->default(0);
                $table->timestamps();
                $table->unique(['category_id', 'catalog_attribute_id'], 'cca_category_attribute_unique');
                $table->index('catalog_attribute_id', 'cca_attribute_index');
            });
        }

        $this->backfill();
    }

    private function backfill(): void
    {
        if (! Schema::hasTable('product_catalog_attributes') || ! Schema::hasTable('product_spec_values')) {
            return;
        }

        $done = DB::table('category_catalog_attributes')->distinct()->pluck('category_id')->all();
        $live = fn () => DB::table('products')->whereNull('products.deleted_at')->whereNotNull('products.category_id');
        $liveAttributes = DB::table('catalog_attributes')->whereNull('deleted_at')->pluck('id')->flip();

        $products = $live()->groupBy('category_id')->selectRaw('category_id, count(*) as total')->pluck('total', 'category_id');
        $variantProducts = $live()->where('type', 'is_variant')->groupBy('category_id')
            ->selectRaw('category_id, count(*) as total')->pluck('total', 'category_id');

        $axisUse = $live()->join('product_catalog_attributes as pca', 'pca.product_id', '=', 'products.id')
            ->where('products.type', 'is_variant')->where('pca.role', 'axis')
            ->groupBy('products.category_id', 'pca.catalog_attribute_id')
            ->selectRaw('products.category_id, pca.catalog_attribute_id, count(*) as uses, min(pca.position) as position')
            ->get();
        // Linked and unlinked products of one category add up per attribute.
        $axisUse = $axisUse->concat($this->unlinkedColourSize($live))
            ->groupBy(fn ($r) => $r->category_id.':'.$r->catalog_attribute_id)
            ->map(fn ($group) => (object) [
                'category_id' => $group->first()->category_id, 'catalog_attribute_id' => (int) $group->first()->catalog_attribute_id,
                'uses' => (int) $group->sum('uses'), 'position' => (int) $group->min('position'),
            ])
            ->groupBy('category_id');
        $specUse = $live()->join('product_spec_values as psv', 'psv.product_id', '=', 'products.id')
            ->groupBy('products.category_id', 'psv.catalog_attribute_id')
            ->selectRaw('products.category_id, psv.catalog_attribute_id, count(*) as uses, min(psv.position) as position')
            ->get()->groupBy('category_id');

        $now = now();
        foreach ($products as $categoryId => $total) {
            if (in_array($categoryId, $done)) {
                continue;
            }
            $common = fn ($rows, $count, $max) => collect($rows)
                ->filter(fn ($r) => isset($liveAttributes[$r->catalog_attribute_id]) && $r->uses * 2 > $count)
                ->sortBy([['uses', 'desc'], ['position', 'asc']])
                ->take($max)->pluck('catalog_attribute_id')->map(fn ($id) => (int) $id)->values();

            $axes = $common($axisUse[$categoryId] ?? [], (int) ($variantProducts[$categoryId] ?? 0), self::MAX_AXES);
            $specs = $common($specUse[$categoryId] ?? [], (int) $total, self::MAX_SPECS)->diff($axes)->values();

            $rows = [];
            foreach (['axis' => $axes, 'spec' => $specs] as $role => $ids) {
                foreach ($ids as $position => $attributeId) {
                    $rows[] = [
                        'category_id' => $categoryId, 'catalog_attribute_id' => $attributeId, 'role' => $role,
                        'position' => $position, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            DB::table('category_catalog_attributes')->insertOrIgnore($rows);
        }
    }

    /** Colour / size use of variant products with no attribute links, per category. */
    private function unlinkedColourSize(callable $live)
    {
        $builtIn = DB::table('catalog_attributes')->whereIn('code', ['color', 'size'])->pluck('id', 'code');
        $rows = collect();
        foreach (['color' => 0, 'size' => 1] as $field => $position) {
            if (! isset($builtIn[$field]) || ! Schema::hasColumn('product_variants', $field)) {
                continue;
            }
            $rows = $rows->concat($live()->where('products.type', 'is_variant')
                ->whereNotExists(fn ($q) => $q->from('product_catalog_attributes as pca')->whereColumn('pca.product_id', 'products.id')->where('pca.role', 'axis'))
                ->whereExists(fn ($q) => $q->from('product_variants as v')->whereColumn('v.product_id', 'products.id')
                    ->whereNull('v.deleted_at')->whereNotNull("v.{$field}")->where("v.{$field}", '<>', ''))
                ->groupBy('products.category_id')
                ->selectRaw('products.category_id, ? as catalog_attribute_id, count(*) as uses, ? as position', [$builtIn[$field], $position])
                ->get());
        }

        return $rows;
    }

    public function down(): void
    {
        Schema::dropIfExists('category_catalog_attributes');
    }
};
