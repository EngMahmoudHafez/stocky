<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\Unit;
use App\Services\CashRegisterAccess;
use App\Services\Catalog\SizeOrder;
use App\Services\Catalog\VariantAxes;
use App\Services\CustomerTierPricing;
use App\Services\SaleGuard;
use App\Services\StockReservationService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POS lookups (read-only):
 *
 *   GET pos/variant-matrix/{product}?warehouse_id=&client_id=
 *       size × colour grid of one product for the variant picker. Each cell
 *       carries the exact get_products_pos row the cart adds (`row`), so the
 *       POS adds it through its normal path (Get_Product_Details) — prices,
 *       discount, tax, packs and the customer's tier are applied there, as
 *       for a card click. `price` is only the display price (tier when the
 *       customer has one).
 *
 *   GET pos/price-check?q=                     search (name / code / barcode), top 10
 *   GET pos/price-check/{product}?variant_id=  prices (retail, wholesale, tiers) +
 *                                              stock in every branch the user may see
 *
 * Same permission as the POS (Pos_view → SalePolicy::Sales_pos); branches are
 * limited to the user's own (all warehouses, or the assigned ones).
 */
class PosLookupController extends Controller
{
    public function __construct(
        private CashRegisterAccess $access,
        private CustomerTierPricing $tiers,
        private StockService $stock,
    ) {}

    // ------------------------------------------------------------ variant matrix

