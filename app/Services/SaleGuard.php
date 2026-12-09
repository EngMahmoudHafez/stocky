<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Client;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Server-side rules for a sale document (POS sale, sale form, sale edit).
 *
 * The browser used to send the line subtotals, the grand total, the points
 * discount and the prices, and the server saved them as given; the
 * permissions that limit price/discount edits only hid buttons. This class
 * recomputes the totals with the same formulas as the frontend
 * (resources/src/lib/lineCalc.js recomputeLine + computeTotals, plus the POS
 * promotion step) and enforces min price, the edit permissions, branch
 * access, the points balance and the customer's credit limit.
 */
final class SaleGuard
{
    /** Client total may differ from the server's by at most this (JS vs PHP rounding). */
    public const TOLERANCE = 0.01;

    /** Phase 4 – W2-A: the customer whose price tier applies to the lines checked next. */
    private ?int $tierClientId = null;

    /** The branch whose level applies when the customer has none. */
    private ?int $tierWarehouseId = null;

    private ?CustomerTierPricing $tierPricing = null;

    public function __construct(private SaleStock $saleStock, private CashRegisterAccess $access) {}

    /**
     * Phase 4 – W2-A: price lines for this customer — a customer with a price
     * tier may be sold at the tier price (accepted like a catalogue price and
     * not counted as the cashier's discount). Null = no tier (today's rules).
     */
    public function forClient(?int $clientId, ?int $warehouseId = null): static
    {
        $this->tierClientId = $clientId ?: null;
        $this->tierWarehouseId = $warehouseId ?: null;

        return $this;
    }

    /** The tier price of the line for the current customer, or null when they have no tier. */
    public function tierPrice(array $line, Product $product, ?ProductVariant $variant): ?float
    {
        $this->tierPricing ??= app(CustomerTierPricing::class);
        $tier = $this->tierPricing->effectiveTier($this->tierClientId, $this->tierWarehouseId);
        if (! $tier) {
            return null;
        }
        $factor = app(StockService::class)->toBaseUnits(1.0, $this->saleStock->unitFor($line));
        $retail = $variant ? (float) $variant->price : (float) $product->price;
        $wholesale = $variant && (float) $variant->wholesale > 0 ? (float) $variant->wholesale : (float) ($product->wholesale_price ?? 0);
        $min = $variant && (float) $variant->min_price > 0 ? (float) $variant->min_price : (float) ($product->min_price ?? 0);

        return $this->tierPricing->priceFor($tier, (int) $product->id, $variant?->id, $retail, $wholesale, $min, $factor);
    }

    // ------------------------------------------------------------------ totals

    /** lineCalc.recomputeLine: DiscountNet, Net_price, taxe and subtotal of one line. */
    public static function line(array $line): array
    {
        $price = (float) ($line['Unit_price'] ?? 0);
        $discount = (float) ($line['discount'] ?? 0);
        $taxPercent = (float) ($line['tax_percent'] ?? 0);
        $qty = (float) ($line['quantity'] ?? 0);

        $discountNet = (string) ($line['discount_Method'] ?? '') === '2' ? $discount : round($price * $discount / 100, 6);
        $base = $price - $discountNet;
        if ((string) ($line['tax_method'] ?? '') === '1') {
            $net = $base;
            $taxe = round($taxPercent * $base / 100, 6);
        } else {
            $taxe = round($base * ($taxPercent / 100), 6);
            $net = $price - $taxe - $discountNet;
        }

        return ['DiscountNet' => $discountNet, 'Net_price' => $net, 'taxe' => $taxe, 'subtotal' => round($qty * $net + $taxe * $qty, 2)];
    }

    /**
     * lineCalc.computeTotals (+ the POS promotion discount, capped to what is
     * left after the manual and points discounts).
     *
     * @param  array{discount?:mixed, discount_Method?:mixed, tax_rate?:mixed, shipping?:mixed, discount_from_points?:mixed, promotion_discount?:mixed}  $order
     */
    public static function totals(array $lines, array $order, int $decimals = 2): array
    {
        $total = 0.0;
        $computed = [];
        foreach ($lines as $key => $line) {
            $computed[$key] = self::line($line);
            $total = round($total + $computed[$key]['subtotal'], 2);
        }

        $discountValue = (float) ($order['discount'] ?? 0);
        $points = (float) ($order['discount_from_points'] ?? 0);
        if ((string) ($order['discount_Method'] ?? '2') === '1') {
            $manual = round($total * ($discountValue / 100), $decimals);
        } else {
            $manual = round(min($discountValue, $total), $decimals);
        }
        $pointsAmount = round(min($points, max($total - $manual, 0)), $decimals);
        $discountAmount = $manual + $pointsAmount;
        $promotion = min((float) ($order['promotion_discount'] ?? 0), max($total - $discountAmount, 0));

        $afterDiscount = round($total - $discountAmount - $promotion, $decimals);
        $taxNet = round($afterDiscount * (float) ($order['tax_rate'] ?? 0) / 100, 6);
        $grandTotal = round($afterDiscount + $taxNet + (float) ($order['shipping'] ?? 0), $decimals);

        return [
            'lines' => $computed, 'total' => $total, 'discountAmount' => $discountAmount,
            'pointsAmount' => $pointsAmount, 'promotion' => round($promotion, 2),
            'TaxNet' => $taxNet, 'GrandTotal' => $grandTotal,
        ];
    }

