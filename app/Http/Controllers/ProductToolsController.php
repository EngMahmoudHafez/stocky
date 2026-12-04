<?php

namespace App\Http\Controllers;

use App\Imports\ProductImport;
use App\Models\Language;
use App\Models\Product;
use App\Models\ProductVariant;
use Excel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product helpers for the admin forms (Phase 4 – W1-C).
 */
class ProductToolsController extends Controller
{
    /** Most rows one bulk price operation previews / applies. */
    private const BULK_MAX_ROWS = 2000;

    private const ROUNDING = ['none', '0.5', '1', '5', '10'];

    /**
     * PHP's max_input_vars: the product edit form sends variants as bracket
     * fields and refuses to save when they would exceed it (PHP would drop the
     * extra fields silently and the update would delete those variants).
     */
    public function limits(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        return response()->json(['max_input_vars' => (int) ini_get('max_input_vars')]);
    }

    /**
     * POST product_tools/bulk_prices/preview — rows matching the filters with
     * their current and new price/cost. Selling prices live on each variant
     * for variant products and on the product otherwise, so a "row" is one of
     * those. Nothing is written.
     */
    public function bulkPricesPreview(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);
        $params = $this->validateBulk($request, false);

        $rows = $this->bulkRows($params, null, false);
        $truncated = count($rows) > self::BULK_MAX_ROWS;