    public function variantMatrix(Request $request, int $productId)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'Sales_pos', Sale::class);
        $request->validate([
            'warehouse_id' => 'required|integer',
            'client_id' => 'nullable|integer',
        ]);
        $warehouseId = (int) $request->warehouse_id;
        app(SaleGuard::class)->assertWarehouse($user, $warehouseId);

        $product = Product::with('unitSale')->whereNull('deleted_at')->findOrFail($productId);
        $variants = $product->type === 'is_variant'
            ? ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')->orderBy('id')->get()
            : collect();

        // The POS's own product rows for this product (same prices / stock / packs
        // the grid shows), keyed by variant id (0 = no variant).
        $rows = $this->posRows($request, $product, $warehouseId)
            ->keyBy(fn ($row) => (int) ($row['product_variant_id'] ?? 0));

        // Stock of pieces the POS does not list (sold out while overselling is off).
        $rawStock = DB::table('product_warehouse')->whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)->where('product_id', $product->id)
            ->get(['product_variant_id', 'qte'])
            ->mapWithKeys(fn ($r) => [(int) ($r->product_variant_id ?? 0) => (float) $r->qte]);

        $clientId = $request->filled('client_id') ? (int) $request->client_id : null;
        $tier = $this->tiers->effectiveTier($clientId, $warehouseId);
        $guard = app(SaleGuard::class)->forClient($clientId, $warehouseId);
        $factor = $this->stock->toBaseUnits(1.0, $product->unitSale) ?: 1.0;
        $isService = $product->type === 'is_service';

        $cell = function (?ProductVariant $variant) use ($product, $rows, $rawStock, $guard, $factor, $isService) {
            $key = $variant ? (int) $variant->id : 0;
            $row = $rows->get($key);
            $retail = ($variant ? (float) $variant->price : (float) $product->price) * $factor;
            $wholesaleBase = $variant && (float) $variant->wholesale > 0 ? (float) $variant->wholesale : (float) ($product->wholesale_price ?? 0);
            $tierPrice = $guard->tierPrice(['product_id' => $product->id, 'sale_unit_id' => $product->unit_sale_id], $product, $variant);
            $stock = $isService ? null : ($row ? (float) $row['qte_sale'] : (float) ($rawStock[$key] ?? 0) / $factor);

            return [
                'id' => $variant?->id,
                'product_id' => (int) $product->id,
                'name' => $variant ? $variant->name : $product->name,
                'code' => $variant ? $variant->code : $product->code,
                'barcode' => $variant ? ($variant->gtin ?: $variant->code) : ($product->gtin ?: $product->code),
                'color' => null,
                'size' => null,
                'stock' => $stock,
                'price' => round($tierPrice ?? ($row ? (float) $row['Unit_price'] : $retail), 2),
                'retail_price' => round($row ? (float) $row['Unit_price'] : $retail, 2),
                'wholesale_price' => round($row ? (float) $row['Unit_price_wholesale'] : ($wholesaleBase > 0 ? $wholesaleBase * $factor : $retail), 2),
                'tier_applied' => $tierPrice !== null,
                // The POS can add only pieces it lists (it hides sold-out pieces
                // unless overselling is on, and pieces with no stock row here).
                'sellable' => $row !== null,
                'row' => $row,
            ];
        };

        // Grid rows/columns: the product's first two attributes (اللون × المقاس,
        // النكهة × الحجم…); older variants fall back to their colour / size.
        $matrix = $variants->isEmpty() ? null : app(VariantAxes::class)->matrixFor((int) $product->id);
        $cells = $variants->isEmpty()
            ? collect([$cell(null)])
            : $variants->map(fn ($variant) => array_merge($cell($variant), $matrix
                ? ['color' => $matrix['values'][$variant->id][0] ?? null, 'size' => $matrix['values'][$variant->id][1] ?? null]
                : $this->axesOf($variant)));

        if ($matrix && count($matrix['axes']) !== 2) {
            [$layout, $colors, $sizes] = ['list', [], []];
        } elseif ($matrix) {
            [$layout, $colors, $sizes] = $this->layout($cells, $matrix['axes'][0]['values'], $matrix['axes'][1]['code'] === 'size' ? null : $matrix['axes'][1]['values']);
        } else {
            [$layout, $colors, $sizes] = $this->layout($cells);
        }

        $image = explode(',', (string) $product->image)[0] ?: 'no-image.png';

        return response()->json([
            'product' => [
                'id' => (int) $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'image' => $image,
                'type' => $product->type,
                'unit' => $product->unitSale?->ShortName ?? '',
            ],
            'tier' => $tier ? [
                'id' => (int) $tier->id, 'name' => $tier->name, 'price_type' => $tier->price_type, 'discount_pct' => (float) $tier->discount_pct,
            ] : null,
            'allow_overselling' => StockService::oversellingAllowed(),
            'layout' => $layout,
            // Row / column values of the grid (named colors / sizes for older clients).
            'colors' => $colors,
            'sizes' => $sizes,
            'row_label' => $layout === 'matrix' ? ($matrix['axes'][0]['name'] ?? null) : null,
            'col_label' => $layout === 'matrix' ? ($matrix['axes'][1]['name'] ?? null) : null,
            'variants' => $cells->values()->all(),
        ]);
    }

    /**
     * Rows of PosController::GetProductsByParametre (the POS grid feed) for this
     * product, with the same parameters the POS sends, narrowed to its category
     * and brand. Reused as-is so the picker never prices differently from a
     * card click.
     */
    private function posRows(Request $request, Product $product, int $warehouseId): Collection
    {
        $sub = Request::create('/api/pos/get_products_pos', 'GET', [
            'warehouse_id' => $warehouseId, 'stock' => '1', 'product_service' => '1', 'product_combo' => '1',
            'category_id' => $product->category_id ?? '', 'brand_id' => $product->brand_id ?? '',
        ]);
        $sub->setUserResolver($request->getUserResolver());
        $data = app(PosController::class)->GetProductsByParametre($sub)->getData(true);

        return collect($data['products'] ?? [])
            ->filter(fn ($row) => (int) $row['id'] === (int) $product->id)
            ->values();
    }

    /** Colour and size of a variant: its own columns, else "colour / size" in its name. */
    private function axesOf(ProductVariant $variant): array
    {
        $color = trim((string) $variant->color);
        $size = trim((string) $variant->size);
        if (($color === '' || $size === '')
            && preg_match('/^\s*([^\/]+?)\s+\/\s+([^\/]+?)\s*$/u', (string) $variant->name, $parts)) {
            $color = $color !== '' ? $color : trim($parts[1]);
            $size = $size !== '' ? $size : trim($parts[2]);
        }

        return ['color' => $color !== '' ? $color : null, 'size' => $size !== '' ? $size : null];
    }

    /**
     * 'matrix' when every variant has a colour and a size and no two share a
     * cell; otherwise a flat 'list'.
     */
    private function layout(Collection $cells, ?array $rowOrder = null, ?array $colOrder = null): array
    {
        $complete = $cells->count() > 1 && $cells->every(fn ($c) => $c['color'] !== null && $c['size'] !== null);
        $unique = $cells->map(fn ($c) => mb_strtolower($c['color'].'|'.$c['size']))->unique()->count() === $cells->count();
        if (! $complete || ! $unique) {
            return ['list', [], []];
        }

        // Attribute values come in the shop's own order; sizes without one are sorted S, M, L… / 38, 40…
        $rows = $rowOrder ?? $cells->pluck('color')->unique()->values()->all();
        $cols = $colOrder ?? SizeOrder::sort($cells->pluck('size')->unique()->values()->all());

        return ['matrix', $rows, $cols];
    }

    // --------------------------------------------------------------- price check

    public function priceCheckSearch(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $q = trim($this->normalizeDigits((string) $request->query('q', '')));
        if ($q === '') {
            return response()->json(['results' => []]);
        }
        $like = '%'.addcslashes($q, '\\%_').'%';

        $variantQuery = fn () => DB::table('product_variants as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->whereNull('v.deleted_at')->whereNull('p.deleted_at')->where('p.is_active', 1)
            ->select('p.id as product_id', 'v.id as variant_id', 'p.name as product_name', 'v.name as variant_name',
                'v.code', 'p.image', 'v.price', 'p.unit_sale_id');
        $productQuery = fn () => DB::table('products as p')
            ->whereNull('p.deleted_at')->where('p.is_active', 1)
            ->select('p.id as product_id', DB::raw('NULL as variant_id'), 'p.name as product_name', DB::raw('NULL as variant_name'),
                'p.code', 'p.image', 'p.price', 'p.unit_sale_id');

        // Exact code / barcode first (a scanned barcode must never be cut off),
        // then partial name / code matches (same rules as the product picker).
        $exact = fn ($rows) => $rows->each(fn ($r) => $r->exact = true);
        $found = collect()
            ->concat($exact($this->packBarcodeHits($q)))
            ->concat($exact($variantQuery()->where(fn ($w) => $w->where('v.code', $q)->orWhere('v.gtin', $q))->limit(10)->get()))
            ->concat($exact($productQuery()->where(fn ($w) => $w->where('p.code', $q)->orWhere('p.gtin', $q))->limit(10)->get()))
            ->concat($productQuery()->where(fn ($w) => $w->where('p.name', 'like', $like)->orWhere('p.code', 'like', $like))
                ->orderBy('p.name')->limit(10)->get())
            ->concat($variantQuery()->where(fn ($w) => $w->where('v.code', 'like', $like)->orWhere('v.name', 'like', $like))
                ->orderBy('p.name')->orderBy('v.id')->limit(10)->get())
            ->unique(fn ($r) => $r->product_id.':'.($r->variant_id ?? 'p').':'.($r->pack_id ?? ''))
            ->take(10);

        // Product rows of a variant product: the parent price is 0, show its variants' range.
        $variantPrices = DB::table('product_variants')->whereNull('deleted_at')
            ->whereIn('product_id', $found->whereNull('variant_id')->pluck('product_id')->unique())
            ->groupBy('product_id')->selectRaw('product_id, MIN(price) AS low, MAX(price) AS high')
            ->get()->keyBy('product_id');

        $units = Unit::whereIn('id', $found->pluck('unit_sale_id')->filter()->unique())->get()->keyBy('id');

        return response()->json(['results' => $found->map(function ($r) use ($units, $variantPrices) {
            $factor = $this->unitFactor($r->unit_sale_id ? $units->get($r->unit_sale_id) : null);
            $range = $r->variant_id === null ? $variantPrices->get($r->product_id) : null;
            if (isset($r->pack_id)) {
                // A box / carton barcode: the pack's own fixed price.
                $name = $r->variant_name !== null ? '['.$r->variant_name.']'.$r->product_name : $r->product_name;

                return [
                    'product_id' => (int) $r->product_id,
                    'variant_id' => $r->variant_id !== null ? (int) $r->variant_id : null,
                    'name' => $name.' — '.$r->pack_name.' (×'.rtrim(rtrim(number_format((float) $r->pack_multiplier, 3, '.', ''), '0'), '.').')',
                    'code' => $r->code,
                    'image' => explode(',', (string) $r->image)[0] ?: 'no-image.png',
                    'price' => round((float) $r->price, 2),
                    'price_max' => round((float) $r->price, 2),
                    'exact' => true,
                ];
            }

            return [
                'product_id' => (int) $r->product_id,
                'variant_id' => $r->variant_id !== null ? (int) $r->variant_id : null,
                'name' => $r->variant_name !== null ? '['.$r->variant_name.']'.$r->product_name : $r->product_name,
                'code' => $r->code,
                'image' => explode(',', (string) $r->image)[0] ?: 'no-image.png',
                'price' => round((float) ($range ? $range->low : $r->price) * $factor, 2),
                'price_max' => round((float) ($range ? $range->high : $r->price) * $factor, 2),
                'exact' => (bool) ($r->exact ?? false),
            ];
        })->values()->all()]);
    }

    /** Active packs whose barcode is exactly $q (Multi-Pack Selling on). */
    private function packBarcodeHits(string $q): Collection
    {
        if (! Schema::hasColumn('product_packs', 'barcode')
            || ! (bool) (DB::table('settings')->whereNull('deleted_at')->value('enable_multi_pack_selling') ?? false)) {
            return collect();
        }

        return DB::table('product_packs as pk')
            ->join('products as p', 'p.id', '=', 'pk.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'pk.product_variant_id')
            ->whereNull('pk.deleted_at')->where('pk.is_active', 1)->where('pk.barcode', $q)
            ->whereNull('p.deleted_at')->where('p.is_active', 1)
            ->where(fn ($w) => $w->whereNull('pk.product_variant_id')->orWhereNull('v.deleted_at'))
            ->limit(5)
            ->get(['p.id as product_id', 'pk.product_variant_id as variant_id', 'p.name as product_name', 'v.name as variant_name',
                'pk.barcode as code', 'p.image', 'pk.price', 'p.unit_sale_id', 'pk.id as pack_id', 'pk.name as pack_name', 'pk.multiplier as pack_multiplier']);
    }

    public function priceCheckShow(Request $request, int $productId)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'Sales_pos', Sale::class);
        $request->validate(['variant_id' => 'nullable|integer']);

        $product = Product::with('unitSale', 'category:id,name', 'brand:id,name')->whereNull('deleted_at')->findOrFail($productId);
        $variants = $product->type === 'is_variant'
            ? ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')->orderBy('id')->get()
            : collect();
        $variant = null;
        if ($request->filled('variant_id')) {
            $variant = $variants->firstWhere('id', (int) $request->variant_id);
            abort_unless($variant, 404);
        }

        $factor = $this->unitFactor($product->unitSale);
        $prices = $this->pricesOf($product, $variant, $variants, $factor);

        // Stock in every branch the user may see; reserved pieces (online
        // orders) are subtracted unless overselling is on, as in the POS.
        $warehouses = DB::table('warehouses')->whereNull('deleted_at')
            ->whereIn('id', $this->access->warehouseIds($user))->orderBy('id')->get(['id', 'name']);
        $stockRows = DB::table('product_warehouse')->whereNull('deleted_at')
            ->where('product_id', $product->id)
            ->whereIn('warehouse_id', $warehouses->pluck('id'))
            ->when($variant, fn ($q) => $q->where('product_variant_id', $variant->id))
            ->when(! $variant && $variants->isNotEmpty(), fn ($q) => $q->whereIn('product_variant_id', $variants->pluck('id')))
            ->get(['warehouse_id', 'product_variant_id', 'qte']);
        $overselling = StockService::oversellingAllowed();
        $reservations = app(StockReservationService::class);
        $isService = $product->type === 'is_service';

        $stock = $warehouses->map(function ($w) use ($stockRows, $overselling, $reservations, $product, $factor, $isService) {
            $rows = $stockRows->where('warehouse_id', $w->id);
            $reserved = $overselling ? [] : $reservations->reservedMap([(int) $w->id], [(int) $product->id]);
            $qty = $rows->sum(function ($r) use ($reserved, $product) {
                $held = $reserved[$product->id.':'.($r->product_variant_id ?? 'p')] ?? 0.0;

                return (float) $r->qte - ($held > 0 && (float) $r->qte > 0 ? min($held, (float) $r->qte) : 0.0);
            });

            return [
                'warehouse_id' => (int) $w->id,
                'name' => $w->name,
                'qty' => $isService ? null : round($qty / $factor, 3),
                'listed' => $rows->isNotEmpty(),
            ];
        })->values();

        $image = $variant && $variant->image && $variant->image !== 'no-image.png'
            ? $variant->image
            : (explode(',', (string) $product->image)[0] ?: 'no-image.png');

        return response()->json([
            'product' => [
                'id' => (int) $product->id,
                'variant_id' => $variant?->id,
                'name' => $variant ? '['.$variant->name.']'.$product->name : $product->name,
                'code' => $variant ? $variant->code : $product->code,
                'barcode' => $variant ? ($variant->gtin ?: $variant->code) : ($product->gtin ?: $product->code),
                'image' => $image,
                'type' => $product->type,
                'unit' => $product->unitSale?->ShortName ?? '',
                'category' => $product->category?->name,
                'brand' => $product->brand?->name,
                'discount' => (float) $product->discount,
                'discount_method' => (string) $product->discount_method,
                'tax_percent' => (float) $product->TaxNet,
                'tax_method' => (string) $product->tax_method,
            ],
            'prices' => $prices,
            'variants' => $variants->map(fn ($v) => [
                'id' => (int) $v->id, 'name' => $v->name, 'code' => $v->code,
                'price' => round((float) $v->price * $factor, 2),
            ])->values()->all(),
            'stock' => $stock->all(),
            'total_stock' => $isService ? null : round($stock->sum('qty'), 3),
        ]);
    }

    /**
     * Retail, wholesale, minimum and every active tier price, per sale unit.
     * A variant product keeps its prices on the variants (the parent row is
     * saved at 0), so without a picked variant each price is the lowest over
     * its live variants, with the highest alongside when they differ.
     */
    private function pricesOf(Product $product, ?ProductVariant $variant, Collection $variants, float $factor): array
    {
        $tiers = CustomerTierPricing::ready()
            ? DB::table('customer_tiers')->whereNull('deleted_at')->where('is_active', 1)
                ->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'price_type', 'discount_pct'])
            : collect();

        $sets = ($variant ? collect([$variant]) : ($variants->isNotEmpty() ? $variants : collect([null])))
            ->map(function (?ProductVariant $v) use ($product, $factor, $tiers) {
                $retail = $v ? (float) $v->price : (float) $product->price;
                $wholesale = $v && (float) $v->wholesale > 0 ? (float) $v->wholesale : (float) ($product->wholesale_price ?? 0);
                $min = $v && (float) $v->min_price > 0 ? (float) $v->min_price : (float) ($product->min_price ?? 0);

                return [
                    'retail' => round($retail * $factor, 2),
                    'wholesale' => $wholesale > 0 ? round($wholesale * $factor, 2) : null,
                    'min_price' => $min > 0 ? round($min * $factor, 2) : null,
                    'tiers' => $tiers->mapWithKeys(fn ($t) => [
                        $t->id => $this->tiers->priceFor($t, (int) $product->id, $v?->id, $retail, $wholesale, $min, $factor),
                    ])->all(),
                ];
            })->values();

        $low = fn (Collection $values) => $values->filter(fn ($x) => $x !== null)->min();
        $high = fn (Collection $values) => $values->filter(fn ($x) => $x !== null)->max();
        $retail = $sets->pluck('retail');
        $wholesale = $sets->pluck('wholesale');

        return [
            'retail' => $low($retail),
            'retail_range' => ! $variant && $variants->isNotEmpty() ? ['min' => $low($retail), 'max' => $high($retail)] : null,
            'wholesale' => $low($wholesale),
            'wholesale_max' => $high($wholesale),
            'min_price' => $low($sets->pluck('min_price')),
            'tiers' => $tiers->map(fn ($t) => [
                'id' => (int) $t->id, 'name' => $t->name, 'price_type' => $t->price_type, 'discount_pct' => (float) $t->discount_pct,
                'price' => $low($sets->pluck('tiers.'.$t->id)),
                'price_max' => $high($sets->pluck('tiers.'.$t->id)),
            ])->values()->all(),
        ];
    }

    private function unitFactor(?Unit $unit): float
    {
        return $this->stock->toBaseUnits(1.0, $unit) ?: 1.0;
    }

    /** Arabic-Indic / Persian digits → 0-9 (an Arabic keypad types them; codes are stored in 0-9). */
    private function normalizeDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }
}