    /** 422 when the total the cashier saw is not the one the server computes. */
    public function assertGrandTotal(mixed $clientTotal, float $serverTotal): void
    {
        if (! is_numeric($clientTotal) || abs((float) $clientTotal - $serverTotal) > self::TOLERANCE + 1e-9) {
            $this->fail('GrandTotal',
                'إجمالي الفاتورة غير مطابق للحساب على الخادم (المحسوب '.$this->fmt($serverTotal).'). حدّث الصفحة وأعد المحاولة.',
                'The invoice total does not match the server calculation ('.$this->fmt($serverTotal).'). Refresh and try again.');
        }
    }

    /** Promotion-engine context built from the server's own line subtotals. */
    public static function promotionContext(array $lines, array $computed): array
    {
        $productIds = [];
        $productSubtotals = [];
        $items = 0.0;
        $subtotal = 0.0;
        foreach ($lines as $key => $line) {
            $productIds[] = (int) $line['product_id'];
            $items += (float) $line['quantity'];
            $subtotal += $computed[$key]['subtotal'];
            $productSubtotals[] = ['product_id' => (int) $line['product_id'], 'subtotal' => $computed[$key]['subtotal']];
        }

        return ['subtotal' => round($subtotal, 2), 'item_count' => (int) round($items), 'product_ids' => $productIds, 'product_subtotals' => $productSubtotals];
    }

    // ------------------------------------------------------------- permissions

    public function can(User $user, string $permission): bool
    {
        $row = Permission::where('name', $permission)->first();

        return $row !== null && $user->hasRole($row->roles);
    }

    /** 403 unless the user works in that warehouse (all warehouses, or assigned). */
    public function assertWarehouse(User $user, int $warehouseId): void
    {
        if (! $this->access->warehouseIds($user)->contains($warehouseId)) {
            abort(403, $this->text('غير مسموح لك بالبيع من هذا الفرع/المخزن.', 'You are not allowed to sell from this warehouse.'));
        }
    }

    /**
     * Prices: never below the product/variant minimum price; and without
     * `edit_product_sale` only the catalogue retail/wholesale/pack price (or the
     * price already on the document being edited), with the product's own
     * discount and tax.
     *
     * @param  array<int, array>  $existing  previous lines of the sale being edited
     */
    public function assertLinePrices(User $user, array $lines, array $existing = []): void
    {
        $canEdit = $this->can($user, 'edit_product_sale');
        foreach ($lines as $line) {
            $product = Product::find((int) $line['product_id']);
            if (! $product) {
                $this->fail('details', 'صنف غير موجود في الفاتورة.', 'A product on the invoice does not exist.');
            }
            $variantId = SaleStock::variantId($line['product_variant_id'] ?? null);
            $variant = $variantId ? ProductVariant::where('product_id', $product->id)->find($variantId) : null;
            $name = $variant ? "{$product->name} ({$variant->name})" : (string) $product->name;
            $computed = self::line($line);
            // Minimum price per line unit (box of 12 → 12 × min). A pack keeps the
            // raw minimum, like the POS: pack prices are bundle prices set in the
            // catalogue, not "pieces sold below their minimum".
            $perUnit = app(StockService::class)->toBaseUnits(1.0, $this->saleStock->unitFor($line));

            $min = $variant && (float) $variant->min_price > 0 ? (float) $variant->min_price : (float) ($product->min_price ?? 0);
            if ($min > 0 && $computed['Net_price'] < $min * $perUnit - self::TOLERANCE) {
                $this->fail('details',
                    "سعر {$name} أقل من الحد الأدنى المسموح ({$this->fmt($min * $perUnit)}).",
                    "The price of {$name} is below its minimum price ({$this->fmt($min * $perUnit)}).");
            }

            if ($canEdit || $this->matchesExisting($line, $existing)) {
                continue;
            }

            $prices = $this->cataloguePrices($line, $product, $variant);
            $priceOk = collect($prices)->contains(fn ($p) => abs($p - (float) $line['Unit_price']) <= self::TOLERANCE)
                || ($min > 0 && abs($computed['Net_price'] - $min * $perUnit) <= self::TOLERANCE);
            $lineDiscount = (float) ($line['discount'] ?? 0);
            $discountOk = $lineDiscount <= 0 || (abs($lineDiscount - (float) $product->discount) <= 0.001
                && (string) ($line['discount_Method'] ?? '2') === (string) ($product->discount_method ?? '2'));
            $taxOk = (float) ($line['tax_percent'] ?? 0) >= (float) $product->TaxNet - 0.001
                && ((float) $product->TaxNet <= 0 || (string) ($line['tax_method'] ?? '1') === (string) $product->tax_method);

            if (! $priceOk || ! $discountOk || ! $taxOk) {
                $this->fail('details',
                    "ليس لديك صلاحية تعديل سعر أو خصم أو ضريبة الصنف {$name}.",
                    "You are not allowed to change the price, discount or tax of {$name}.");
            }
        }
    }

