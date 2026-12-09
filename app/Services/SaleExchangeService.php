<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Controllers\PaymentSaleReturnsController;
use App\Http\Controllers\PaymentSalesController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SalesReturnController;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PromotionUsage;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\SaleExchange;
use App\Models\SaleReturn;
use App\Models\SaleReturnDetails;
use App\Models\User;
use App\utils\helpers;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * POS exchange (استبدال): the customer brings back pieces of an earlier sale
 * and takes other pieces. ONE transaction creates
 *
 * - a sale return of the chosen original lines (SaleReturnRules: remaining
 *   quantity, distributed discounts), stock back into the POS branch's
 *   warehouse, loyalty points of the returned pieces taken back;
 * - a new POS sale for the new cart (SaleGuard: prices, permissions,
 *   totals, branch, points, credit limit; stock out respecting online
 *   reservations);
 *
 * and settles them against each other: min(return, sale) is marked paid on
 * both documents without moving money; only the difference moves —
 * customer pays it through normal payment lines, or the shop refunds it
 * from the open drawer (payment_returns_add), or it stays as customer
 * credit (exchange_credit). A sale_exchanges row links everything.
 *
 * Branch rule: the exchange happens in the POS warehouse; returned stock
 * goes back THERE even when the original sale was made in another branch,
 * which is allowed only when the user works in both.
 *
 * Idempotent by request_uuid (unique index).
 */
final class SaleExchangeService
{
    private const EPS = 0.005;

    public function __construct(
        private SaleGuard $guard,
        private SaleReturnRules $rules,
        private SaleStock $stock,
        private CashRegisterService $cash,
        private CashRegisterAccess $access,
    ) {}

    public function existing(?string $uuid): ?SaleExchange
    {
        return $uuid ? SaleExchange::where('request_uuid', $uuid)->first() : null;
    }

    /** Server value of the chosen returned lines (no writes). */
    public function preview(User $user, int $saleId, int $warehouseId, array $returned): array
    {
        $sale = $this->originalSale($user, $saleId, $warehouseId, false);
        [$lines, $details] = $this->returnLines($sale, $returned);
        $calc = $this->rules->compute($sale, $lines, []);

        $out = [];
        foreach ($lines as $i => $line) {
            $out[] = ['sale_detail_id' => $details[$i]->id, 'quantity' => (float) $line['quantity'], 'amount' => $calc['lines'][$i]];
        }

        return ['return_total' => (float) $calc['GrandTotal'], 'client_id' => (int) $sale->client_id, 'lines' => $out];
    }

