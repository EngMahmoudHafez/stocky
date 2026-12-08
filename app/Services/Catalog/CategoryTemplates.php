<?php

namespace App\Services\Catalog;

use App\Models\CatalogAttribute;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Category templates: which attributes a new product in the category varies
 * by (axes) and which specs it starts with. Only a starting point for the
 * product form; editing a template never touches existing products.
 */
class CategoryTemplates
{
    public const MAX_SPECS = 20;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= ProductSpecs::ready() && Schema::hasTable('category_catalog_attributes');
    }

    public static function reset(): void
    {
        self::$ready = null;
    }

    /**
     * [categoryId => ['axes' => [attributeId…], 'specs' => [attributeId…]]],
     * in display order. Deleted attributes are left out.
     *
     * @param  array<int, int>|null  $categoryIds  null = every category
     * @return array<int, array{axes: array<int, int>, specs: array<int, int>}>
     */
    public function forCategories(?array $categoryIds = null): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('category_catalog_attributes as t')
            ->join('catalog_attributes as a', 'a.id', '=', 't.catalog_attribute_id')
            ->whereNull('a.deleted_at')
            ->when($categoryIds !== null, fn ($q) => $q->whereIn('t.category_id', $categoryIds))
            ->orderBy('t.position')->orderBy('t.id')
            ->get(['t.category_id', 't.catalog_attribute_id', 't.role']);

        $templates = [];
        foreach ($rows as $row) {
            $templates[$row->category_id] ??= ['axes' => [], 'specs' => []];
            $templates[$row->category_id][$row->role === 'axis' ? 'axes' : 'specs'][] = (int) $row->catalog_attribute_id;
        }

        return $templates;
    }

    /**
     * Set a `template` ({axes, specs}) on each category model, for the
     * categories screen and the product form's category picker.
     *
     * @param  iterable<Category>  $categories
     */
    public static function attach(iterable $categories): void
    {
        $categories = collect($categories);
        $templates = app(self::class)->forCategories($categories->pluck('id')->map(fn ($id) => (int) $id)->all());
        foreach ($categories as $category) {
            $category->setAttribute('template', $templates[$category->id] ?? ['axes' => [], 'specs' => []]);
        }
    }

    /** @return array{axes: array<int, int>, specs: array<int, int>} */
    public function forCategory(int $categoryId): array
    {
        return $this->forCategories([$categoryId])[$categoryId] ?? ['axes' => [], 'specs' => []];
    }

    /**
     * Check the template sent by the categories screen: axes / specs as lists
     * of attribute ids. Null when neither was sent (older screens keep it).
     *
     * @return array{axes: array<int, int>, specs: array<int, int>}|null
     */
    public function prepare($axes, $specs): ?array
    {
        if (($axes === null && $specs === null) || ! self::ready()) {
            return null;
        }
        $axes = $this->ids($axes);
        $specs = $this->ids($specs);

        if (count($axes) > CatalogAttribute::MAX_AXES) {
            throw ValidationException::withMessages(['axes' => [self::msg(
                'أقصى عدد لخصائص المتغيرات '.CatalogAttribute::MAX_AXES.'.',
                'A category template can vary by at most '.CatalogAttribute::MAX_AXES.' attributes.'
            )]]);
        }
        if (count($specs) > self::MAX_SPECS) {
            throw ValidationException::withMessages(['specs' => [self::msg(
                'أقصى عدد للمواصفات في القالب '.self::MAX_SPECS.'.',
                'A category template can have at most '.self::MAX_SPECS.' specs.'
            )]]);
        }
        $attributes = CatalogAttribute::whereIn('id', [...$axes, ...$specs])->pluck('name', 'id');
        if ($attributes->count() !== count(array_unique([...$axes, ...$specs]))) {
            throw ValidationException::withMessages(['axes' => [self::msg(
                'خاصية من القالب مش موجودة. حدّث الصفحة وجرّب تاني.',
                'One of the template attributes no longer exists. Reload and try again.'
            )]]);
        }
        foreach (array_intersect($axes, $specs) as $attributeId) {
            $name = $attributes[$attributeId];
            throw ValidationException::withMessages(['specs' => [self::msg(
                "«{$name}» مختارة كخاصية للمتغيرات، فمينفعش تبقى مواصفة كمان.",
                "\"{$name}\" is already a variant attribute, so it can't also be a spec."
            )]]);
        }

        return ['axes' => $axes, 'specs' => $specs];
    }

    /** @param  array{axes: array<int, int>, specs: array<int, int>}  $template */
    public function save(int $categoryId, array $template): void
    {
        if (! self::ready()) {
            return;
        }
        $now = now();
        $rows = [];
        foreach (['axis' => $template['axes'], 'spec' => $template['specs']] as $role => $ids) {
            foreach (array_values($ids) as $position => $attributeId) {
                $rows[] = [
                    'category_id' => $categoryId, 'catalog_attribute_id' => $attributeId, 'role' => $role,
                    'position' => $position, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        DB::transaction(function () use ($categoryId, $rows) {
            DB::table('category_catalog_attributes')->where('category_id', $categoryId)->delete();
            DB::table('category_catalog_attributes')->insert($rows);
        });
    }

    /** An attribute was deleted: drop it from every template. */
    public function forgetAttribute(int $attributeId): void
    {
        if (self::ready()) {
            DB::table('category_catalog_attributes')->where('catalog_attribute_id', $attributeId)->delete();
        }
    }

    /** @return array<int, int> */
    private function ids($input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        $ids = [];
        foreach (is_array($input) ? $input : [] as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function msg(string $ar, string $en): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