    /**
     * Order discount / tax / shipping need `edit_tax_discount_shipping_sale`,
     * unless they are the defaults (0, the default order tax) or unchanged on
     * an edited sale.
     */
    public function assertOrderAdjustments(User $user, array $order, ?Sale $existing = null): void
    {
        if ($this->can($user, 'edit_tax_discount_shipping_sale')) {
            return;
        }
        $defaultTax = (float) (DB::table('settings')->whereNull('deleted_at')->value('default_tax') ?? 0);
        $same = fn (string $field, float $value) => $existing !== null && abs((float) $existing->{$field} - $value) < 0.001;

        $discount = (float) ($order['discount'] ?? 0);
        $taxRate = (float) ($order['tax_rate'] ?? 0);
        $shipping = (float) ($order['shipping'] ?? 0);
        $ok = ($discount == 0.0 || $same('discount', $discount))
            && ($taxRate == 0.0 || abs($taxRate - $defaultTax) < 0.001 || $same('tax_rate', $taxRate))
            && ($shipping == 0.0 || $same('shipping', $shipping));

        if (! $ok) {
            $this->fail('discount',
                'ليس لديك صلاحية تعديل خصم أو ضريبة أو شحن الفاتورة.',
                'You are not allowed to change the invoice discount, tax or shipping.');
        }
    }

    // ------------------------------------------------------ customer (locked)

    /** Locks the customer row for the rest of the transaction (points, credit). */
    public function lockClient(int $clientId): ?Client
    {
        return Client::whereKey($clientId)->lockForUpdate()->first();
    }

    /**
     * Points used as a discount: the customer must be loyalty-eligible and
     * hold the points (plus any points this same sale already used, on edit),
     * and the discount cannot exceed points × point_to_amount_rate.
     *
     * @return array{used: float, discount: float}
     */
    public function pointsDiscount(?Client $client, mixed $usedPoints, mixed $discountFromPoints, float $alreadyUsedBySale = 0.0): array
    {
        $used = max(0.0, (float) $usedPoints);
        $discount = max(0.0, (float) $discountFromPoints);
        if ($used <= 0 && $discount <= 0) {
            return ['used' => 0.0, 'discount' => 0.0];
        }

        $eligible = $client && (bool) $client->is_royalty_eligible;
        $available = $client ? (float) $client->points + $alreadyUsedBySale : 0.0;
        if (! $eligible || $used <= 0 || $used > $available + 1e-6) {
            $this->fail('used_points',
                'رصيد نقاط العميل لا يكفي لهذا الخصم (المتاح '.$this->fmt(max($available, 0)).').',
                'The customer does not have enough points for this discount (available '.$this->fmt(max($available, 0)).').');
        }

        $rate = (float) (DB::table('settings')->whereNull('deleted_at')->value('point_to_amount_rate') ?? 0);
        if ($discount > round($used * $rate, 3) + self::TOLERANCE) {
            $this->fail('discount_from_points',
                'قيمة خصم النقاط أكبر من قيمة النقاط المستخدمة.',
                'The points discount is larger than the value of the points used.');
        }

        return ['used' => $used, 'discount' => $discount];
    }

