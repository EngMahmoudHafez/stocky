<?php

namespace App\Services;

use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\StoreCoupon;
use App\Models\StoreCouponRedemption;
use App\Models\StoreSetting;
use App\Models\TaxRate;
use Illuminate\Support\Collection;

/**
 * Single source of truth for online-store checkout maths.
 *
 * Every entry point that touches money (the quote endpoint, the Stripe
 * PaymentIntent, and the final order placement) runs the numbers through
 * here so the customer can never influence prices, tax, or shipping from
 * the browser.
 */
class CheckoutService
{
    public function __construct(private FlashSaleService $flashSales, private StockReservationService $reservations)
    {
    }

    /** Thrown for any checkout validation problem; carries an HTTP status + payload. */
    public function fail(string $message, int $status = 422, array $extra = []): CheckoutException
    {
        return new CheckoutException($message, $status, $extra);
    }

    /**
     * THE storefront unit price — used for display (cards, product page,
     * variants, JSON-LD, search), checkout and the Sale written at confirm.
     *
     *   list   = variant price (or product price)
     *   net    = flash-sale price when the product is in a running flash
     *            sale (it REPLACES the product discount), else list minus
     *            the product discount ('1' = percent, '2' = fixed)
     *   final  = net + product TaxNet % when tax_method is exclusive
     *            ('1'); unchanged when inclusive ('2')
     *
     * Location tax rates (TaxRate) are NOT part of the unit price: they are
     * an order-level line added on top at checkout.
     *
     * @param  object  $product  needs id, discount, discount_method, TaxNet, tax_method
     * @return array{list: float, discount: float, net: float, tax_rate: float, tax_method: string, final: float, flash: ?array}
     */
    public function unitPrice(object $product, float $listPrice): array
    {
        $list = round(max(0, $listPrice), 2);
        $flash = $this->flashSales->ruleFor($product->id);
        $net = $flash
            ? \App\Models\FlashSale::applyDiscount($list, $flash['type'], $flash['value'])
            : $this->afterProductDiscount($product, $list);
        // Phase 4 – W2-A: a signed-in store customer linked to a client with a
        // price tier pays the tier price when it is lower (display = checkout).
        $tierNet = $this->storeTierPrice($product, $list);
        if ($tierNet !== null && $tierNet < $net - 0.0001) {
            $net = $tierNet;
            $flash = null;
        }

        return [
            'list' => $list,
            'discount' => round($list - $net, 2),
            'net' => $net,
            'tax_rate' => $this->productTaxRate($product),
            'tax_method' => $this->productTaxMethod($product),
            'final' => $this->withProductTax($product, $net),
            'flash' => $flash ? ['type' => $flash['type'], 'value' => $flash['value']] : null,
        ];
    }

    /** @var array<int, array{product: ?object, variants: \Illuminate\Support\Collection}> */
    private array $tierItems = [];

    private ?CustomerTierPricing $tierPricing = null;

    /**
     * Phase 4 – W2-A: the customer's tier price for this list price, or null
     * (guest, no linked client, or no tier — today's prices). The variant is
     * recognised by its price (the unitPrice signature carries no variant).
     */
    private function storeTierPrice(object $product, float $list): ?float
    {
        try {
            $clientId = (int) (\Illuminate\Support\Facades\Auth::guard('store')->user()?->client_id ?? 0);
        } catch (\Throwable $e) {
            return null;
        }
        if ($clientId <= 0 || ! CustomerTierPricing::ready()) {
            return null;
        }
        $this->tierPricing ??= app(CustomerTierPricing::class);
        $tier = $this->tierPricing->tierForClient($clientId);
        if (! $tier) {
            return null;
        }

        $id = (int) $product->id;
        $this->tierItems[$id] ??= [
            'product' => \Illuminate\Support\Facades\DB::table('products')->where('id', $id)->first(['wholesale_price', 'min_price']),
            'variants' => \Illuminate\Support\Facades\DB::table('product_variants')->where('product_id', $id)->whereNull('deleted_at')
                ->get(['price', 'wholesale', 'min_price']),
        ];
        $item = $this->tierItems[$id];
        $matches = $item['variants']->filter(fn ($v) => abs((float) $v->price - $list) < 0.005);
        if ($matches->isNotEmpty()) {
            // Several variants at this price: the safest (highest) wholesale and minimum.
            $wholesale = (float) $matches->max(fn ($v) => (float) $v->wholesale);
            $min = (float) $matches->max(fn ($v) => (float) $v->min_price);
            $wholesale = $wholesale > 0 ? $wholesale : (float) ($item['product']->wholesale_price ?? 0);
            $min = $min > 0 ? $min : (float) ($item['product']->min_price ?? 0);
        } else {
            $wholesale = (float) ($item['product']->wholesale_price ?? 0);
            $min = (float) ($item['product']->min_price ?? 0);
        }

        return $this->tierPricing->price($tier, $list, $wholesale, $min);
    }