        return response()->json([
            'rows' => array_slice($rows, 0, self::BULK_MAX_ROWS),
            'truncated' => $truncated,
            'max_rows' => self::BULK_MAX_ROWS,
        ]);
    }

    /**
     * POST product_tools/bulk_prices/apply — same parameters plus the `keys`
     * the user confirmed in the preview. Rows are re-read under lock and
     * recomputed with the same code as the preview; a row that would go
     * negative or below its minimum selling price is refused with a message
     * while the others are saved. Every change is written to the log.
     */
    public function bulkPricesApply(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'update', Product::class);
        $params = $this->validateBulk($request, true);

        $result = DB::transaction(function () use ($params) {
            $rows = $this->bulkRows($params, $params['keys'], true);
            $updated = [];
            $rejected = [];
            $unchanged = 0;

            foreach ($rows as $row) {
                if ($row['error']) {
                    $rejected[] = ['key' => $row['key'], 'name' => $row['name'], 'error' => $row['error']];

                    continue;
                }
                if (! $row['changed']) {
                    $unchanged++;

                    continue;
                }
                $model = $row['variant_id']
                    ? ProductVariant::find($row['variant_id'])
                    : Product::find($row['product_id']);
                $model->price = $row['new_price'];
                $model->cost = $row['new_cost'];
                $model->save();
                $updated[] = $row;
            }

            return compact('updated', 'rejected', 'unchanged');
        });

        if ($result['updated']) {
            // Phase 4 – W2-A: in «سجل العمليات» instead of the server log.
            \App\Services\AuditLog::record('product.bulk_price', null, [
                'user_id' => $user->id,
                'before' => array_map(fn ($r) => ['key' => $r['key'], 'code' => $r['code'], 'price' => $r['old_price'], 'cost' => $r['old_cost']], $result['updated']),
                'after' => array_map(fn ($r) => ['key' => $r['key'], 'code' => $r['code'], 'price' => $r['new_price'], 'cost' => $r['new_cost']], $result['updated']),
                'meta' => ['rows' => count($result['updated']), 'price' => $params['price'], 'cost' => $params['cost'], 'rounding' => $params['rounding']],
            ]);
        }

        return response()->json([
            'updated' => count($result['updated']),
            'unchanged' => $result['unchanged'],
            'rejected' => $result['rejected'],
        ]);
    }

    /**
     * POST products/import/color-size — Excel rows sharing a product code with
     * colour/size columns become one variant product (see ProductImport for
     * the template). The single/variant/service importers are unchanged.
     */
    public function importColorSize(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'product_import', Product::class);
        // The multipart upload carries no X-Locale header, so the form sends
        // the UI language; the per-row errors must reach the user in it.
        $locale = strtolower((string) $request->input('locale'));
        if (in_array($locale, Language::SUPPORTED_LOCALES, true)) {
            app()->setLocale($locale);
        }
        $request->validate(['products' => 'required|file|mimes:xls,xlsx|max:20480']);
        @set_time_limit(600);

        $rows = Excel::toArray(new ProductImport, $request->file('products'))[0] ?? [];
        $result = ProductImport::importColorSize($rows);

        return response()->json(['status' => true] + $result);
    }

    private function validateBulk(Request $request, bool $apply): array
    {
        $modes = ['keep', 'set', 'percent', 'amount'];
        $data = $request->validate([
            'category_id' => 'nullable|integer',
            'brand_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'price' => 'required|array',
            'price.mode' => ['required', Rule::in($modes)],
            'price.value' => 'nullable|required_unless:price.mode,keep|numeric|between:-1000000,100000000',
            'cost' => 'required|array',
            'cost.mode' => ['required', Rule::in($modes)],
            'cost.value' => 'nullable|required_unless:cost.mode,keep|numeric|between:-1000000,100000000',
            'rounding' => ['nullable', Rule::in(self::ROUNDING)],
            'keys' => [$apply ? 'required' : 'nullable', 'array', 'max:'.self::BULK_MAX_ROWS],
            'keys.*' => ['string', 'regex:/^[pv]:\d+$/'],
        ]);

        if ($data['price']['mode'] === 'keep' && $data['cost']['mode'] === 'keep') {
            throw ValidationException::withMessages(['price' => $this->msg('Choose a change for the price or the cost.', 'اختار تغيير للسعر أو للتكلفة.')]);
        }
        foreach (['price', 'cost'] as $field) {
            if ($data[$field]['mode'] === 'set' && (float) $data[$field]['value'] < 0) {
                throw ValidationException::withMessages(["{$field}.value" => $this->msg('The new value cannot be negative.', 'القيمة الجديدة مينفعش تكون بالسالب.')]);
            }
        }
        $data['rounding'] = $data['rounding'] ?? 'none';
        $data['keys'] = $data['keys'] ?? null;

        return $data;
    }

    /**
     * Rows for the filters (preview) or for the confirmed keys (apply).
     *
     * @return array<int, array<string, mixed>>
     */
    private function bulkRows(array $params, ?array $keys, bool $lock): array
    {
        $products = Product::query()->whereNull('products.deleted_at')->where('type', '!=', 'is_variant');
        $variants = ProductVariant::query()->with('product:id,name,code,min_price')
            ->whereNull('product_variants.deleted_at')
            ->whereHas('product', fn ($q) => $q->whereNull('deleted_at')->where('type', 'is_variant'));

        if ($keys !== null) {
            $productIds = $variantIds = [];
            foreach ($keys as $key) {
                [$kind, $id] = explode(':', $key);
                $kind === 'p' ? $productIds[] = (int) $id : $variantIds[] = (int) $id;
            }
            $products->whereIn('id', $productIds ?: [0]);
            $variants->whereIn('product_variants.id', $variantIds ?: [0]);
        } else {
            $this->filterProducts($products, $params, true);
            $variants->whereHas('product', fn ($q) => $this->filterProducts($q, $params, false));
            $search = trim((string) ($params['search'] ?? ''));
            if ($search !== '') {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $variants->where(function ($q) use ($like) {
                    $q->where('product_variants.code', 'like', $like)
                        ->orWhere('product_variants.name', 'like', $like)
                        ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like)->orWhere('code', 'like', $like));
                });
            }
        }

        $cap = self::BULK_MAX_ROWS + 1;
        $products->orderBy('name')->orderBy('id')->limit($cap);
        $variants->orderBy('product_id')->orderBy('product_variants.id')->limit($cap);
        if ($lock) {
            $products->lockForUpdate();
            $variants->lockForUpdate();
        }

        $rows = [];
        foreach ($products->get(['id', 'name', 'code', 'price', 'cost', 'min_price']) as $p) {
            $rows[] = $this->priceRow($params, 'p:'.$p->id, $p->id, null, $p->name, null, $p->code, (float) $p->price, (float) $p->cost, (float) $p->min_price);
        }
        foreach ($variants->get(['product_variants.id', 'product_variants.product_id', 'product_variants.name', 'product_variants.code', 'product_variants.price', 'product_variants.cost', 'product_variants.min_price']) as $v) {
            $rows[] = $this->priceRow($params, 'v:'.$v->id, $v->product_id, $v->id, $v->product->name ?? '', $v->name, $v->code, (float) $v->price, (float) $v->cost, (float) $v->min_price);
        }

        return $rows;
    }

    /** Category (main or extra), brand and — for single products — search. */
    private function filterProducts($query, array $params, bool $withSearch)
    {
        if (! empty($params['category_id'])) {
            $categoryId = (int) $params['category_id'];
            $query->where(function ($q) use ($categoryId) {
                $q->where('category_id', $categoryId)
                    ->orWhereHas('categories', fn ($c) => $c->where('categories.id', $categoryId));
            });
        }
        if (! empty($params['brand_id'])) {
            $query->where('brand_id', (int) $params['brand_id']);
        }
        $search = trim((string) ($params['search'] ?? ''));
        if ($withSearch && $search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like));
        }

        return $query;
    }

    private function priceRow(array $params, string $key, int $productId, ?int $variantId, string $name, ?string $variant, ?string $code, float $oldPrice, float $oldCost, float $minPrice): array
    {
        $newPrice = $this->adjust($oldPrice, $params['price'], $params['rounding']);
        $newCost = $this->adjust($oldCost, $params['cost'], 'none');

        $error = null;
        if ($newPrice < 0 || $newCost < 0) {
            $error = $this->msg('The new price or cost would be negative.', 'السعر أو التكلفة الجديدة هتبقى بالسالب.');
        } elseif ($minPrice > 0 && $newPrice < $minPrice) {
            $error = $this->msg(
                'New price '.$this->num($newPrice).' is below the minimum selling price '.$this->num($minPrice).'.',
                'السعر الجديد '.$this->num($newPrice).' أقل من أقل سعر بيع '.$this->num($minPrice).'.'
            );
        }

        return [
            'key' => $key,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'name' => $name,
            'variant' => $variant,
            'code' => $code,
            'old_price' => round($oldPrice, 3),
            'new_price' => $newPrice,
            'old_cost' => round($oldCost, 3),
            'new_cost' => $newCost,
            'min_price' => round($minPrice, 3),
            'changed' => abs($newPrice - $oldPrice) > 0.0005 || abs($newCost - $oldCost) > 0.0005,
            'error' => $error,
        ];
    }

    private function adjust(float $old, array $change, string $rounding): float
    {
        $value = (float) ($change['value'] ?? 0);
        switch ($change['mode']) {
            case 'set':
                $new = $value;
                break;
            case 'percent':
                $new = $old * (1 + $value / 100);
                break;
            case 'amount':
                $new = $old + $value;
                break;
            default:
                return round($old, 3);
        }
        if ($rounding !== 'none' && $new > 0) {
            $step = (float) $rounding;
            $new = round($new / $step) * $step;
        }

        return round($new, 2);
    }

    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function msg(string $en, string $ar): string
    {
        return app()->getLocale() === 'en' ? $en : $ar;
    }
}