    /**
     * Customer balance: opening balance + unpaid completed sales − unpaid
     * returns (same formula as the customer page).
     */
    public function clientBalance(int $clientId, ?int $excludeSaleId = null): float
    {
        $sales = DB::table('sales')->whereNull('deleted_at')->where('statut', 'completed')->where('client_id', $clientId)
            ->when($excludeSaleId, fn ($q) => $q->where('id', '!=', $excludeSaleId));
        $returns = DB::table('sale_returns')->whereNull('deleted_at')->where('client_id', $clientId);
        $opening = (float) (DB::table('clients')->where('id', $clientId)->value('opening_balance') ?? 0);

        return $opening + ((float) (clone $sales)->sum('GrandTotal') - (float) (clone $sales)->sum('paid_amount'))
            - ((float) (clone $returns)->sum('GrandTotal') - (float) (clone $returns)->sum('paid_amount'));
    }

    /** 422 when previous balance + this sale's unpaid part exceeds clients.credit_limit (> 0). */
    public function assertCreditLimit(?Client $client, float $unpaid, ?int $excludeSaleId = null): void
    {
        $limit = $client ? (float) ($client->credit_limit ?? 0) : 0.0;
        if ($limit <= 0 || $unpaid <= 0.000001) {
            return;
        }
        $balance = $this->clientBalance((int) $client->id, $excludeSaleId);
        if ($balance + $unpaid > $limit + self::TOLERANCE) {
            $this->fail('credit_limit',
                'تجاوز حد الائتمان للعميل: الرصيد الحالي '.$this->fmt($balance).' + الآجل '.$this->fmt($unpaid).' أكبر من الحد '.$this->fmt($limit).'.',
                'Credit limit exceeded: balance '.$this->fmt($balance).' + unpaid '.$this->fmt($unpaid).' is over the limit of '.$this->fmt($limit).'.');
        }
    }

    /**
     * Phase 4 – W2-A: lines sold at a price that is none of the catalogue
     * prices (retail, wholesale, pack, minimum) — a manual price override,
     * for the audit log. Lines unchanged from the edited document are skipped.
     *
     * @return array<int, array{product_id:int, variant_id:?int, name:string, price:float, catalogue:float}>
     */
    public function priceOverrides(array $lines, array $existing = []): array
    {
        $out = [];
        foreach ($lines as $line) {
            $product = Product::find((int) ($line['product_id'] ?? 0));
            if (! $product || $this->matchesExisting($line, $existing)) {
                continue;
            }
            $variantId = SaleStock::variantId($line['product_variant_id'] ?? null);
            $variant = $variantId ? ProductVariant::where('product_id', $product->id)->find($variantId) : null;
            $prices = $this->cataloguePrices($line, $product, $variant);
            $price = (float) ($line['Unit_price'] ?? 0);
            if (! collect($prices)->contains(fn ($p) => abs($p - $price) <= self::TOLERANCE)) {
                $out[] = [
                    'product_id' => (int) $product->id, 'variant_id' => $variantId,
                    'name' => $variant ? "{$product->name} ({$variant->name})" : (string) $product->name,
                    'price' => $price, 'catalogue' => (float) $prices[0],
                ];
            }
        }

        return $out;
    }

    /**
     * Phase 4 – W2-A: the discount the cashier is giving, in %, for the role
     * limits — `line` = the largest line discount, `invoice` = the order
     * discount as % of the lines total. Points and promotions are not the
     * cashier's discount and are left out; on an edited sale, unchanged lines
     * and an unchanged order discount count as 0.
     *
     * @param  array<int, array>  $existing  previous lines of the sale being edited
     * @return array{line: float, invoice: float}
     */
    public function discountPercents(array $lines, array $order, array $existing = [], ?Sale $existingSale = null): array
    {
        $line = 0.0;
        $total = 0.0;
        foreach ($lines as $row) {
            $total += self::line($row)['subtotal'];
            if (! $this->matchesExisting($row, $existing)) {
                $line = max($line, $this->lineDiscountPct($row));
            }
        }

        $value = max(0.0, (float) ($order['discount'] ?? 0));
        $method = (string) ($order['discount_Method'] ?? '2');
        $unchanged = $existingSale !== null && abs((float) $existingSale->discount - $value) < 0.001
            && (string) ($existingSale->discount_Method ?? '2') === $method;
        $invoice = 0.0;
        if ($value > 0 && ! $unchanged) {
            $invoice = $method === '1' ? $value : ($total > 0 ? $value / $total * 100 : 100.0);
        }

        return ['line' => round($line, 2), 'invoice' => round(min($invoice, 100.0), 2)];
    }

