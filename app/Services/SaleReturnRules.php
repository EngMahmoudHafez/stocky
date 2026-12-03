<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Server-side quantity and amount of a sale return.
 *
 * - Returnable quantity = sold − already returned (other, non-deleted returns
 *   of the same sale), per product/variant of the sale, in base units.
 * - A returned piece is worth what it was sold for: the sale line amount per
 *   base unit (after its line discount/tax), and the sale's order discount,
 *   points discount, promotion discount and order tax are prorated by the
 *   share of the sale's lines being returned (shipping is not refunded).
 * - Loyalty points earned on the returned pieces are taken back.
 * The browser's line subtotals and GrandTotal are ignored.
 */
final class SaleReturnRules
{
    public function __construct(private SaleStock $saleStock) {}

    /**
     * @param  array<int, array>  $lines  return lines (quantity in the line's unit)
     * @param  array{discount?:mixed, tax_rate?:mixed, shipping?:mixed}  $order  the return's own adjustments
     * @return array{lines: array<int, float>, GrandTotal: float, TaxNet: float, points: float}
     */
    public function compute(?Sale $sale, array $lines, array $order, ?int $excludeReturnId = null): array
    {
        if (! $sale) {
            // Return not linked to a sale: plain line maths, nothing to prorate.
            $calc = SaleGuard::totals($lines, ['discount' => $order['discount'] ?? 0, 'tax_rate' => $order['tax_rate'] ?? 0, 'shipping' => $order['shipping'] ?? 0]);

            return ['lines' => array_map(fn ($l) => $l['subtotal'], $calc['lines']), 'GrandTotal' => $calc['GrandTotal'], 'TaxNet' => $calc['TaxNet'], 'points' => 0.0];
        }

        // What the sale sold, per product/variant.
        $sold = [];
        $saleLinesTotal = 0.0;
        foreach (SaleDetail::where('sale_id', $sale->id)->get() as $detail) {
            $key = $this->key($detail);
            $base = $this->saleStock->baseQuantity($detail);
            $sold[$key] ??= ['base' => 0.0, 'amount' => 0.0, 'points' => 0.0];
            $sold[$key]['base'] += $base;
            $sold[$key]['amount'] += (float) $detail->total;
            $sold[$key]['points'] += (float) $detail->quantity * (float) (Product::whereKey($detail->product_id)->value('points') ?? 0);
            $saleLinesTotal += (float) $detail->total;
        }

        // Already returned by the sale's other returns.
        $returned = [];
        $otherReturns = DB::table('sale_returns')->where('sale_id', $sale->id)->whereNull('deleted_at')
            ->when($excludeReturnId, fn ($q) => $q->where('id', '!=', $excludeReturnId));
        $returnedRows = DB::table('sale_return_details')->whereIn('sale_return_id', (clone $otherReturns)->select('id'))
            ->get(['product_id', 'product_variant_id', 'quantity', 'sale_unit_id', 'pack_multiplier']);
        foreach ($returnedRows as $row) {
            $row = (array) $row;
            $returned[$this->key($row)] = ($returned[$this->key($row)] ?? 0.0) + $this->saleStock->baseQuantity($row);
        }

        $wanted = [];
        $amounts = [];
        $returnLinesTotal = 0.0;
        $points = 0.0;
        foreach ($lines as $i => $line) {
            $key = $this->key($line);
            $base = $this->saleStock->baseQuantity($line);
            if ($base <= 0) {
                $amounts[$i] = 0.0;

                continue;
            }
            if (! isset($sold[$key]) || $sold[$key]['base'] <= 0) {
                $this->fail('details', 'صنف غير موجود في فاتورة البيع الأصلية.', 'An item is not on the original sale.');
            }
            $wanted[$key] = ($wanted[$key] ?? 0.0) + $base;
            $amounts[$i] = round($base * $sold[$key]['amount'] / $sold[$key]['base'], 2);
            $returnLinesTotal += $amounts[$i];
            $points += $base * $sold[$key]['points'] / $sold[$key]['base'];
        }

        foreach ($wanted as $key => $base) {
            $left = $sold[$key]['base'] - ($returned[$key] ?? 0.0);
            if ($base > $left + 1e-6) {
                $fmt = fn ($n) => rtrim(rtrim(number_format(max($n, 0), 3, '.', ''), '0'), '.');
                $this->fail('quantity',
                    "كمية المرتجع أكبر من المتبقي في الفاتورة (المتبقي {$fmt($left)}).",
                    "The return quantity is more than what is left on the sale ({$fmt($left)} left).");
            }
        }

        // Prorate the sale's order-level discounts and tax (GrandTotal − shipping).
        $share = $saleLinesTotal > 0 ? $returnLinesTotal / $saleLinesTotal : 0.0;
        $base = round($share * ((float) $sale->GrandTotal - (float) $sale->shipping), 2);

        // The return's own adjustments (restocking fee as discount, extra charge…).
        $afterDiscount = round($base - (float) ($order['discount'] ?? 0), 2);
        $taxNet = round($afterDiscount * (float) ($order['tax_rate'] ?? 0) / 100, 6);
        $grandTotal = round($afterDiscount + $taxNet + (float) ($order['shipping'] ?? 0), 2);

        // Points earned on the returned pieces, never more than the sale earned
        // minus what its other returns already took back.
        $earned = (float) $sale->earned_points;
        $alreadyReversed = (float) (clone $otherReturns)->sum('points_reversed');
        $points = round(min($points, max($earned - $alreadyReversed, 0)), 2);

        return ['lines' => $amounts, 'GrandTotal' => max($grandTotal, 0), 'TaxNet' => $taxNet, 'points' => $points];
    }

    /** Remaining returnable quantity (line units) for each line of a sale. */
    public function remainingByDetail(Sale $sale, ?int $excludeReturnId = null): array
    {
        $returned = [];
        $rows = DB::table('sale_return_details')->whereIn('sale_return_id', DB::table('sale_returns')->where('sale_id', $sale->id)
            ->whereNull('deleted_at')->when($excludeReturnId, fn ($q) => $q->where('id', '!=', $excludeReturnId))->select('id'))
            ->get(['product_id', 'product_variant_id', 'quantity', 'sale_unit_id', 'pack_multiplier']);
        foreach ($rows as $row) {
            $row = (array) $row;
            $returned[$this->key($row)] = ($returned[$this->key($row)] ?? 0.0) + $this->saleStock->baseQuantity($row);
        }

        $remaining = [];
        foreach (SaleDetail::where('sale_id', $sale->id)->orderBy('id')->get() as $detail) {
            $key = $this->key($detail);
            $perUnit = $this->saleStock->basePerLineUnit($detail) ?: 1.0;
            $soldBase = $this->saleStock->baseQuantity($detail);
            $take = min($soldBase, $returned[$key] ?? 0.0);
            $returned[$key] = ($returned[$key] ?? 0.0) - $take;
            $remaining[$detail->id] = round(($soldBase - $take) / $perUnit, 4);
        }

        return $remaining;
    }

    private function key(array|\ArrayAccess $line): string
    {
        return (int) $line['product_id'].':'.(SaleStock::variantId($line['product_variant_id'] ?? null) ?? 0);
    }

    private function fail(string $field, string $arabic, string $english): never
    {
        throw ValidationException::withMessages([$field => app()->getLocale() === 'en' ? $english : $arabic]);
    }
}