    private function afterProductDiscount(object $product, float $list): float
    {
        $value = is_numeric($product->discount ?? null) ? (float) $product->discount : 0.0;
        $off = match ((string) ($product->discount_method ?? '')) {
            '1' => round($list * $value / 100, 2),
            '2' => round(min($value, $list), 2),
            default => 0.0,
        };

        return round(max(0, $list - $off), 2);
    }

    private function productTaxRate(object $product): float
    {
        return is_numeric($product->TaxNet ?? null) ? max(0, (float) $product->TaxNet) : 0.0;
    }

    private function productTaxMethod(object $product): string
    {
        return (string) ($product->tax_method ?? '1') === '2' ? '2' : '1';
    }

    private function withProductTax(object $product, float $net): float
    {
        return $this->productTaxMethod($product) === '2' ? $net : round($net * (1 + $this->productTaxRate($product) / 100), 2);
    }

    /**
     * Set display prices on storefront products with unitPrice(): each
     * product's display_price (from its cheapest variant, or its own price),
     * each loaded variant's display_price, and — during a flash sale —
     * compare_at_price (the price without the flash sale) + flash_discount.
     */
    public function applyDisplayPrices(iterable $products): void
    {
        foreach ($products as $p) {
            $variants = $p->relationLoaded('variants') ? $p->variants : collect();
            $list = $p->base_price ?? ($variants->isNotEmpty() ? $variants->min('price') : $p->price);

            $price = $this->unitPrice($p, (float) $list);
            $p->display_price = $price['final'];
            $p->list_display_price = $this->withProductTax($p, $price['list']); // before any discount
            if ($price['flash']) {
                // Strikethrough: what it costs outside the flash sale.
                $p->compare_at_price = $this->withProductTax($p, $this->afterProductDiscount($p, $price['list']));
                $p->flash_discount = $price['flash'];
            }

            foreach ($variants as $v) {
                $v->display_price = $this->unitPrice($p, (float) ($v->price ?? 0))['final'];
            }
        }
    }