    /**
     * Discount on one line in %: the cut below the line's price baseline plus
     * the line discount. The product's own catalogue discount (set on the
     * product, applied automatically) is not the cashier's.
     */
    public function lineDiscountPct(array $line): float
    {
        $product = Product::find((int) ($line['product_id'] ?? 0));
        if (! $product) {
            return 0.0;
        }
        $variantId = SaleStock::variantId($line['product_variant_id'] ?? null);
        $variant = $variantId ? ProductVariant::where('product_id', $product->id)->find($variantId) : null;
        $baseline = $this->priceBaseline($line, $product, $variant);
        if ($baseline <= 0) {
            return 0.0;
        }
        $cut = max(0.0, $baseline - (float) ($line['Unit_price'] ?? 0));
        $discountNet = self::line($line)['DiscountNet'];
        $catalogueDiscount = (float) $product->discount > 0
            && abs((float) ($line['discount'] ?? 0) - (float) $product->discount) <= 0.001
            && (string) ($line['discount_Method'] ?? '2') === (string) ($product->discount_method ?? '2');
        if ($catalogueDiscount) {
            $discountNet = 0.0;
        }

        return max(0.0, ($cut + $discountNet) / $baseline * 100);
    }

    /**
     * The lowest price the line may carry without it being a discount: the
     * cheapest catalogue price (retail / wholesale for the line's unit, or the
     * selected pack). Feature "customer tiers" adds the tier price here.
     */
    public function priceBaseline(array $line, Product $product, ?ProductVariant $variant): float
    {
        [$retailUnit, $wholesaleUnit] = array_slice($this->cataloguePrices($line, $product, $variant), 0, 2);
        $candidates = array_filter([$retailUnit, $wholesaleUnit, $this->tierPrice($line, $product, $variant)], fn ($p) => $p !== null && $p > 0);
        if (! empty($line['product_pack_id'])) {
            $pack = ProductPack::where('product_id', $product->id)->find((int) $line['product_pack_id']);
            if ($pack && (float) $pack->price > 0) {
                $candidates[] = (float) $pack->price;
            }
        }

        if (! $candidates) {
            return 0.0;
        }
        // Sold at one of the legitimate prices (retail, wholesale, tier, pack):
        // that is the baseline, so 5 % off retail reads 5 %, not 5 % of retail
        // measured against the lower wholesale price. A manual price below all
        // of them is measured from the cheapest.
        $price = (float) ($line['Unit_price'] ?? 0);
        foreach ($candidates as $candidate) {
            if (abs($candidate - $price) <= self::TOLERANCE) {
                return (float) $candidate;
            }
        }

        return (float) min($candidates);
    }

    // ----------------------------------------------------------------- helpers

    /** Retail, wholesale and selected-pack prices for the line's unit. */
    private function cataloguePrices(array $line, Product $product, ?ProductVariant $variant): array
    {
        $retail = $variant ? (float) $variant->price : (float) $product->price;
        $wholesale = $variant && (float) $variant->wholesale > 0 ? (float) $variant->wholesale
            : ((float) ($product->wholesale_price ?? 0) > 0 ? (float) $product->wholesale_price : $retail);
        $factor = app(StockService::class)->toBaseUnits(1.0, $this->saleStock->unitFor($line));
        $prices = [$retail * $factor, $wholesale * $factor, $retail, $wholesale];
        $tierPrice = $this->tierPrice($line, $product, $variant);
        if ($tierPrice !== null) {
            $prices[] = $tierPrice;
        }

        if (! empty($line['product_pack_id'])) {
            $pack = ProductPack::where('product_id', $product->id)->find((int) $line['product_pack_id']);
            if ($pack) {
                $prices[] = (float) $pack->price;
            }
        }

        return $prices;
    }

    private function matchesExisting(array $line, array $existing): bool
    {
        foreach ($existing as $old) {
            if ((int) $old['product_id'] === (int) $line['product_id']
                && SaleStock::variantId($old['product_variant_id'] ?? null) === SaleStock::variantId($line['product_variant_id'] ?? null)
                && abs((float) $old['price'] - (float) $line['Unit_price']) <= self::TOLERANCE
                && abs((float) $old['discount'] - (float) ($line['discount'] ?? 0)) <= 0.001
                && abs((float) $old['TaxNet'] - (float) ($line['tax_percent'] ?? 0)) <= 0.001) {
                return true;
            }
        }

        return false;
    }

    private function fail(string $field, string $arabic, string $english): never
    {
        throw ValidationException::withMessages([$field => $this->text($arabic, $english)]);
    }

    private function text(string $arabic, string $english): string
    {
        return app()->getLocale() === 'en' ? $english : $arabic;
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
