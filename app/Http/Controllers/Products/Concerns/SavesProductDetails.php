<?php

namespace App\Http\Controllers\Products\Concerns;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Models\Unit;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use App\Services\CatalogAttributes;
use App\utils\helpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Intervention\Image\ImageManagerStatic as Image;

/**
 * Helpers shared by ProductsController::store() and ::update(): variant images
 * and catalog fields, multi-category / sub-category ordering, tags, FAQs and
 * product packs. Moved verbatim from ProductsController.
 */
trait SavesProductDetails
{
    /**
     * Store an uploaded variant image under public/images/products/ (same convention as product images).
     * Resizes to 800x800 (keeping aspect ratio). Returns the stored filename, or 'no-image.png' when no/invalid file.
     */
    private function storeVariantImage($file): string
    {
        if (! $file) {
            return 'no-image.png';
        }

        try {
            $ext = strtolower($file->getClientOriginalExtension());
            if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $ext = 'jpg';
            }
            $filename = rand(11111111, 99999999).'.'.$ext;

            $image_resize = Image::make($file->getRealPath());
            helpers::apply_product_image_resize($image_resize)
                ->save(public_path('/images/products/'.$filename));

            return $filename;
        } catch (\Throwable $e) {
            return 'no-image.png';
        }
    }

    private function prepareCatalogVariants(Request $request): void
    {
        if ($request->input('type') !== 'is_variant') {
            return;
        }

        $input = $request->input('variants');
        $variants = is_string($input) ? json_decode($input, true) : $input;
        if (! is_array($variants)) {
            return;
        }

        Validator::make(['variants' => $variants], [
            'variants.*' => 'array',
            'variants.*.color' => 'nullable|string|max:100',
            'variants.*.size' => 'nullable|string|max:100',
        ])->validate();

        // Attribute axes (اللون، السعة، النكهة…): names and color/size come from the values.
        [$axisIds, $variants] = app(VariantAxes::class)->prepare($request->input('axes'), array_values($variants));
        $request->attributes->set('variant_axes', $axisIds);

        if (! $axisIds) {
            foreach ($variants as &$variant) {
                $fields = $this->catalogVariantFields($variant);
                $variant = array_replace($variant, $fields);
                $attributes = array_filter($fields, fn ($value) => $value !== null);
                if ($attributes) {
                    $variant['text'] = implode(' / ', $attributes);
                }
            }
            unset($variant);
        }

        $request->merge(['variants' => is_string($input) ? json_encode($variants, JSON_UNESCAPED_UNICODE) : $variants]);
    }

    /** After the variants are saved: store the product's attribute axes and each variant's values. */
    /**
     * Check the product's specs («المواصفات») before saving. Runs after
     * prepareCatalogVariants(), so an attribute can't be both a variant axis
     * and a spec. Null means the request sent no specs (older clients).
     */
    private function prepareProductSpecs(Request $request): void
    {
        $axes = $request->input('type') === 'is_variant' ? (array) $request->attributes->get('variant_axes', []) : [];
        $request->attributes->set('product_specs', app(ProductSpecs::class)->prepare($request->input('specs'), $axes));
    }

    /** Save the specs prepared above, or link material / season for clients that only send those. */
    private function syncProductSpecs(Request $request, Product $product): void
    {
        $specs = $request->attributes->get('product_specs');
        if ($specs === null) {
            app(ProductSpecs::class)->syncFromColumns($product);
        } else {
            app(ProductSpecs::class)->sync($product, $specs);
        }
    }

    private function syncVariantAxes(Request $request, Product $product): void
    {
        $input = $request->input('variants');
        $variants = is_string($input) ? json_decode($input, true) : $input;

        // A client that does not know about axes (no `axes` field) and sends no
        // colour / size leaves the product's attribute links as they are.
        if ($request->input('type') === 'is_variant' && ! $request->has('axes') && is_array($variants)
            && ! collect($variants)->contains(fn ($v) => filled($v['color'] ?? null) || filled($v['size'] ?? null))) {
            return;
        }

        app(VariantAxes::class)->sync(
            $product,
            (array) $request->attributes->get('variant_axes', []),
            is_array($variants) && $request->input('type') === 'is_variant' ? array_values($variants) : []
        );
    }

    private function catalogVariantFields(array $variant): array
    {
        return array_map(
            fn ($value) => filled($value) ? trim($value) : null,
            array_intersect_key($variant, array_flip(CatalogAttributes::VARIANT_FIELDS))
        );
    }

    /**
     * @return array<int, int>
     */
    protected function normalizeMultiCategoryIds($raw): array
    {
        return $this->normalizeOrderedMultiIds($raw);
    }

    /**
     * Decode request input to a flat int list, preserving order and first occurrence of each id.
     *
     * @return array<int, int>
     */
    protected function normalizeOrderedMultiIds($raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = preg_split('/\s*,\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
        }
        if (! is_array($raw)) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($raw as $v) {
            if ($v === null || $v === '' || $v === 'null') {
                continue;
            }
            $i = (int) $v;
            if ($i <= 0 || isset($seen[$i])) {
                continue;
            }
            $seen[$i] = true;
            $out[] = $i;
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $orderedIds
     * @return array<int, int>
     */
    protected function filterCategoryIdsPreservingOrder(array $orderedIds): array
    {
        if ($orderedIds === []) {
            return [];
        }
        $allowed = Category::whereNull('deleted_at')
            ->whereIn('id', $orderedIds)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->flip()
            ->all();
        $out = [];
        foreach ($orderedIds as $id) {
            $id = (int) $id;
            if ($id > 0 && isset($allowed[$id])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $orderedIds
     * @return array<int, int>
     */
    protected function filterSubcategoryIdsPreservingOrder(array $orderedIds): array
    {
        if ($orderedIds === []) {
            return [];
        }
        $allowed = SubCategory::whereIn('id', $orderedIds)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->flip()
            ->all();
        $out = [];
        foreach ($orderedIds as $id) {
            $id = (int) $id;
            if ($id > 0 && isset($allowed[$id])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * Normalize the incoming tags payload (JSON string or array) to a clean string list.
     */
    protected function normalizeTags($raw): array
    {
        $val = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);

        return collect($val)
            ->map(fn ($t) => is_array($t) ? trim((string) ($t['text'] ?? $t['name'] ?? '')) : trim((string) $t))
            ->filter(fn ($t) => $t !== '')
            ->unique()
            ->take(30)
            ->values()
            ->all();
    }

    /**
     * Normalize the incoming FAQs payload (JSON string or array) to [{question, answer}].
     */
    protected function normalizeFaqs($raw): array
    {
        $val = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);

        return collect($val)
            ->map(fn ($f) => is_array($f) ? [
                'question' => trim((string) ($f['question'] ?? '')),
                'answer' => trim((string) ($f['answer'] ?? '')),
            ] : null)
            ->filter(fn ($f) => $f && $f['question'] !== '')
            ->take(30)
            ->values()
            ->all();
    }

    /**
     * Dual-write: pivot tables plus primary category/subcategory columns (first selected wins).
     */
    protected function syncProductMultiCategories(Request $request, Product $product): void
    {
        $categoryDirty = false;
        $subDirty = false;

        if (Schema::hasTable('category_product') && $request->has('multi_category_ids')) {
            $ids = $this->normalizeOrderedMultiIds($request->input('multi_category_ids'));
            if ($ids !== []) {
                $valid = $this->filterCategoryIdsPreservingOrder($ids);
                if ($valid !== []) {
                    $product->category_id = $valid[0];
                    $categoryDirty = true;
                    $product->categories()->sync($valid);
                }
            }
        }

        if (Schema::hasTable('product_subcategory') && $request->has('multi_subcategory_ids')) {
            $subIds = $this->normalizeOrderedMultiIds($request->input('multi_subcategory_ids'));
            if ($subIds !== []) {
                $validSub = $this->filterSubcategoryIdsPreservingOrder($subIds);
                $product->sub_category_id = $validSub !== [] ? $validSub[0] : null;
                $subDirty = true;
                $product->subcategories()->sync($validSub);
            } else {
                $product->sub_category_id = null;
                $subDirty = true;
                $product->subcategories()->detach();
            }
        }

        if ($categoryDirty || $subDirty) {
            $product->saveQuietly();
        }
    }

    /**
     * Multi-Pack Selling: persist / reconcile a product's selling packs.
     *
     * Only runs when the global feature toggle is on; otherwise existing packs
     * are left untouched so turning the feature off never destroys config. The
     * incoming "packs" payload is a JSON array of
     * { id?, name, barcode?, multiplier, price, is_active, is_default,
     *   product_variant_id?, variant_name? }. The default pack has no barcode
     * (it sells under the item's own code); ProductCodes validated the rest.
     *
     * Single products keep one flat pack list (product_variant_id NULL).
     * Variant products carry one pack list per variant: each row is resolved to
     * its variant by product_variant_id (existing variants) or by variant_name
     * (variants created in the same submit) — must be called AFTER variants are
     * persisted. Exactly one default pack (multiplier 1, always active) is
     * guaranteed per scope that has rows. Packs are matched by id: existing
     * rows are updated, new rows inserted, removed rows soft-deleted (which
     * also drops packs of deleted variants).
     */
    protected function syncProductPacks(Request $request, Product $product): void
    {
        $setting = Setting::whereNull('deleted_at')->first();
        if (! (bool) ($setting->enable_multi_pack_selling ?? false)) {
            return;
        }

        if (! in_array($product->type, ['is_single', 'is_variant'], true) || ! $request->has('packs')) {
            return;
        }

        $raw = $request->input('packs');
        $packs = is_array($raw) ? $raw : json_decode($raw, true);
        if (! is_array($packs)) {
            $packs = [];
        }

        // Variant products: map submitted rows to their persisted variants.
        $isVariantProduct = $product->type === 'is_variant';
        $variants = $isVariantProduct
            ? ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')->get()
            : collect();
        $variantIdByName = $variants->pluck('id', 'name');
        $variantPriceById = $variants->pluck('price', 'id');

        // Sanitize incoming rows and group them per scope: NULL for a single
        // product, the variant id for variant products. Drop anything invalid
        // or pointing at a variant that no longer exists.
        $groups = [];
        $hasDefault = [];
        foreach ($packs as $p) {
            $variantId = null;
            if ($isVariantProduct) {
                $vid = ! empty($p['product_variant_id']) ? (int) $p['product_variant_id'] : null;
                $vname = isset($p['variant_name']) ? (string) $p['variant_name'] : '';
                if ($vid && $variantPriceById->has($vid)) {
                    $variantId = $vid;
                } elseif ($vname !== '' && $variantIdByName->has($vname)) {
                    $variantId = (int) $variantIdByName[$vname];
                } else {
                    continue; // orphan row — its variant was removed or never saved
                }
            }
            $scope = $variantId ?? 0;

            $name = isset($p['name']) ? trim((string) $p['name']) : '';
            $multiplier = isset($p['multiplier']) ? (float) $p['multiplier'] : 0;
            $price = isset($p['price']) ? (float) $p['price'] : 0;
            $isDefault = ! empty($p['is_default']);
            $isActive = $isDefault ? true : ! empty($p['is_active']);

            if ($isDefault) {
                if (! empty($hasDefault[$scope])) {
                    continue; // only the first default wins per scope
                }
                // Force the canonical default: multiplier 1, active, named.
                $multiplier = 1.0;
                $name = $name !== '' ? $name : 'Default';
                // Default pack sells in the base unit; fall back to the variant
                // (or product) price when no explicit price was set so it never
                // sells at 0.
                if ($price <= 0) {
                    $price = $variantId !== null
                        ? (float) ($variantPriceById[$variantId] ?? 0)
                        : (float) $product->price;
                }
                $hasDefault[$scope] = true;
            } elseif ($name === '' || $multiplier <= 0 || $price < 0) {
                continue;
            }

            $barcode = $isDefault ? '' : trim((string) ($p['barcode'] ?? ''));
            $groups[$scope][] = [
                'id' => ! empty($p['id']) ? (int) $p['id'] : null,
                'product_variant_id' => $variantId,
                'name' => $name,
                'barcode' => $barcode !== '' ? mb_substr($barcode, 0, 191) : null,
                'multiplier' => $multiplier,
                'price' => max(0, $price),
                'is_active' => $isActive,
                'is_default' => $isDefault,
            ];
        }

        // Guarantee a default pack per scope that has rows. Single products
        // always keep their scope so the base-unit pack survives an empty list.
        if (! $isVariantProduct && ! isset($groups[0])) {
            $groups[0] = [];
        }
        foreach ($groups as $scope => $rows) {
            if (empty($hasDefault[$scope])) {
                $variantId = $isVariantProduct ? (int) $scope : null;
                array_unshift($groups[$scope], [
                    'id' => null,
                    'product_variant_id' => $variantId,
                    'name' => 'Default',
                    'barcode' => null,
                    'multiplier' => 1.0,
                    'price' => max(0, $variantId !== null
                        ? (float) ($variantPriceById[$variantId] ?? 0)
                        : (float) $product->price),
                    'is_active' => true,
                    'is_default' => true,
                ]);
            }
        }

        // Reconcile against existing rows by id.
        // Packs are saved one by one: clear the old barcodes first (before
        // loading, so an unchanged barcode is still written back) so two packs
        // can swap barcodes without tripping the unique index.
        ProductPack::where('product_id', $product->id)->whereNull('deleted_at')->whereNotNull('barcode')->update(['barcode' => null]);
        $existing = ProductPack::where('product_id', $product->id)->whereNull('deleted_at')->get()->keyBy('id');
        $keptIds = [];

        foreach ($groups as $rows) {
            foreach ($rows as $row) {
                if ($row['id'] && $existing->has($row['id'])) {
                    $pack = $existing->get($row['id']);
                } else {
                    $pack = new ProductPack;
                    $pack->product_id = $product->id;
                }
                $pack->product_variant_id = $row['product_variant_id'];
                $pack->name = $row['name'];
                $pack->barcode = $row['barcode'];
                $pack->multiplier = $row['multiplier'];
                $pack->price = $row['price'];
                $pack->is_active = $row['is_active'];
                $pack->is_default = $row['is_default'];
                $pack->save();
                $keptIds[] = $pack->id;
            }
        }

        // Soft-delete rows that were removed in the UI (or whose variant was
        // deleted / whose product changed type).
        ProductPack::where('product_id', $product->id)
            ->whereNull('deleted_at')
            ->whereNotIn('id', $keptIds ?: [0])
            ->delete();
    }
}