    /**
     * SQL form of unitPrice() WITHOUT the flash sale, for ORDER BY / WHERE
     * on product listings only (displayed numbers always come from
     * unitPrice()). Join the first element as `pvmin` on products.id.
     *
     * @return array{0: \Illuminate\Database\Query\Builder, 1: string, 2: string, 3: string} [minVariantSub, baseExpr, afterDiscountExpr, finalExpr]
     */
    public static function priceSql(): array
    {
        $minVariantSub = \Illuminate\Support\Facades\DB::table('product_variants')
            ->whereNull('deleted_at')
            ->select('product_id', \Illuminate\Support\Facades\DB::raw('MIN(price) AS min_variant_price'))
            ->groupBy('product_id');

        $baseExpr = 'COALESCE(pvmin.min_variant_price, products.price)';
        $discValExpr = 'IFNULL(products.discount, 0)';
        $afterDiscountExpr = "GREATEST(0, CASE
                WHEN products.discount_method = '1' THEN $baseExpr - ($baseExpr * ($discValExpr/100))
                WHEN products.discount_method = '2' THEN $baseExpr - LEAST($discValExpr, $baseExpr)
                ELSE $baseExpr END)";
        $finalExpr = "ROUND(CASE
                WHEN products.tax_method = '2' THEN $afterDiscountExpr
                ELSE $afterDiscountExpr * (1 + (COALESCE(products.TaxNet, 0)/100)) END, 2)";

        return [$minVariantSub, $baseExpr, $afterDiscountExpr, $finalExpr];
    }

    /**
     * Warehouses the online store sells from (admin multi-select on the store
     * settings; empty selection = all warehouses). Stock is displayed and
     * validated as the SUM across these warehouses.
     *
     * @return int[]
     */
    public function activeWarehouseIds(): array
    {
        $ids = StoreSetting::storeWarehouseIds();

        if (! $ids) {
            throw $this->fail(__('messages.NoWarehouseConfigured'));
        }

        return $ids;
    }

    /**
     * Warehouse the confirmed order is booked under: the requested one when it
     * belongs to the active set, otherwise the active warehouse holding the
     * most stock for the cart's products.
     */
    public function selectFulfilmentWarehouseId(array $items, $requested = null): int
    {
        $warehouseIds = $this->activeWarehouseIds();

        $requested = (int) ($requested ?? 0);
        if ($requested && in_array($requested, $warehouseIds, true)) {
            return $requested;
        }

        $productIds = collect($items)->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->values();

        // Free stock per warehouse = on hand − held by pending orders.
        $free = product_warehouse::whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->selectRaw('warehouse_id, SUM(qte) as total_qty')
            ->groupBy('warehouse_id')
            ->pluck('total_qty', 'warehouse_id')
            ->map(fn ($q) => (float) $q)
            ->all();
        foreach (array_keys($free) as $wid) {
            $free[$wid] -= array_sum($this->reservations->reservedMap([(int) $wid], $productIds->all()));
        }
        arsort($free);
        $best = array_key_first($free);

        return (int) ($best ?: $warehouseIds[0]);
    }

    /**
     * Build normalized line items using SERVER-side prices, and the subtotal.
     * Also flags pre-order lines and enforces pre-order limits.
     *
     * Stock is the combined quantity across the given warehouses.
     *
     * @param  int|int[]  $warehouseIds
     * @return array{items: array<int,array>, subtotal: float, has_preorder_items: bool}
     */
    public function buildLineItems(array $items, int|array $warehouseIds): array
    {
        $warehouseIds = array_values(array_map('intval', (array) $warehouseIds));
        $ids = collect($items)->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->values();

        $products = Product::whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->where('is_active', 1)
            ->where('hide_from_online_store', 0)
            ->get(['id', 'name', 'price', 'is_variant', 'TaxNet', 'discount', 'discount_method', 'tax_method',
                   'is_preorder', 'preorder_always', 'preorder_available_date', 'preorder_limit', 'preorder_note'])
            ->keyBy('id');

        if ($products->count() !== $ids->count()) {
            $missing = $ids->diff($products->keys())->values();
            throw $this->fail(__('messages.SomeProductsNotFound'), 422, ['product_ids' => $missing]);
        }

        $variantIds = collect($items)->pluck('product_variant_id')->filter()->map(fn ($v) => (int) $v)->unique()->values();
        $variants = $variantIds->isEmpty()
            ? collect()
            : ProductVariant::whereIn('id', $variantIds)->whereNull('deleted_at')
                ->get(['id', 'product_id', 'price'])->keyBy('id');

        $stockByKey = [];
        product_warehouse::whereIn('warehouse_id', $warehouseIds)
            ->whereIn('product_id', $ids)
            ->whereNull('deleted_at')
            ->get(['product_id', 'product_variant_id', 'qte'])
            ->each(function ($r) use (&$stockByKey) {
                $key = $r->product_id.':'.($r->product_variant_id ?? 'p');
                $stockByKey[$key] = ($stockByKey[$key] ?? 0.0) + (float) $r->qte;
            });
        // Stock held by pending online orders is not available.
        foreach ($this->reservations->reservedMap($warehouseIds, $ids->all()) as $key => $held) {
            $stockByKey[$key] = ($stockByKey[$key] ?? 0.0) - $held;
        }

        $preorderQtyAccumulator = [];
        $normalized = [];
        $subtotal = 0.0;
        $hasPreorderItems = false;

        foreach ($items as $i) {
            $pid = (int) $i['product_id'];
            $pvid = ! empty($i['product_variant_id']) ? (int) $i['product_variant_id'] : null;
            $qty = max(1, (float) $i['qty']);

            $product = $products->get($pid);
            $variant = $variants->get($pvid);
            if (($pvid !== null && $variant?->product_id !== $pid) || ($product->is_variant && ! $variant)) {
                throw $this->fail(__('messages.SomeProductsNotFound'), 422, ['product_ids' => [$pid]]);
            }
            // The same unit price the storefront displays (flash sale or
            // product discount, plus product tax), computed server-side so
            // the customer can never tamper with it.
            $unit = $this->unitPrice($product, (float) ($variant?->price ?? $product->price));
            $price = $unit['final'];

            $line = round($qty * $price, 2);

            $stockKey = $pvid ? "{$pid}:{$pvid}" : "{$pid}:p";
            $currentStock = $stockByKey[$stockKey] ?? 0.0;
            $isPreorder = false;

            if ($product->is_preorder && ($product->preorder_always || $currentStock <= 0)) {
                $isPreorder = true;
                $hasPreorderItems = true;

                if ($product->preorder_limit !== null) {
                    $alreadyQueued = $preorderQtyAccumulator[$pid] ?? 0;
                    if (($alreadyQueued + $qty) > $product->preorder_limit) {
                        throw $this->fail(__('messages.PreorderLimitExceededFor', [
                            'name' => $product->name,
                            'max' => $product->preorder_limit,
                        ]));
                    }
                    $preorderQtyAccumulator[$pid] = $alreadyQueued + $qty;
                }
            }

            $normalized[] = [
                'product_id' => $pid,
                'product_variant_id' => $pvid,
                'product_name' => $product->name,
                'qty' => $qty,
                'price' => $price,             // unit price charged (tax included)
                'list_price' => $unit['list'], // before product/flash discount
                'line_total' => $line,
                'TaxNet' => $unit['tax_rate'],
                'discount' => $unit['discount'], // per unit, fixed amount
                'discount_method' => '2',
                'tax_method' => $unit['tax_method'],
                'is_preorder' => $isPreorder,
                'current_stock' => $currentStock,
            ];

            $subtotal += $line;
        }

        return [
            'items' => $normalized,
            'subtotal' => round(max(0, $subtotal), 2),
            'has_preorder_items' => $hasPreorderItems,
        ];
    }

    /**
     * Active shipping methods available for the given country.
     *
     * @return Collection<int,ShippingMethod>
     */
    public function availableShippingMethods(?string $country): Collection
    {
        return ShippingMethod::with('regions')
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get()
            ->filter(fn (ShippingMethod $m) => $m->availableForCountry($country))
            ->values();
    }

    /**
     * Resolve the chosen shipping method + cost.
     * When no shipping methods are configured at all, shipping is free/optional.
     *
     * @return array{method: ?ShippingMethod, cost: float}
     */
    public function resolveShipping($shippingMethodId, ?string $country): array
    {
        $available = $this->availableShippingMethods($country);

        // Nothing configured for this store → no shipping charge, no selection needed.
        if (ShippingMethod::where('active', true)->count() === 0) {
            return ['method' => null, 'cost' => 0.0];
        }

        if ($available->isEmpty()) {
            throw $this->fail(__('messages.NoShippingForRegion'));
        }

        if (! $shippingMethodId) {
            throw $this->fail(__('messages.ShippingMethodRequired'));
        }

        $method = $available->firstWhere('id', (int) $shippingMethodId);
        if (! $method) {
            throw $this->fail(__('messages.ShippingMethodUnavailable'));
        }

        return ['method' => $method, 'cost' => round((float) $method->price, 2)];
    }

    /**
     * Location-based tax for a taxable base amount.
     *
     * @return array{rate: float, amount: float, tax_rate_id: ?int}
     */
    public function resolveTax(float $taxableBase, ?string $country, ?string $state = null): array
    {
        $rate = TaxRate::resolveForLocation($country, $state);
        if (! $rate) {
            return ['rate' => 0.0, 'amount' => 0.0, 'tax_rate_id' => null];
        }

        $pct = (float) $rate->rate;
        $amount = round(max(0, $taxableBase) * $pct / 100, 2);

        return ['rate' => $pct, 'amount' => $amount, 'tax_rate_id' => $rate->id];
    }

    /**
     * Validate a coupon code against a subtotal + customer, returning the coupon
     * and the discount it yields. Throws CheckoutException when the code is
     * present but not usable. Returns nulls when no code is given.
     *
     * @return array{coupon: ?StoreCoupon, discount: float}
     */
    public function resolveCoupon(?string $code, float $subtotal, $clientId = null): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return ['coupon' => null, 'discount' => 0.0];
        }

        $coupon = StoreCoupon::whereRaw('LOWER(code) = ?', [mb_strtolower($code)])->first();

        if (! $coupon || ! $coupon->enabled) {
            throw $this->fail(__('messages.CouponInvalid'));
        }

        $now = now();
        if (($coupon->starts_at && $coupon->starts_at->gt($now)) ||
            ($coupon->ends_at && $coupon->ends_at->lt($now))) {
            throw $this->fail(__('messages.CouponExpired'));
        }

        if ($coupon->min_order_amount !== null && $subtotal < (float) $coupon->min_order_amount) {
            throw $this->fail(__('messages.CouponMinOrder', [
                'amount' => number_format((float) $coupon->min_order_amount, 2),
            ]));
        }

        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            throw $this->fail(__('messages.CouponUsedUp'));
        }

        if ($coupon->per_customer_limit !== null && $clientId) {
            $mine = StoreCouponRedemption::where('coupon_id', $coupon->id)
                ->where('client_id', $clientId)->count();
            if ($mine >= $coupon->per_customer_limit) {
                throw $this->fail(__('messages.CouponPerCustomerLimit'));
            }
        }

        $discount = $coupon->discountFor($subtotal);
        if ($discount <= 0) {
            throw $this->fail(__('messages.CouponInvalid'));
        }

        return ['coupon' => $coupon, 'discount' => $discount];
    }

    /**
     * Full server-side breakdown for a cart + customer location + shipping choice
     * + optional coupon. Discount applies to the subtotal; tax is charged on the
     * discounted amount.
     *
     * @return array full breakdown
     */
    public function calculate(array $items, int|array $warehouseIds, ?string $country, ?string $state, $shippingMethodId, ?string $couponCode = null, $clientId = null): array
    {
        $lines = $this->buildLineItems($items, $warehouseIds);
        $subtotal = $lines['subtotal'];

        $couponResult = $this->resolveCoupon($couponCode, $subtotal, $clientId);
        $discount = $couponResult['discount'];
        $netSubtotal = round(max(0, $subtotal - $discount), 2);

        $shipping = $this->resolveShipping($shippingMethodId, $country);
        $tax = $this->resolveTax($netSubtotal, $country, $state);

        $total = round($netSubtotal + $tax['amount'] + $shipping['cost'], 2);

        return [
            'items' => $lines['items'],
            'has_preorder_items' => $lines['has_preorder_items'],
            'subtotal' => $subtotal,
            'discount' => $discount,
            'coupon' => $couponResult['coupon'],
            'tax' => $tax['amount'],
            'tax_rate' => $tax['rate'],
            'shipping_cost' => $shipping['cost'],
            'shipping_method' => $shipping['method'],
            'total' => $total,
        ];
    }
}