    /**
     * @param  array  $input  validated request (see PosController::exchange)
     */
    public function exchange(User $user, array $input): SaleExchange
    {
        if ($found = $this->existing($input['request_uuid'] ?? null)) {
            return $found;
        }

        $warehouseId = (int) $input['warehouse_id'];
        $this->guard->assertWarehouse($user, $warehouseId);
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'exchange_reason_required');
        }
        $newLines = array_values((array) ($input['details'] ?? []));
        if ($newLines === []) {
            $this->fail('details', 'exchange_no_new_items');
        }

        // New sale: same checks as a POS sale (before the transaction, like CreatePOS).
        $sale0 = $this->originalSale($user, (int) $input['original_sale_id'], $warehouseId, false);
        $clientId = (int) $sale0->client_id;
        $this->guard->forClient($clientId, $warehouseId); // Phase 4 – W2-A: customer (or branch) price level
        $this->guard->assertLinePrices($user, $newLines);
        $overrides = $this->guard->priceOverrides($newLines);
        $this->guard->assertOrderAdjustments($user, $input);
        $orderInputs = [
            'discount' => $input['discount'] ?? 0, 'discount_Method' => $input['discount_Method'] ?? '2',
            'tax_rate' => $input['tax_rate'] ?? 0, 'shipping' => $input['shipping'] ?? 0,
            'discount_from_points' => $input['discount_from_points'] ?? 0,
        ];
        $decimals = helpers::price_decimals();
        $calc = SaleGuard::totals($newLines, $orderInputs, $decimals);
        $promotionResult = app(PromotionEngine::class)->applyTo(SaleGuard::promotionContext($newLines, $calc['lines']) + [
            'warehouse_id' => $warehouseId, 'code' => $input['promotion_code'] ?? null, 'client_id' => $clientId, 'now' => Carbon::now(),
        ]);
        $promotionDiscount = (float) ($promotionResult['total_discount'] ?? 0);
        $calc = SaleGuard::totals($newLines, $orderInputs + ['promotion_discount' => $promotionDiscount], $decimals);
        $this->guard->assertGrandTotal($input['GrandTotal'] ?? null, $calc['GrandTotal']);
        // Phase 4 – W2-A: the new pieces follow the same role discount limit.
        $discountPercents = $this->guard->discountPercents($newLines, $orderInputs);
        $discountApproval = app(DiscountApproval::class)->check($user, $discountPercents,
            $input['discount_approval_token'] ?? null, $warehouseId, 'exchange');
        $this->assertNotTracked(array_merge($newLines, $this->returnLines($sale0, (array) ($input['returned'] ?? []))[0]));

        $payments = collect((array) ($input['payments'] ?? []))->filter(fn ($p) => (float) ($p['amount'] ?? 0) > 0)->values();
        $methods = PaymentMethod::whereIn('id', $payments->pluck('payment_method_id'))->get()->keyBy('id');
        foreach ($payments as $p) {
            $name = strtolower(trim((string) optional($methods->get((int) $p['payment_method_id']))->name));
            if (! $methods->has((int) $p['payment_method_id']) || in_array($name, ['credit card', 'wallet'], true)) {
                $this->fail('payments', 'exchange_method_not_allowed');
            }
        }

        try {
            $exchange = DB::transaction(function () use ($user, $input, $warehouseId, $reason, $newLines, $calc, $promotionResult, $payments, $methods, $discountPercents, $discountApproval) {
                // Lock order: original sale, customer, then stock rows (in SaleStock order).
                $sale = $this->originalSale($user, (int) $input['original_sale_id'], $warehouseId, true);
                $client = $this->guard->lockClient((int) $sale->client_id);
                [$returnLines] = $this->returnLines($sale, (array) ($input['returned'] ?? []));
                $returnCalc = $this->rules->compute($sale, $returnLines, []);

                $returnTotal = round((float) $returnCalc['GrandTotal'], 2);
                $saleTotal = round((float) $calc['GrandTotal'], 2);
                $difference = round($saleTotal - $returnTotal, 2);
                if (! isset($input['expected_difference']) || ! is_numeric($input['expected_difference'])
                    || abs((float) $input['expected_difference'] - $difference) > SaleGuard::TOLERANCE + 1e-9) {
                    $this->fail('expected_difference', 'exchange_difference_changed', ['amount' => $this->fmt($difference)]);
                }
                $offset = round(min($returnTotal, $saleTotal), 2);

                // Money for the difference (validated before anything is written).
                $paid = 0.0;
                $paymentLines = [];
                $refund = 0.0;
                $settlement = 'even';
                if ($difference > self::EPS) {
                    $paymentLines = $payments->all();
                    $paid = round((float) $payments->sum('amount'), 2);
                    if (count($paymentLines) > 1 && $paid > $difference + self::EPS) {
                        $this->fail('payments', 'exchange_overpaid', ['amount' => $this->fmt($difference)]);
                    }
                    if (count($paymentLines) === 1 && $paid > $difference) {
                        $paymentLines[0]['change'] = round($paid - $difference, 2);
                        $paymentLines[0]['amount'] = $difference;
                        $paid = $difference;
                    }
                    $this->guard->assertCreditLimit($client, round($difference - $paid, 2));
                    $settlement = 'customer_paid';
                } elseif ($difference < -self::EPS) {
                    $refund = round(-$difference, 2);
                    $mode = (string) ($input['refund_mode'] ?? '');
                    if ($mode === 'cash') {
                        if (! $this->guard->can($user, 'payment_returns_add')) {
                            $this->fail('refund_mode', 'exchange_refund_permission');
                        }
                        $cap = $this->cashRefundCap($sale);
                        if ($refund > $cap + self::EPS) {
                            $this->fail('refund_mode', 'exchange_refund_cap', ['amount' => $this->fmt($cap)]);
                        }
                        $settlement = 'refund_cash';
                    } elseif ($mode === 'credit') {
                        if (! $this->guard->can($user, 'exchange_credit')) {
                            $this->fail('refund_mode', 'exchange_credit_permission');
                        }
                        $walkIn = (int) DB::table('settings')->whereNull('deleted_at')->value('client_id');
                        if ($walkIn > 0 && $walkIn === (int) $sale->client_id) {
                            $this->fail('refund_mode', 'exchange_credit_walkin');
                        }
                        $settlement = 'credit';
                    } else {
                        $this->fail('refund_mode', 'exchange_refund_mode');
                    }
                }

                // 1) The return — stock goes back into the POS branch FIRST, so a
                //    same-variant swap works even at zero stock.
                $return = $this->createReturn($user, $sale, $warehouseId, $returnLines, $returnCalc, $reason);

                // Points earned on the returned pieces are gone before checking points used now.
                $client = $client ? Client::whereKey($client->id)->first() : null;
                $points = $this->guard->pointsDiscount($client, $input['used_points'] ?? 0, $input['discount_from_points'] ?? 0);

                // 2) The new sale.
                $newSale = $this->createSale($user, $sale, $warehouseId, $newLines, $calc, $promotionResult, $input, $reason);
                app(DiscountApproval::class)->consume($discountApproval, $newSale, $discountPercents, 'exchange');

                // 3) Money.
                foreach ($paymentLines as $line) {
                    if ((float) $line['amount'] <= 0) {
                        continue;
                    }
                    $method = $methods->get((int) $line['payment_method_id']);
                    $context = $this->cash->paymentContext($user, $warehouseId, $method, ! empty($line['account_id']) ? (int) $line['account_id'] : null);
                    $this->cash->postSalePayment([
                        'sale_id' => $newSale->id, 'account_id' => $context['account_id'],
                        'Ref' => app(PaymentSalesController::class)->getNumberOrder(), 'date' => Carbon::now(),
                        'payment_method_id' => $method->id, 'montant' => round((float) $line['amount'], 2),
                        'change' => (float) ($line['change'] ?? 0), 'notes' => $input['payment_note'] ?? null, 'user_id' => $user->id,
                    ], $context);
                }
                if ($settlement === 'refund_cash') {
                    $method = PaymentMethod::find((int) ($input['refund_payment_method_id'] ?? 0));
                    if (! $method || ! $method->is_cash) {
                        $this->fail('refund_payment_method_id', 'exchange_refund_cash_method');
                    }
                    $context = $this->cash->paymentContext($user, $warehouseId, $method, null);
                    $this->cash->postRefundPayment([
                        'sale_return_id' => $return->id, 'account_id' => $context['account_id'],
                        'Ref' => app(PaymentSaleReturnsController::class)->getNumberOrder(), 'date' => Carbon::now()->toDateString(),
                        'payment_method_id' => $method->id, 'montant' => $refund, 'change' => 0,
                        'notes' => $reason, 'user_id' => $user->id,
                    ], $context);
                }

                $salePaid = round($offset + $paid, 2);
                $returnPaid = round($offset + ($settlement === 'refund_cash' ? $refund : 0.0), 2);
                $return->update(['paid_amount' => $returnPaid, 'payment_statut' => $this->status($returnTotal, $returnPaid)]);

                $applied = app(LoyaltyService::class)->applyToSale($newSale, $points['used'], $this->earnedPoints($newLines), $user->id);
                $newSale->update([
                    'discount_from_points' => $applied['used'] > 0 ? $points['discount'] : 0,
                    'paid_amount' => $salePaid,
                    'payment_statut' => $this->status($saleTotal, $salePaid),
                ]);

                return SaleExchange::create([
                    'request_uuid' => (string) $input['request_uuid'],
                    'original_sale_id' => $sale->id, 'sale_return_id' => $return->id, 'new_sale_id' => $newSale->id,
                    'warehouse_id' => $warehouseId, 'client_id' => $sale->client_id, 'user_id' => $user->id,
                    'return_total' => $returnTotal, 'sale_total' => $saleTotal, 'offset_amount' => $offset,
                    'difference' => $difference, 'paid_now' => $paid, 'refunded_now' => $settlement === 'refund_cash' ? $refund : 0,
                    'settlement' => $settlement, 'reason' => $reason,
                    'approved_by' => $discountApproval['approver_id'] ?? null,
                ]);
            }, 5);
        } catch (QueryException $e) {
            // Two submits of the same exchange at the same moment: the unique
            // request_uuid stops the second one; answer with the first.
            if ($found = $this->existing($input['request_uuid'] ?? null)) {
                return $found;
            }
            throw $e;
        }

        app(CommissionService::class)->recalculateQuietly($exchange->original_sale_id, $exchange->new_sale_id);
        if ($exchange->wasRecentlyCreated) {
            AuditLog::record('exchange.create', $exchange, ['ref' => Sale::whereKey($exchange->new_sale_id)->value('Ref'), 'after' => $exchange->only([
                'original_sale_id', 'sale_return_id', 'new_sale_id', 'return_total', 'sale_total', 'difference', 'paid_now', 'refunded_now', 'settlement', 'reason', 'approved_by',
            ])]);
            if ($overrides) {
                AuditLog::record('sale.price_override', Sale::find($exchange->new_sale_id), ['meta' => ['lines' => $overrides]]);
            }
        }

        return $exchange;
    }

    // ------------------------------------------------------------------ parts

    private function originalSale(User $user, int $saleId, int $warehouseId, bool $lock): Sale
    {
        $query = Sale::whereKey($saleId)->whereNull('deleted_at');
        $sale = $lock ? $query->lockForUpdate()->first() : $query->first();
        if (! $sale) {
            $this->fail('original_sale_id', 'exchange_sale_not_found');
        }
        if ($sale->statut !== 'completed') {
            $this->fail('original_sale_id', 'exchange_sale_not_completed');
        }
        if (! $user->hasRecordView()) {
            Gate::forUser($user)->authorize('check_record', $sale);
        }
        if ((int) $sale->warehouse_id !== $warehouseId && ! $this->access->warehouseIds($user)->contains((int) $sale->warehouse_id)) {
            $branch = (string) DB::table('warehouses')->where('id', $sale->warehouse_id)->value('name');
            throw ValidationException::withMessages(['original_sale_id' => __('sales_features.exchange_other_branch', ['branch' => $branch])]);
        }

        return $sale;
    }

    /**
     * Return lines built from the original sale's own detail rows (price,
     * tax, discount, unit and pack come from the sale, never the browser).
     *
     * @return array{0: array<int, array>, 1: array<int, SaleDetail>}
     */
    private function returnLines(Sale $sale, array $returned): array
    {
        $wanted = [];
        foreach ($returned as $row) {
            $qty = (float) ($row['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $id = (int) ($row['sale_detail_id'] ?? 0);
            $wanted[$id] = ($wanted[$id] ?? 0.0) + $qty;
        }
        if ($wanted === []) {
            $this->fail('returned', 'exchange_no_returned');
        }

        $details = SaleDetail::where('sale_id', $sale->id)->whereIn('id', array_keys($wanted))->get()->keyBy('id');
        $lines = [];
        $rows = [];
        foreach ($wanted as $id => $qty) {
            $detail = $details->get($id);
            if (! $detail) {
                $this->fail('returned', 'exchange_line_not_on_sale');
            }
            $lines[] = [
                'product_id' => (int) $detail->product_id,
                'product_variant_id' => SaleStock::variantId($detail->product_variant_id),
                'quantity' => $qty,
                'sale_unit_id' => $detail->sale_unit_id,
                'Unit_price' => (float) $detail->price,
                'tax_percent' => (float) $detail->TaxNet,
                'tax_method' => $detail->tax_method,
                'discount' => (float) $detail->discount,
                'discount_Method' => $detail->discount_method,
                'product_pack_id' => $detail->product_pack_id,
                'pack_multiplier' => $detail->pack_multiplier,
                'pack_name' => $detail->pack_name,
            ];
            $rows[] = $detail;
        }

        return [$lines, $rows];
    }

    private function createReturn(User $user, Sale $sale, int $warehouseId, array $lines, array $calc, string $reason): SaleReturn
    {
        $return = SaleReturn::create([
            'date' => Carbon::now()->toDateString(), 'time' => Carbon::now()->toTimeString(),
            'Ref' => app(SalesReturnController::class)->getNumberOrder(),
            'client_id' => $sale->client_id, 'sale_id' => $sale->id, 'warehouse_id' => $warehouseId,
            'tax_rate' => 0, 'TaxNet' => $calc['TaxNet'], 'discount' => 0, 'shipping' => 0,
            'GrandTotal' => $calc['GrandTotal'], 'statut' => 'received', 'payment_statut' => 'unpaid', 'paid_amount' => 0,
            'notes' => $reason, 'user_id' => $user->id,
        ]);
        foreach ($lines as $i => $line) {
            SaleReturnDetails::create([
                'sale_return_id' => $return->id, 'quantity' => $line['quantity'], 'price' => $line['Unit_price'],
                'sale_unit_id' => $line['sale_unit_id'], 'TaxNet' => $line['tax_percent'], 'tax_method' => $line['tax_method'],
                'discount' => $line['discount'], 'discount_method' => $line['discount_Method'],
                'product_id' => $line['product_id'], 'product_variant_id' => $line['product_variant_id'],
                'total' => $calc['lines'][$i], 'imei_number' => null,
                'product_pack_id' => $line['product_pack_id'] ?: null,
                'pack_multiplier' => (float) ($line['pack_multiplier'] ?: 1), 'pack_name' => $line['pack_name'],
            ]);
        }
        $this->stock->move($warehouseId, $lines, 1, 'sale_return', $return->id);
        app(LoyaltyService::class)->revokeForReturn($return, $user->id);

        return $return;
    }

    private function createSale(User $user, Sale $original, int $warehouseId, array $lines, array $calc, array $promotionResult, array $input, string $reason): Sale
    {
        $now = Carbon::now();
        $note = __('sales_features.exchange_note', ['ref' => $original->Ref, 'reason' => $reason]);
        $extra = trim((string) ($input['notes'] ?? ''));
        $sale = new Sale;
        $sale->forceFill([
            'is_pos' => 1, 'date' => $now->toDateString(), 'time' => $now->toTimeString(),
            'Ref' => app(SalesController::class)->getNumberOrder(),
            'client_id' => $original->client_id, 'warehouse_id' => $warehouseId,
            'tax_rate' => $input['tax_rate'] ?? 0, 'TaxNet' => $calc['TaxNet'],
            'discount' => $input['discount'] ?? 0, 'discount_Method' => (string) ($input['discount_Method'] ?? '2'),
            'shipping' => $input['shipping'] ?? 0, 'GrandTotal' => $calc['GrandTotal'],
            'promotion_discount' => $calc['promotion'], 'promotion_code' => trim((string) ($input['promotion_code'] ?? '')) ?: null,
            'notes' => $extra !== '' ? $note."\n".$extra : $note,
            'statut' => 'completed', 'payment_statut' => 'unpaid', 'paid_amount' => 0, 'user_id' => $user->id,
            'sale_uuid' => (string) $input['request_uuid'],
        ])->save();

        foreach ($promotionResult['applied'] ?? [] as $applied) {
            PromotionUsage::create([
                'promotion_id' => (int) $applied['id'], 'sale_id' => $sale->id, 'client_id' => $original->client_id ?: null,
                'warehouse_id' => $warehouseId, 'discount_amount' => (float) $applied['amount'],
                'code' => $applied['code'] ?? ($sale->promotion_code ?? null), 'used_at' => $now,
            ]);
        }

        $rows = [];
        foreach ($lines as $key => $value) {
            $product = Product::find((int) $value['product_id']);
            $unitId = $value['sale_unit_id'] ?? null;
            if ($unitId === null || $unitId === '') {
                $unitId = $product?->unit_sale_id;
            }
            $rows[] = array_merge([
                'date' => $now->toDateString(), 'sale_id' => $sale->id, 'sale_unit_id' => $unitId ?: null,
                'quantity' => $value['quantity'], 'product_id' => $value['product_id'],
                'product_variant_id' => SaleStock::variantId($value['product_variant_id'] ?? null),
                'total' => $calc['lines'][$key]['subtotal'], 'price' => $value['Unit_price'],
                'TaxNet' => $value['tax_percent'] ?? 0, 'tax_method' => $value['tax_method'] ?? '1',
                'discount' => $value['discount'] ?? 0, 'discount_method' => $value['discount_Method'] ?? '2',
                'imei_number' => null, 'price_type' => $value['price_type'] ?? 'retail',
                'product_pack_id' => ! empty($value['product_pack_id']) ? (int) $value['product_pack_id'] : null,
                'pack_multiplier' => SaleStock::packMultiplier($value), 'pack_name' => $value['pack_name'] ?? null,
            ], $product ? SaleDetail::computeWarrantyGuaranteeDates($product, $now->copy()) : []);
        }
        SaleDetail::insert($rows);
        $this->stock->move($warehouseId, $lines, -1, 'sale', $sale->id);

        return $sale;
    }

    /** Cash the shop may hand back for this sale: what the customer paid minus what earlier returns already got back. */
    private function cashRefundCap(Sale $sale): float
    {
        $refunded = (float) DB::table('sale_returns')->where('sale_id', $sale->id)->whereNull('deleted_at')->sum('paid_amount');

        return max(0.0, round((float) $sale->paid_amount - $refunded, 2));
    }

    private function assertNotTracked(array $lines): void
    {
        $ids = collect($lines)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all();
        $serials = app(SerialNumberService::class)->isSupported();
        $batches = app(BatchService::class)->isSupported();
        if (! $serials && ! $batches) {
            return;
        }
        $tracked = Product::whereIn('id', $ids)->where(function ($q) use ($serials, $batches) {
            if ($serials) {
                $q->orWhere('is_imei', 1);
            }
            if ($batches) {
                $q->orWhere('is_batch_tracked', 1);
            }
        })->value('name');
        if ($tracked) {
            throw ValidationException::withMessages(['details' => __('sales_features.exchange_tracked_item', ['name' => $tracked])]);
        }
    }

    private function earnedPoints(array $lines): float
    {
        $points = Product::whereIn('id', collect($lines)->pluck('product_id')->all())->pluck('points', 'id');
        $total = 0.0;
        foreach ($lines as $line) {
            $total += (float) $line['quantity'] * (float) ($points[(int) $line['product_id']] ?? 0);
        }

        return $total;
    }

    private function status(float $total, float $paid): string
    {
        $due = round($total - $paid, 2);

        return $due <= 0.0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
    }

    private function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => __('sales_features.'.$key, $replace)]);
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
