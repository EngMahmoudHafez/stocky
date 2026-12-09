<?php

namespace App\Http\Controllers;

use App\Models\CatalogAttribute;
use App\Models\CatalogAttributeValue;
use App\Models\Product;
use App\Services\Catalog\CategoryTemplates;
use App\Services\Catalog\ProductSpecs;
use App\Services\Catalog\VariantAxes;
use App\Services\StoreSwatches;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product attributes screen (خصائص المنتجات): the shop defines its own
 * attributes («السعة»، «النكهة»، «الحجم»…) and their values. Products pick
 * them as variant axes in the product form.
 *
 * Anyone who can see or add products can list them; changing them needs
 * products_edit. An attribute or value that products use cannot be deleted,
 * and renaming a value renames the variants built from it.
 */
class CatalogAttributeController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user('api');
        abort_unless($user->can('view', Product::class) || $user->can('create', Product::class) || $user->can('update', Product::class), 403);
        abort_unless(VariantAxes::ready(), 404);

        // Products using the attribute as a variant axis or a spec.
        $productCounts = DB::query()->fromSub($this->productUses(), 'u')
            ->groupBy('attribute_id')->selectRaw('attribute_id, count(distinct product_id) as n')
            ->pluck('n', 'attribute_id');
        // Variants and products (specs) using each value.
        $valueCounts = DB::query()->fromSub($this->valueUses(), 'u')
            ->groupBy('value_id')->selectRaw('value_id, count(*) as n')
            ->pluck('n', 'value_id');

        $attributes = VariantAxes::catalog()->map(function (CatalogAttribute $attribute) use ($productCounts, $valueCounts) {
            $row = $attribute->toArray();
            $row['built_in'] = $attribute->code !== null;
            $row['products_count'] = (int) ($productCounts[$attribute->id] ?? 0);
            $row['values'] = $attribute->values->map(fn ($v) => $v->only(['id', 'value', 'value_en', 'hex', 'sort_order'])
                + ['variants_count' => (int) ($valueCounts[$v->id] ?? 0)])->values();

            return $row;
        });

        return response()->json(['attributes' => $attributes, 'max_axes' => CatalogAttribute::MAX_AXES]);
    }

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        $data = $this->validated($request);

        $attribute = DB::transaction(function () use ($data) {
            $attribute = CatalogAttribute::create($data['attribute'] + [
                'sort_order' => (int) CatalogAttribute::max('sort_order') + 1,
            ]);
            $this->saveValues($attribute, $data['values']);

            return $attribute;
        });

        return response()->json(['success' => true, 'id' => $attribute->id]);
    }

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        $attribute = CatalogAttribute::findOrFail($id);
        $data = $this->validated($request, $attribute);

        DB::transaction(function () use ($attribute, $data) {
            if ($attribute->code !== null) {
                unset($data['attribute']['type']); // built-in colour / size keep their type
            }
            $attribute->update($data['attribute']);
            $this->saveValues($attribute, $data['values']);
        });

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        $attribute = CatalogAttribute::findOrFail($id);

        if ($attribute->code !== null) {
            throw ValidationException::withMessages(['attribute' => [$this->msg(
                'دي خاصية أساسية في البرنامج ومينفعش تتمسح. تقدر تغيّر اسمها.',
                'This is a built-in attribute and cannot be deleted. You can rename it.'
            )]]);
        }
        $used = DB::query()->fromSub($this->productUses(), 'u')->where('attribute_id', $attribute->id)->distinct()->count('product_id');
        if ($used > 0) {
            throw ValidationException::withMessages(['attribute' => [$this->msg(
                "الخاصية دي مستخدمة في {$used} صنف. شيلها من الأصناف الأول.",
                "This attribute is used by {$used} product(s). Remove it from them first."
            )]]);
        }

        DB::transaction(function () use ($attribute) {
            DB::table('product_catalog_attributes')->where('catalog_attribute_id', $attribute->id)->delete();
            if (ProductSpecs::ready()) {
                DB::table('product_spec_values')->where('catalog_attribute_id', $attribute->id)->delete(); // deleted products only
            }
            app(CategoryTemplates::class)->forgetAttribute((int) $attribute->id);
            $attribute->values()->delete();
            $attribute->delete();
        });

        return response()->json(['success' => true]);
    }

    /** @return array{attribute: array, values: array<int, array>} */
    private function validated(Request $request, ?CatalogAttribute $attribute = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('catalog_attributes', 'name')->whereNull('deleted_at')->ignore($attribute?->id)],
            'name_en' => 'nullable|string|max:100',
            'type' => ['required', Rule::in(CatalogAttribute::TYPES)],
            'unit' => 'nullable|string|max:30',
            'is_filterable' => 'boolean',
            'values' => 'array|max:300',
            'values.*.id' => 'nullable|integer',
            'values.*.value' => 'required|string|max:100',
            'values.*.value_en' => 'nullable|string|max:100',
            'values.*.hex' => 'nullable|string|max:9',
        ], [], [
            'name' => $this->msg('اسم الخاصية', 'attribute name'),
            'values.*.value' => $this->msg('القيمة', 'value'),
        ]);

        $values = [];
        $seen = [];
        foreach (array_values($data['values'] ?? []) as $i => $value) {
            $text = trim($value['value']);
            $key = mb_strtolower($text);
            if ($text === '' || isset($seen[$key])) {
                throw ValidationException::withMessages(["values.$i.value" => [$this->msg(
                    "القيمة «{$text}» متكررة.", "The value \"{$text}\" is repeated."
                )]]);
            }
            $seen[$key] = true;
            $values[] = [
                'id' => isset($value['id']) ? (int) $value['id'] : null,
                'value' => $text,
                'value_en' => filled($value['value_en'] ?? null) ? trim($value['value_en']) : null,
                'hex' => StoreSwatches::validHex($value['hex'] ?? null),
                'sort_order' => $i + 1,
            ];
        }

        return [
            'attribute' => [
                'name' => trim($data['name']),
                'name_en' => filled($data['name_en'] ?? null) ? trim($data['name_en']) : null,
                'type' => $data['type'],
                'unit' => filled($data['unit'] ?? null) ? trim($data['unit']) : null,
                'is_filterable' => (bool) ($data['is_filterable'] ?? true),
            ],
            'values' => $values,
        ];
    }

    /**
     * Replace the attribute's values: update kept ones (renaming the variants
     * that use them), add new ones, delete removed ones unless variants use them.
     */
    private function saveValues(CatalogAttribute $attribute, array $values): void
    {
        $existing = CatalogAttributeValue::where('catalog_attribute_id', $attribute->id)->get()->keyBy('id');
        $keep = [];
        $renamed = [];

        foreach ($values as $value) {
            $row = $value['id'] ? $existing->get($value['id']) : null;
            if ($row) {
                if ($row->value !== $value['value']) {
                    $renamed[] = $row->id;
                }
                $row->update(array_diff_key($value, ['id' => 1]));
                $keep[] = $row->id;

                continue;
            }
            $restored = CatalogAttributeValue::withTrashed()->where('catalog_attribute_id', $attribute->id)
                ->where('value', $value['value'])->first();
            if ($restored) {
                $restored->restore();
                $restored->update(array_diff_key($value, ['id' => 1]));
                $keep[] = $restored->id;
            } else {
                $keep[] = CatalogAttributeValue::create(array_diff_key($value, ['id' => 1]) + ['catalog_attribute_id' => $attribute->id])->id;
            }
        }

        $removed = $existing->keys()->diff($keep);
        if ($removed->isNotEmpty()) {
            $used = DB::query()->fromSub($this->valueUses(), 'u')->whereIn('u.value_id', $removed)
                ->join('catalog_attribute_values as cv', 'cv.id', '=', 'u.value_id')
                ->distinct()->pluck('cv.value');
            if ($used->isNotEmpty()) {
                throw ValidationException::withMessages(['values' => [$this->msg(
                    'مينفعش تمسح قيم مستخدمة في أصناف: '.$used->implode('، ').'.',
                    'Values used by products cannot be deleted: '.$used->implode(', ').'.'
                )]]);
            }
            // Only deleted variants still point at them: drop those links and the values for good,
            // so the same text can be added again later.
            DB::table('product_variant_attribute_values')->whereIn('catalog_attribute_value_id', $removed)->delete();
            if (ProductSpecs::ready()) {
                DB::table('product_spec_values')->whereIn('catalog_attribute_value_id', $removed)->delete();
            }
            CatalogAttributeValue::whereIn('id', $removed)->forceDelete();
        }

        if ($renamed) {
            app(VariantAxes::class)->renameVariantsUsing($renamed);
            app(ProductSpecs::class)->renameColumnsUsing($renamed);
        }
    }

    /** (product_id, attribute_id) for live products using an attribute as an axis or a spec. */
    private function productUses(): Builder
    {
        $axes = DB::table('product_catalog_attributes as pca')->join('products as p', 'p.id', '=', 'pca.product_id')
            ->whereNull('p.deleted_at')->select('pca.product_id', 'pca.catalog_attribute_id as attribute_id');
        if (ProductSpecs::ready()) {
            $axes->unionAll(DB::table('product_spec_values as s')->join('products as p', 'p.id', '=', 's.product_id')
                ->whereNull('p.deleted_at')->select('s.product_id', 's.catalog_attribute_id as attribute_id'));
        }

        return $axes;
    }

    /** One row per live variant or product (spec) using a value. */
    private function valueUses(): Builder
    {
        $variants = DB::table('product_variant_attribute_values as l')->join('product_variants as v', 'v.id', '=', 'l.product_variant_id')
            ->whereNull('v.deleted_at')->select('l.catalog_attribute_value_id as value_id');
        if (ProductSpecs::ready()) {
            $variants->unionAll(DB::table('product_spec_values as s')->join('products as p', 'p.id', '=', 's.product_id')
                ->whereNull('p.deleted_at')->select('s.catalog_attribute_value_id as value_id'));
        }

        return $variants;
    }

    private function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
