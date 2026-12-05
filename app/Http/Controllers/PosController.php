<?php

namespace App\Http\Controllers;

use App\Mail\CustomEmail;
use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Client;
use App\Models\DraftSale;
use App\Models\DraftSaleDetail;
use App\Models\EmailMessage;
use App\Models\Language;
use App\Models\PaymentMethod;
use App\Models\PaymentSale;
use App\Models\PaymentWithCreditCard;
use App\Models\PosSetting;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\PromotionUsage;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\Setting;
use App\Models\SMSMessage;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserWarehouse;
use App\Models\Warehouse;
use App\Services\BatchService;
use App\Services\PromotionEngine;
use App\Services\SerialNumberService;
use App\Services\CashRegisterService;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use App\Services\SaleGuard;
use App\Services\SaleStock;
use App\Services\StockReservationService;
use App\Services\StockService;
use App\utils\helpers;
use Carbon\Carbon;
use DB;
use GuzzleHttp\Client as Client_guzzle;
use GuzzleHttp\Client as Client_termi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Infobip\Api\SendSmsApi;
use Infobip\Configuration;
use Infobip\Model\SmsAdvancedTextualRequest;
use Infobip\Model\SmsDestination;
use Infobip\Model\SmsTextualMessage;
use Stripe;
use Twilio\Rest\Client as Client_Twilio;
use Exception;
use Throwable;
use Illuminate\Support\Facades\Log;

class PosController extends BaseController
{
    // ------------ Create New  POS --------------\\

    /**
     * Back-compat: collapse a detail row's serial_numbers (array or delimited
     * string) into the legacy comma-separated imei_number text column so existing
     * receipt templates keep working. Falls back to the raw imei_number.
     */
    private function resolveImeiString($value)
    {
        $serials = $value['serial_numbers'] ?? null;
        if (is_string($serials)) {
            $serials = preg_split('/[\r\n,;\t]+/', $serials) ?: [];
        }
        if (is_array($serials)) {
            $clean = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $serials), fn ($s) => $s !== ''));
            if (! empty($clean)) {
                return implode(',', $clean);
            }
        }

        return $value['imei_number'] ?? null;
    }

    /**
     * Current wallet balance for a customer (for the POS "Pay with Wallet" tender).
     */
    public function walletBalance(Request $request, $clientId)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $balance = \App\Models\Wallet::where('client_id', (int) $clientId)->value('balance');

        return response()->json([
            'balance' => (float) ($balance ?? 0),
            'enabled' => (bool) (\App\Models\StoreSetting::query()->value('wallet_enabled') ?? false),
        ]);
    }

    public function CreatePOS(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        // Optional idempotency key generated on the frontend (crypto.randomUUID).
        // Checked FIRST: a retried submission (double click, offline queue sync)
        // of a sale that was already saved returns that sale, before any of the
        // checks below can reject it — never a second sale, stock move or payment.
        $saleUuid = $request->input('sale_uuid');
        if ($saleUuid) {
            $existing = Sale::where('sale_uuid', $saleUuid)->first();
            if ($existing) {
                return response()->json([
                    'success' => true,
                    'id' => $existing->id,
                    'qbo_sync' => 'skipped',
                ], 200);
            }
        }

        request()->validate([
            'client_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'GrandTotal' => 'required|numeric',
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|integer',
            'details.*.quantity' => 'required|numeric|gt:0',
            'details.*.Unit_price' => 'required|numeric|min:0',
            'details.*.discount' => 'nullable|numeric|min:0',
            'details.*.tax_percent' => 'nullable|numeric|min:0',
            'details.*.note' => 'nullable|string|max:255',
            'sales_agent_id' => $this->salesAgentRule(),
            'discount' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0',
            'shipping' => 'nullable|numeric|min:0',
            'used_points' => 'nullable|numeric|min:0',
            'discount_from_points' => 'nullable|numeric|min:0',
            'payments' => 'required|array|min:1',
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.account_id' => 'nullable|integer|exists:accounts,id',
            'payments.*.payment_method_id' => 'required|integer|exists:payment_methods,id',
        ]);

        // Server-side prices, permissions and totals: the browser's numbers are
        // only accepted when they match what the server computes.
        $guard = app(SaleGuard::class);
        $guard->assertWarehouse($request->user('api'), (int) $request->warehouse_id);
        $lines = array_values((array) $request->details);
        $guard->forClient((int) $request->client_id); // Phase 4 – W2-A: customer price tier
        $guard->assertLinePrices($request->user('api'), $lines);
        $auditOverrides = $guard->priceOverrides($lines);
        $guard->assertOrderAdjustments($request->user('api'), $request->only(['discount', 'tax_rate', 'shipping']));
        $orderInputs = [
            'discount' => $request->discount, 'discount_Method' => $request->input('discount_Method', '2'),
            'tax_rate' => $request->tax_rate, 'shipping' => $request->shipping,
            'discount_from_points' => $request->discount_from_points,
        ];
        $decimals = helpers::price_decimals();
        // Offline POS: a queued sale keeps the time it was rung up (sent as
        // offline_created_at when synced), if within the last 7 days.
        $saleDate = $this->offlineSaleDate($request->input('offline_created_at'));

        // Promotions are re-evaluated from the server's own line subtotals, so the
        // client can neither fabricate a discount nor lose one it was shown.
        $calc = SaleGuard::totals($lines, $orderInputs, $decimals);
        $promotionResult = app(PromotionEngine::class)->applyTo(SaleGuard::promotionContext($lines, $calc['lines']) + [
            'warehouse_id' => (int) $request->warehouse_id,
            'code' => $request->input('promotion_code'),
            'client_id' => $request->input('client_id'),
            'now' => $saleDate,
        ]);
        $promotionDiscount = (float) ($promotionResult['total_discount'] ?? 0);
        $promotionCodeApplied = trim((string) $request->input('promotion_code', '')) ?: null;
        $appliedPromotions = $promotionResult['applied'] ?? [];
        $calc = SaleGuard::totals($lines, $orderInputs + ['promotion_discount' => $promotionDiscount], $decimals);
        $guard->assertGrandTotal($request->GrandTotal, $calc['GrandTotal']);
        $grandTotal = $calc['GrandTotal'];

        // Phase 4 – W2-A: role discount limit; above it a manager's approval token.
        $discountApprovals = app(\App\Services\DiscountApproval::class);
        $discountPercents = $guard->discountPercents($lines, $orderInputs);
        $discountApproval = $discountApprovals->check($request->user('api'), $discountPercents,
            $request->input('discount_approval_token'), (int) $request->warehouse_id, 'pos');

        $payments = collect($request->payments);
        $paymentMethodNames = PaymentMethod::whereIn('id', $payments->pluck('payment_method_id'))
            ->pluck('name', 'id')
            ->map(fn ($name) => strtolower(trim($name)));

        // Block overpayment if multiple methods used
        $totalPaid = (float) $payments->sum('amount');
        if (count($request->payments) > 1 && $totalPaid > $grandTotal + 0.000001) {
            return response()->json([
                'message' => app()->getLocale() === 'en'
                    ? 'The total paid exceeds the invoice total.'
                    : 'إجمالي المدفوع أكبر من إجمالي الفاتورة.',
                'change_return' => $totalPaid - $grandTotal,
            ], 422);
        }

        // Wallet tender: verify the customer has enough balance before creating
        // the sale so we can return a clean 422 (the debit itself happens inside
        // the sale transaction below).
        $walletPayTotal = (float) $payments
            ->filter(fn ($payment) => $paymentMethodNames->get($payment['payment_method_id']) === 'wallet' && $payment['amount'] > 0)
            ->sum('amount');
        if ($walletPayTotal > 0) {
            $walletService = app(\App\Services\WalletService::class);
            if (! $walletService->enabled()) {
                return response()->json(['message' => __('messages.WalletDisabled')], 422);
            }
            $walletBalance = $walletService->balanceFor((int) $request->client_id);
            if (! $walletService->allowsNegative() && $walletBalance < $walletPayTotal) {
                return response()->json([
                    'message' => __('messages.WalletInsufficientBalance'),
                    'balance' => $walletBalance,
                    'required' => $walletPayTotal,
                ], 422);
            }
        }

        try {
            $sale = \DB::transaction(function () use ($request, $totalPaid, $saleUuid, $promotionDiscount, $promotionCodeApplied, $appliedPromotions, $paymentMethodNames, $guard, $lines, $calc, $grandTotal, $saleDate, $discountApprovals, $discountApproval, $discountPercents) {
                $helpers = new helpers;
                $user = Auth::user();

                // Customer row locked for the rest of the sale: points and credit
                // limit are checked against a balance nobody else can change meanwhile.
                $client = $guard->lockClient((int) $request->client_id);
                $points = $guard->pointsDiscount($client, $request->used_points, $request->discount_from_points);
                $guard->assertCreditLimit($client, $grandTotal - min($totalPaid, $grandTotal));

                // New way: Check user's record_view field (user-level boolean)
                // Backward compatibility: If record_view is null, fall back to role permission check
                $view_records = $user->hasRecordView();
                $order = new Sale;

                $order->is_pos = 1;
                $order->date = $saleDate->toDateString();
                $order->time = $saleDate->toTimeString();
                $order->Ref = app('App\Http\Controllers\SalesController')->getNumberOrder();
                $order->client_id = $request->client_id;
                $order->warehouse_id = $request->warehouse_id;
                $order->tax_rate = $request->tax_rate;
                $order->TaxNet = $calc['TaxNet'];
                $order->discount = $request->discount;
                $order->promotion_discount = $calc['promotion'];
                $order->promotion_code = $promotionCodeApplied;
                // Ensure discount_Method is saved correctly: '1' for percentage, '2' for fixed
                $order->discount_Method = $request->has('discount_Method') ? (string) $request->discount_Method : '2';
                $order->shipping = $request->shipping;
                $order->GrandTotal = $grandTotal;
                $order->notes = $request->notes;
                $order->statut = 'completed';
                $order->payment_statut = 'unpaid';
                $order->user_id = Auth::user()->id;
                $order->sales_agent_id = $request->filled('sales_agent_id') ? (int) $request->sales_agent_id : null;
                if (! empty($saleUuid)) {
                    $order->sale_uuid = $saleUuid;
                }
                $order->save();
                $discountApprovals->consume($discountApproval, $order, $discountPercents, 'pos');

                // Record one promotion_usages row per applied promotion so future
                // checkouts can enforce total + per-customer caps and feed reports.
                foreach ($appliedPromotions as $applied) {
                    PromotionUsage::create([
                        'promotion_id'    => (int) $applied['id'],
                        'sale_id'         => $order->id,
                        'client_id'       => $request->client_id ?: null,
                        'warehouse_id'    => $order->warehouse_id ?: null,
                        'discount_amount' => (float) $applied['amount'],
                        'code'            => $applied['code'] ?? $promotionCodeApplied,
                        'used_at'         => Carbon::now(),
                    ]);
                }

                $data = $lines;
                $total_points_earned = 0;

                foreach ($data as $key => $value) {
                    $product = Product::find($value['product_id']);
                    $isService = isset($value['product_type']) && $value['product_type'] === 'is_service';

                    // Resolve sale unit:
                    //  - Prefer explicit sale_unit_id from payload
                    //  - Fallback to product.unit_sale_id (unitSale relation) for backward compatibility
                    $unit = null;
                    if (! $isService) {
                        if (isset($value['sale_unit_id']) && $value['sale_unit_id'] !== null && $value['sale_unit_id'] !== '') {
                            $unit = Unit::where('id', $value['sale_unit_id'])->first();
                        }

                        if (! $unit) {
                            $productWithUnit = Product::with('unitSale')
                                ->where('id', $value['product_id'])
                                ->first();
                            if ($productWithUnit && $productWithUnit->unitSale) {
                                $unit = $productWithUnit->unitSale;
                                $value['sale_unit_id'] = $unit->id;
                            }
                        }
                    }

                    $total_points_earned += $value['quantity'] * $product->points;

                    // Multi-Pack Selling: a selected pack multiplies the base-unit
                    // stock movement. Defaults to 1 so non-pack lines are unchanged.
                    $packMultiplier = isset($value['pack_multiplier']) && (float) $value['pack_multiplier'] > 0
                        ? (float) $value['pack_multiplier'] : 1;

                    $baseDate = $saleDate->copy();
                    $warrantyGuarantee = SaleDetail::computeWarrantyGuaranteeDates($product, $baseDate);

                    $orderDetails[] = array_merge([
                        'date' => $saleDate->toDateString(),
                        'sale_id' => $order->id,
                        'sale_unit_id' => $value['sale_unit_id'],
                        'quantity' => $value['quantity'],
                        'product_id' => $value['product_id'],
                        'product_variant_id' => SaleStock::variantId($value['product_variant_id'] ?? null),
                        'total' => $calc['lines'][$key]['subtotal'],
                        'price' => $value['Unit_price'],
                        'TaxNet' => $value['tax_percent'],
                        'tax_method' => $value['tax_method'],
                        'discount' => $value['discount'],
                        'discount_method' => $value['discount_Method'],
                        'imei_number' => $this->resolveImeiString($value),
                        'price_type' => isset($value['price_type']) ? $value['price_type'] : 'retail',
                        'product_pack_id' => isset($value['product_pack_id']) && $value['product_pack_id'] ? (int) $value['product_pack_id'] : null,
                        'pack_multiplier' => $packMultiplier,
                        'pack_name' => $value['pack_name'] ?? null,
                        'note' => $this->lineNote($value['note'] ?? null),
                    ], $warrantyGuarantee);

                }

                SaleDetail::insert($orderDetails);

                // Stock: one locked, checked, ledgered move per product/variant
                // (services are skipped by StockService; overselling only when allowed).
                app(SaleStock::class)->move((int) $order->warehouse_id, $data, -1, 'sale', $order->id);

                // Pharmacy: for batch-tracked products in the cart, consume batches FEFO.
                // We keep the bulk insert above for POS speed; only when at least one line is
                // batch-tracked do we query back the persisted details and invoke BatchService.
                $batchService = app(BatchService::class);
                if ($batchService->isSupported()) {
                    $productIds = collect($data)->pluck('product_id')->filter()->unique()->values()->all();
                    $hasBatchTracked = ! empty($productIds) && Product::whereIn('id', $productIds)
                        ->where('is_batch_tracked', true)
                        ->exists();

                    if ($hasBatchTracked) {
                        // Insert order is preserved in auto-increment id order; match by ordinal.
                        $persistedDetails = SaleDetail::where('sale_id', $order->id)
                            ->orderBy('id')
                            ->get();
                        $order->warehouse_id = (int) $request->warehouse_id;
                        $batchService->applyForSaleWithAutoFallback(
                            $order,
                            array_values($data),
                            $persistedDetails
                        );
                    }
                }

                // Serial / IMEI: mark selected serials as sold.
                $serialService = app(SerialNumberService::class);
                if ($serialService->isSupported()) {
                    $order->warehouse_id = (int) $request->warehouse_id;
                    $persistedSerials = SaleDetail::where('sale_id', $order->id)
                        ->orderBy('id', 'asc')
                        ->get();
                    foreach (array_values($data) as $i => $row) {
                        $detail = $persistedSerials->get($i);
                        if (! $detail) {
                            continue;
                        }
                        $serialService->sellOnSale($order, $detail, $row['serial_numbers'] ?? null);
                    }
                }

                $sale = Sale::findOrFail($order->id);
                // Check If User Has Permission view All Records
                if (! $view_records) {
                    // Check If User->id === sale->id
                    $this->authorizeForUser($request->user('api'), 'check_record', $sale);
                }

                // Optional Stripe per-line metadata coming from modern payment modal / legacy POS
                // NOTE: Saved-card usage has been disabled; we only accept per-transaction tokens.
                $cardTokensByLine = $request->card_tokens_by_line ?? [];

                foreach ($request->payments as $index => $payment) {
                    if (isset($payment['amount']) && $payment['amount'] > 0) {
                        $paymentMethodName = $paymentMethodNames->get($payment['payment_method_id']);
                        $paymentContext = app(CashRegisterService::class)->paymentContext($user, (int) $order->warehouse_id,
                            PaymentMethod::findOrFail($payment['payment_method_id']),
                            !empty($payment['account_id']) ? (int) $payment['account_id'] : null);
                        $accountId = $paymentContext['account_id'];

                        $originalAmount = $payment['amount'];
                        $paymentAmount = $originalAmount;
                        $changeReturn = 0;

                        // Adjust if overpaid in single-payment mode
                        if (count($request->payments) === 1 && $originalAmount > $grandTotal) {
                            $paymentAmount = $grandTotal;
                            $changeReturn = $originalAmount - $grandTotal;
                        }

                        if ($paymentMethodName === 'credit card') {
                            $currency = strtolower(\App\Models\Currency::RETAIL_CODE);

                            $client = Client::findOrFail($request->client_id);
                            \Stripe\Stripe::setApiKey(config('app.STRIPE_SECRET'));

                            $existing = PaymentWithCreditCard::where('customer_id', $request->client_id)->first();

                            try {

                                // 1️⃣ Ensure Stripe customer (no legacy card "source" – we rely on PaymentMethods / PaymentIntents)
                                if (! $existing) {
                                    $customer = \Stripe\Customer::create([
                                        'email' => $client->email,
                                        'name'  => $client->name,
                                    ]);

                                    $customerStripeId = $customer->id;
                                } else {
                                    $customerStripeId = $existing->customer_stripe_id;
                                }

                                // 2️⃣ Resolve Stripe Payment Method ID (pm_...)
                                // Prefer explicit PaymentMethod id sent from frontend (new POS flow)
                                $paymentMethodId = $payment['payment_method_id_stripe'] ?? null;

                                // If not provided, but we have a card token (legacy token-based flow),
                                // create a PaymentMethod from the token so we can still use PaymentIntents.
                                if (! $paymentMethodId) {
                                    $tokenLine = $cardTokensByLine[$index] ?? ($request->token ?? null);
                                    if ($tokenLine) {
                                        $paymentMethod = \Stripe\PaymentMethod::create([
                                            'type' => 'card',
                                            'card' => [
                                                'token' => $tokenLine,
                                            ],
                                        ]);
                                        $paymentMethodId = $paymentMethod->id;
                                    }
                                }

                                if (! $paymentMethodId) {
                                    throw new \Exception('Stripe payment method is missing');
                                }

                                // 3️⃣ Create & confirm PaymentIntent
                                $intent = \Stripe\PaymentIntent::create([
                                    'amount' => (int) round($paymentAmount * 100),
                                    'currency' => $currency,
                                    'customer' => $customerStripeId,
                                    'payment_method' => $paymentMethodId,
                                    'confirm' => true,
                                    'automatic_payment_methods' => [
                                        'enabled' => true,
                                        'allow_redirects' => 'never',
                                    ],
                                ]);

                                if ($intent->status !== 'succeeded') {
                                    throw new \Exception('Payment failed');
                                }

                                // Save for DB usage
                                $stripeChargeId = $intent->latest_charge;

                            } catch (\Stripe\Exception\CardException $e) {

                                // Card declined: the processor's reason is meant for the cashier.
                                throw \Illuminate\Validation\ValidationException::withMessages(['payment' => $e->getError()->message]);

                            } catch (\Throwable $e) {

                                // ✅ Correct: Throwable has NO getError()
                                throw new \Exception($e->getMessage());
                            }
                        }


                        $paymentSale = app(CashRegisterService::class)->postSalePayment([
                            'sale_id' => $order->id,
                            'account_id' => $accountId,
                            'Ref' => app('App\\Http\\Controllers\\PaymentSalesController')->getNumberOrder(),
                            'date' => Carbon::now(),
                            'payment_method_id' => $payment['payment_method_id'],
                            'montant' => $paymentAmount,
                            'change' => $changeReturn,
                            'notes' => $request['payment_note'] ?? null,
                            'user_id' => Auth::user()->id,
                        ], $paymentContext);



                        if ($paymentMethodName === 'credit card') {
                            PaymentWithCreditCard::create([
                                'customer_id' => $request->client_id,
                                'payment_id' => $paymentSale->id,
                                'customer_stripe_id' => $customerStripeId,
                                'charge_id' => $stripeChargeId,
                            ]);
                        }

                        // Wallet tender: debit the customer's wallet balance.
                        if ($paymentMethodName === 'wallet') {
                            $walletService = app(\App\Services\WalletService::class);
                            $wallet = $walletService->walletFor((int) $request->client_id);
                            $walletService->debit($wallet, $paymentAmount, 'pos_sale', [
                                'reference_type' => Sale::class,
                                'reference_id' => $order->id,
                                'note' => __('messages.WalletPosSaleNote', ['ref' => $order->Ref]),
                                'created_by' => Auth::user()->id,
                            ]);
                        }

                    }
                }

                $totalPaidAdjusted = min($totalPaid, $grandTotal);
                $due = $order->GrandTotal - $totalPaidAdjusted;

                // 🪙 Points: validated against the locked balance above
                // (pointsDiscount); LoyaltyService moves them and writes the
                // ledger and sales.used_points / earned_points.
                $applied = app(LoyaltyService::class)->applyToSale($order, $points['used'], (float) $total_points_earned);

                $order->update([
                    'discount_from_points' => $applied['used'] > 0 ? $points['discount'] : 0,
                    'paid_amount' => $totalPaidAdjusted,
                    'payment_statut' => $due <= 0 ? 'paid' : ($due < $order->GrandTotal ? 'partial' : 'unpaid'),
                ]);

                // If converting from a draft, remove the draft after successful sale creation
                if ($request->filled('draft_sale_id')) {
                    try {
                        $draft = $this->visibleDrafts()->find($request->draft_sale_id);
                        if ($draft) {
                            $draft->details()->delete();
                            $draft->update(['deleted_at' => Carbon::now()]);
                        }
                    } catch (\Throwable $e) {
                        // best-effort cleanup; do not fail the sale creation on draft cleanup issues
                    }
                }

                return $order;

            }, 10);

        } catch (\Throwable $e) {
            // If a concurrent request created the same sale with the same UUID, the unique
            // constraint on sale_uuid will trigger here. In that case, treat this as a
            // successful, idempotent result by returning the already‑created sale instead
            // of an error. This avoids duplicate stock deduction and payment creation.
            if ($saleUuid) {
                try {
                    $existing = Sale::where('sale_uuid', $saleUuid)->first();
                    if ($existing) {
                        return response()->json([
                            'success' => true,
                            'id' => $existing->id,
                            'qbo_sync' => 'skipped',
                            'updated_stock' => [],
                            'server_time' => now()->toIso8601String(),
                        ], 200);
                    }
                } catch (\Throwable $lookupError) {
                    // Fallback to original behavior below if lookup fails for any reason.
                }
            }

            // Validation (stock, open shift, wallet…) and HTTP errors carry a
            // message meant for the cashier: let Laravel render them as-is.
            if ($e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof LoyaltyException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                throw $e;
            }
            \Log::error('POS sale failed: '.$e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => app()->getLocale() === 'en'
                    ? 'The sale could not be saved. Please try again.'
                    : 'تعذّر حفظ البيع. حاول مرة أخرى.',
            ], 422);
        }


        // ---------- AFTER COMMIT: commission (non-blocking) ----------
        app(\App\Services\CommissionService::class)->recalculateQuietly((int) $sale->id);
        if ($auditOverrides) {
            \App\Services\AuditLog::record('sale.price_override', $sale, ['meta' => ['lines' => $auditOverrides]]);
        }

        // ---------- AFTER COMMIT: QBO sync (best effort, non-blocking) ----------
        $qboSync = 'skipped';
        try {
            if (class_exists(\App\Jobs\SyncSaleToQuickBooks::class)) {
                \App\Jobs\SyncSaleToQuickBooks::dispatch($sale->id)->afterCommit();
                $qboSync = 'queued';
            } else {
                $sale->load(['saleDetails.product', 'client']);
                /** @var \App\Services\QuickBooksService $qb */
                $qb = app(\App\Services\QuickBooksService::class);

                $res = ! empty($sale->quickbooks_invoice_id)
                    ? $qb->updateInvoice($sale)
                    : $qb->createInvoice($sale);

                if (! ($res['ok'] ?? false)) {
                    \Log::warning('QBO POS sync failed', [
                        'sale_id' => $sale->id,
                        'error' => $res['error'] ?? 'unknown',
                        'http' => $res['http'] ?? null,
                        'body' => $res['body'] ?? null,
                    ]);
                    $sale->update([
                        'quickbooks_sync_error' => substr(($res['error'] ?? '').' '.($res['body'] ?? ''), 0, 65000),
                    ]);
                    $qboSync = 'failed';
                } else {
                    $sale->update([
                        'quickbooks_invoice_id' => $sale->quickbooks_invoice_id ?: ($res['id'] ?? null),
                        'quickbooks_realm_id' => $res['realm'] ?? ($sale->quickbooks_realm_id ?? null),
                        'quickbooks_synced_at' => now(),
                        'quickbooks_sync_error' => null,
                    ]);
                    $qboSync = 'ok';
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('QuickBooks sync failed (non-blocking on POS): '.$e->getMessage(), [
                'sale_id' => $sale->id,
                'trace' => $e->getTraceAsString(),
            ]);
            $qboSync = 'failed';
        }

        $emailError = null;
        $smsError = null;

        try {
            if ($request->send_email) {
                $this->Send_Email($sale->id);
            }
        } catch (\Throwable $e) {
            \Log::error('Send_Email failed: '.$e->getMessage());
            $emailError = $e->getMessage();
        }

        try {
            if ($request->send_sms) {
                $this->Send_SMS($sale->id);
            }
        } catch (\Throwable $e) {
            \Log::error('Send_SMS failed: '.$e->getMessage());
            $smsError = $e->getMessage();
        }

        // ---------- Send to kitchen (optional, best-effort, non-blocking) ----------
        // Only when the feature is enabled in settings AND the salesperson chose "Send to Kitchen".
        // "none" (Save Without Sending) and "later" (Send Later) create no ticket here, so the
        // existing sales workflow is unchanged when the feature is off or not requested.
        try {
            $kitchenAction = (string) $request->input('kitchen_action', 'none');
            $kitchenEnabled = (bool) optional(Setting::first())->enable_kitchen_display;

            if ($kitchenEnabled && $kitchenAction === 'send') {
                KitchenOrderController::createForSale($sale->id, $request->notes);
            }
        } catch (\Throwable $e) {
            \Log::warning('Send to kitchen failed (non-blocking on POS): '.$e->getMessage(), [
                'sale_id' => $sale->id,
            ]);
        }

        // ---------- Collect updated stock for sold lines ----------
        // After the sale transaction has committed we query fresh stock for
        // the items that were just sold so the POS UI can patch its in-memory
        // products list without re-fetching the entire catalog.
        $updatedStock = [];
        try {
            $warehouseId = $sale->warehouse_id;
            $seen = [];
            foreach ((array) $request->details as $line) {
                if (!is_array($line) || !isset($line['product_id'])) continue;
                $pid = $line['product_id'];
                $vid = isset($line['product_variant_id']) ? $line['product_variant_id'] : null;
                $key = $pid . ':' . ($vid === null || $vid === '' ? 'null' : $vid);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;

                $q = product_warehouse::where('warehouse_id', $warehouseId)
                    ->where('product_id', $pid)
                    ->whereNull('deleted_at')
                    ->with('product.unitSale');
                if ($vid !== null && $vid !== '') {
                    $q->where('product_variant_id', $vid);
                } else {
                    $q->whereNull('product_variant_id');
                }
                $pw = $q->first();
                $formatted = $this->formatStockRow($pw);
                if ($formatted !== null) {
                    $updatedStock[] = $formatted;
                }
            }
        } catch (\Throwable $e) {
            $updatedStock = [];
        }

        $response = [
            'success' => true,
            'id' => $sale->id,
            'qbo_sync' => $qboSync,
            'updated_stock' => $updatedStock,
            'server_time' => now()->toIso8601String(),
        ];

        if ($emailError) {
            $response['email_error'] = $emailError;
        }

        if ($smsError) {
            $response['sms_error'] = $smsError;
        }

        return response()->json($response, 200);
    }

    /** offline_created_at when it is a real time in the last 7 days, otherwise now. */
    private function offlineSaleDate(mixed $offlineCreatedAt): Carbon
    {
        $now = Carbon::now();
        if (! is_string($offlineCreatedAt) || trim($offlineCreatedAt) === '') {
            return $now;
        }
        try {
            $at = Carbon::parse($offlineCreatedAt)->setTimezone($now->getTimezone());
        } catch (\Throwable $e) {
            return $now;
        }

        return $at->betweenIncluded($now->copy()->subDays(7), $now->copy()->addMinutes(5)) ? $at : $now;
    }

    public function Send_Email($id)
    {

        // sale
        $sale = Sale::with('client')->where('deleted_at', '=', null)->findOrFail($id);

        $helpers = new helpers;
        $currency = $helpers->Get_Currency();

        // settings
        $settings = Setting::where('deleted_at', '=', null)->first();

        // the custom msg of sale
        $emailMessage = EmailMessage::getForLocale('sale');

        if ($emailMessage) {
            $message_body = $emailMessage->body;
            $message_subject = $emailMessage->subject;
        } else {
            $message_body = '';
            $message_subject = '';
        }

        // Tags
        $invoice_url = \App\Support\DocumentLink::make('print.sale_pdf', $id);
        $invoice_number = $sale->Ref;

        $total_amount = $currency.' '.number_format($sale->GrandTotal, helpers::price_decimals(), '.', ',');
        $paid_amount = $currency.' '.number_format($sale->paid_amount, helpers::price_decimals(), '.', ',');
        $due_amount = $currency.' '.number_format($sale->GrandTotal - $sale->paid_amount, helpers::price_decimals(), '.', ',');

        $contact_name = $sale['client']->name;
        $business_name = $settings->CompanyName;

        // receiver email
        $receiver_email = $sale['client']->email;

        // replace the text with tags
        $message_body = str_replace('{contact_name}', $contact_name, $message_body);
        $message_body = str_replace('{business_name}', $business_name, $message_body);
        $message_body = str_replace('{invoice_url}', $invoice_url, $message_body);
        $message_body = str_replace('{invoice_number}', $invoice_number, $message_body);

        $message_body = str_replace('{total_amount}', $total_amount, $message_body);
        $message_body = str_replace('{paid_amount}', $paid_amount, $message_body);
        $message_body = str_replace('{due_amount}', $due_amount, $message_body);

        $email['subject'] = $message_subject;
        $email['body'] = $message_body;
        $email['company_name'] = $business_name;

        $this->Set_config_mail();

        Mail::to($receiver_email)->send(new CustomEmail($email));

        return response()->json(['message' => 'Email sent successfully'], 200);

    }

    // -------------------Sms Notifications -----------------\\

    public function Send_SMS($id)
    {

        // sale
        $sale = Sale::with('client')->where('deleted_at', '=', null)->findOrFail($id);

        $helpers = new helpers;
        $currency = $helpers->Get_Currency();

        // settings
        $settings = Setting::where('deleted_at', '=', null)->first();

        $default_sms_gateway = sms_gateway::where('id', $settings->sms_gateway)
            ->where('deleted_at', '=', null)->first();

        // the custom msg of sale
        $smsMessage = SMSMessage::getForLocale('sale');

        if ($smsMessage) {
            $message_text = $smsMessage->text;
        } else {
            $message_text = '';
        }

        // Tags
        $invoice_url = \App\Support\DocumentLink::make('print.sale_pdf', $id);
        $invoice_number = $sale->Ref;

        $total_amount = $currency.' '.number_format($sale->GrandTotal, helpers::price_decimals(), '.', ',');
        $paid_amount = $currency.' '.number_format($sale->paid_amount, helpers::price_decimals(), '.', ',');
        $due_amount = $currency.' '.number_format($sale->GrandTotal - $sale->paid_amount, helpers::price_decimals(), '.', ',');

        $contact_name = $sale['client']->name;
        $business_name = $settings->CompanyName;

        // receiver Number
        $receiverNumber = $sale['client']->phone;

        // replace the text with tags
        $message_text = str_replace('{contact_name}', $contact_name, $message_text);
        $message_text = str_replace('{business_name}', $business_name, $message_text);
        $message_text = str_replace('{invoice_url}', $invoice_url, $message_text);
        $message_text = str_replace('{invoice_number}', $invoice_number, $message_text);

        $message_text = str_replace('{total_amount}', $total_amount, $message_text);
        $message_text = str_replace('{paid_amount}', $paid_amount, $message_text);
        $message_text = str_replace('{due_amount}', $due_amount, $message_text);

        // twilio
        if ($default_sms_gateway->title == 'twilio') {
            try {

                $account_sid = env('TWILIO_SID');
                $auth_token = env('TWILIO_TOKEN');
                $twilio_number = env('TWILIO_FROM');

                $client = new Client_Twilio($account_sid, $auth_token);
                $client->messages->create($receiverNumber, [
                    'from' => $twilio_number,
                    'body' => $message_text]);

            } catch (Exception $e) {
                return response()->json(['message' => $e->getMessage()], 500);
            }
        } elseif ($default_sms_gateway->title == 'infobip') {

            $BASE_URL = env('base_url');
            $API_KEY = env('api_key');
            $SENDER = env('sender_from');

            $configuration = (new Configuration)
                ->setHost($BASE_URL)
                ->setApiKeyPrefix('Authorization', 'App')
                ->setApiKey('Authorization', $API_KEY);

            $client = new Client_guzzle;

            $sendSmsApi = new SendSMSApi($client, $configuration);
            $destination = (new SmsDestination)->setTo($receiverNumber);
            $message = (new SmsTextualMessage)
                ->setFrom($SENDER)
                ->setText($message_text)
                ->setDestinations([$destination]);

            $request = (new SmsAdvancedTextualRequest)->setMessages([$message]);

            try {
                $smsResponse = $sendSmsApi->sendSmsMessage($request);
                echo 'Response body: '.$smsResponse;
            } catch (Throwable $apiException) {
                echo 'HTTP Code: '.$apiException->getCode()."\n";
            }

        } elseif ($default_sms_gateway->title == 'termii') {

            $client = new Client_termi;
            $url = 'https://api.ng.termii.com/api/sms/send';

            $payload = [
                'to' => $receiverNumber,
                'from' => env('TERMI_SENDER'),
                'sms' => $message_text,
                'type' => 'plain',
                'channel' => 'generic',
                'api_key' => env('TERMI_KEY'),
            ];

            try {
                $response = $client->post($url, [
                    'json' => $payload,
                ]);

                $result = json_decode($response->getBody(), true);

                return response()->json($result);
            } catch (\Exception $e) {
                Log::error('Termii SMS Error: '.$e->getMessage());

                return response()->json(['status' => 'error', 'message' => 'Failed to send SMS'], 500);
            }

        } elseif ($default_sms_gateway->title == 'custom') {
            try {
                (new \App\Services\CustomSmsGateway)->send($receiverNumber, $message_text);
            } catch (\Throwable $e) {
                Log::error('Custom SMS Error: '.$e->getMessage());

                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
            }
        }

        return response()->json(['success' => true]);

    }

    // ------------- get_draft_sales -----------\\

    /**
     * Held sales the signed-in user may open, change or delete: the same rule
     * as the held-sales list (own drafts unless record_view, assigned
     * warehouses unless all warehouses). Open / update / delete used to take
     * any id.
     */
    private function visibleDrafts()
    {
        $user = Auth::user();
        $query = DraftSale::whereNull('deleted_at');
        if (! $user->hasRecordView()) {
            $query->where('user_id', $user->id);
        }
        if (! $user->is_all_warehouses) {
            $query->whereIn('warehouse_id', UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id'));
        }

        return $query;
    }

    public function get_draft_sales(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $user = Auth::user();
        // New way: Check user's record_view field (user-level boolean)
        // Backward compatibility: If record_view is null, fall back to role permission check
        $view_records = $user->hasRecordView();
        $is_all_warehouses = $user->is_all_warehouses;
        // If the user is restricted, fetch their assigned warehouse IDs once and reuse below.
        if (! $is_all_warehouses) {
            $warehouse_ids = UserWarehouse::where('user_id', $user->id)
                ->pluck('warehouse_id')
                ->toArray();
        }
        // How many items do you want to display.
        $perPage = $request->limit;

        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = 'id';
        $dir = 'DESC';
        $helpers = new helpers;

        $data = [];

        // Check If User Has Permission View  All Records
        $draft_sales = DraftSale::with('client', 'warehouse', 'user')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($view_records) {
                if (! $view_records) {
                    return $query->where('user_id', '=', Auth::user()->id);
                }
            });
        if (! $is_all_warehouses) {
            $draft_sales->whereIn('warehouse_id', $warehouse_ids);
        }

        $totalRows = $draft_sales->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }

        $drafts = $draft_sales->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($drafts as $draft) {

            $item['id'] = $draft['id'];
            $item['date'] = $draft['date'];
            $item['Ref'] = $draft['Ref'];
            $item['warehouse_name'] = $draft['warehouse']['name'];
            $item['client_name'] = $draft['client']['name'];
            $item['GrandTotal'] = number_format($draft['GrandTotal'], helpers::price_decimals(), '.', '');
            $item['actions'] = '';

            $data[] = $item;
        }

        return response()->json([
            'totalRows' => $totalRows,
            'draft_sales' => $data,
        ]);
    }

    // ------------ Create Draft --------------\\

    public function CreateDraft(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        request()->validate([
            'client_id' => 'required',
            'warehouse_id' => 'required',
            'details' => 'nullable|array',
            'details.*.note' => 'nullable|string|max:255',
            'sales_agent_id' => $this->salesAgentRule(),
        ]);
        $salesAgentId = $request->filled('sales_agent_id') ? (int) $request->sales_agent_id : null;

        \DB::transaction(function () use ($request, $salesAgentId) {
            $helpers = new helpers;
            $user = Auth::user();
            // New way: Check user's record_view field (user-level boolean)
            // Backward compatibility: If record_view is null, fall back to role permission check

            // If draft_sale_id present, update existing draft; otherwise create new
            if ($request->filled('draft_sale_id')) {
                $order = $this->visibleDrafts()->findOrFail($request->draft_sale_id);
               
                // Update header
                $order->update([
                    'date' => Carbon::now(),
                    'client_id' => $request->client_id,
                    'warehouse_id' => $request->warehouse_id,
                    'tax_rate' => $request->tax_rate,
                    'TaxNet' => $request->TaxNet,
                    'discount' => $request->discount,
                    // Ensure discount_Method is saved correctly: '1' for percentage, '2' for fixed
                    'discount_Method' => $request->has('discount_Method') ? (string) $request->discount_Method : '2',
                    'shipping' => $request->shipping,
                    'GrandTotal' => $request->GrandTotal,
                    'user_id' => Auth::user()->id,
                    'sales_agent_id' => $salesAgentId,
                ]);

                // Replace details
                $order->details()->delete();
                $data = $request['details'];
                $orderDetails = [];
                foreach ($data as $key => $value) {
                    $orderDetails[] = [
                        'date' => Carbon::now(),
                        'draft_sale_id' => $order->id,
                        'sale_unit_id' => $value['sale_unit_id'],
                        'quantity' => $value['quantity'],
                        'product_id' => $value['product_id'],
                        'product_variant_id' => $value['product_variant_id'],
                        'total' => $value['subtotal'],
                        'price' => $value['Unit_price'],
                        'TaxNet' => $value['tax_percent'],
                        'tax_method' => $value['tax_method'],
                        'discount' => $value['discount'],
                        'discount_method' => $value['discount_Method'],
                        'imei_number' => $value['imei_number'],
                        'price_type' => isset($value['price_type']) ? $value['price_type'] : 'retail',
                        'product_pack_id' => isset($value['product_pack_id']) && $value['product_pack_id'] ? (int) $value['product_pack_id'] : null,
                        'pack_multiplier' => isset($value['pack_multiplier']) && (float) $value['pack_multiplier'] > 0 ? (float) $value['pack_multiplier'] : 1,
                        'pack_name' => $value['pack_name'] ?? null,
                        'note' => $this->lineNote($value['note'] ?? null),
                    ];
                }
                if (! empty($orderDetails)) {
                    DraftSaleDetail::insert($orderDetails);
                }
            } else {
                $order = new DraftSale;
                $order->date = Carbon::now();
                $order->Ref = $this->getNumberOrderDraft();
                $order->client_id = $request->client_id;
                $order->warehouse_id = $request->warehouse_id;
                $order->tax_rate = $request->tax_rate;
                $order->TaxNet = $request->TaxNet;
                $order->discount = $request->discount;
                // Ensure discount_Method is saved correctly: '1' for percentage, '2' for fixed
                $order->discount_Method = $request->has('discount_Method') ? (string) $request->discount_Method : '2';
                $order->shipping = $request->shipping;
                $order->GrandTotal = $request->GrandTotal;
                $order->user_id = Auth::user()->id;
                $order->sales_agent_id = $salesAgentId;
                $order->save();

                $data = $request['details'];
                $orderDetails = [];
                foreach ($data as $key => $value) {
                    $orderDetails[] = [
                        'date' => Carbon::now(),
                        'draft_sale_id' => $order->id,
                        'sale_unit_id' => $value['sale_unit_id'],
                        'quantity' => $value['quantity'],
                        'product_id' => $value['product_id'],
                        'product_variant_id' => $value['product_variant_id'],
                        'total' => $value['subtotal'],
                        'price' => $value['Unit_price'],
                        'TaxNet' => $value['tax_percent'],
                        'tax_method' => $value['tax_method'],
                        'discount' => $value['discount'],
                        'discount_method' => $value['discount_Method'],
                        'imei_number' => $value['imei_number'],
                        'price_type' => isset($value['price_type']) ? $value['price_type'] : 'retail',
                        'product_pack_id' => isset($value['product_pack_id']) && $value['product_pack_id'] ? (int) $value['product_pack_id'] : null,
                        'pack_multiplier' => isset($value['pack_multiplier']) && (float) $value['pack_multiplier'] > 0 ? (float) $value['pack_multiplier'] : 1,
                        'pack_name' => $value['pack_name'] ?? null,
                        'note' => $this->lineNote($value['note'] ?? null),
                    ];
                }
                if (! empty($orderDetails)) {
                    DraftSaleDetail::insert($orderDetails);
                }
            }

        }, 10);

        return response()->json(['success' => true]);
    }

    // ------------ remove_draft_sale -------------\\

    public function remove_draft_sale(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        \DB::transaction(function () use ($id, $request) {

            $user = Auth::user();
            // New way: Check user's record_view field (user-level boolean)
            // Backward compatibility: If record_view is null, fall back to role permission check
            $draft = $this->visibleDrafts()->findOrFail($id);

            $draft->details()->delete();
            $draft->update([
                'deleted_at' => Carbon::now(),
            ]);

        }, 10);

        return response()->json(['success' => true]);
    }

    // --------------------- data_draft_convert_sale ------------------------\\

    public function data_draft_convert_sale(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'phone']);
        $settings = Setting::where('deleted_at', '=', null)->with('Client')->first();
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id', 'account_name', 'account_type', 'cashier_id']);

        $draft_sale_data = $this->visibleDrafts()->with('details.product.unitSale')->findOrFail($id);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);

        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);
        }

        if ($draft_sale_data->client_id) {
            $client = Client::where('id', $draft_sale_data->client_id)
                ->whereNull('deleted_at')
                ->first();

            if ($client) {
                $sale['client_id'] = $client->id;
                $client_name = $client->name;

                // ✅ Pass royalty data for frontend usage
                $defaultClient = $client->id;
                $default_client_points = $client->points;
                $default_client_eligible = $client->is_royalty_eligible;
            } else {
                $defaultClient = '';
                $client_name = '';
                $default_client_points = 0;
                $default_client_eligible = false;
            }
        } else {
            $defaultClient = '';
            $client_name = '';
            $default_client_points = 0;
            $default_client_eligible = false;
        }

        if ($draft_sale_data->warehouse_id) {
            if (Warehouse::where('id', $draft_sale_data->warehouse_id)->where('deleted_at', '=', null)->first()) {
                $sale['warehouse_id'] = $draft_sale_data->warehouse_id;
            } else {
                $sale['warehouse_id'] = '';
            }
        } else {
            $sale['warehouse_id'] = '';
        }

        $sale['tax_rate'] = $draft_sale_data->tax_rate;
        $sale['TaxNet'] = $draft_sale_data->TaxNet;
        $sale['discount'] = $draft_sale_data->discount;
        $sale['discount_Method'] = $draft_sale_data->discount_Method ?? '2'; // '1' for percentage, '2' for fixed
        $sale['shipping'] = $draft_sale_data->shipping;
        // Salesperson of the held sale, only while still selectable (an agent
        // deactivated since the hold would fail validation at checkout).
        $sale['sales_agent_id'] = $draft_sale_data->sales_agent_id
            && \App\Models\SalesAgent::whereKey($draft_sale_data->sales_agent_id)->where('is_active', 1)->exists()
            ? (int) $draft_sale_data->sales_agent_id : null;
        $GrandTotal = $draft_sale_data->GrandTotal;

        // Multi-Pack Selling: preload active packs per (product, variant) so the
        // reloaded POS cart can restore the pack picker. Empty map when feature
        // is off. Key "productId:variantId" with 0 for the no-variant scope.
        $mpPacksByKey = [];
        $mpSetting = Setting::whereNull('deleted_at')->first();
        if ((bool) ($mpSetting->enable_multi_pack_selling ?? false)) {
            $mpProductIds = collect($draft_sale_data['details'])->pluck('product_id')->unique()->values()->all();
            if (! empty($mpProductIds)) {
                foreach (ProductPack::whereIn('product_id', $mpProductIds)
                    ->where('is_active', 1)
                    ->whereNull('deleted_at')
                    ->orderBy('is_default', 'desc')
                    ->orderBy('id')
                    ->get() as $pk) {
                    $mpPacksByKey[$pk->product_id.':'.($pk->product_variant_id ?? 0)][] = [
                        'id' => $pk->id,
                        'name' => $pk->name,
                        'multiplier' => (float) $pk->multiplier,
                        'price' => (float) $pk->price,
                        'is_default' => (bool) $pk->is_default,
                    ];
                }
            }
        }

        $detail_id = 0;
        // Draft lines show the stock the sale may take (qte − online reservations, see showAvailableStock).
        foreach ($draft_sale_data['details'] as $detail) {

            // check if detail has sale_unit_id Or Null
            if ($detail->sale_unit_id !== null) {
                $unit = Unit::where('id', $detail->sale_unit_id)->first();
                $data['no_unit'] = 1;
            } else {
                $product_unit_sale_id = Product::with('unitSale')
                    ->where('id', $detail->product_id)
                    ->first();

                if ($product_unit_sale_id['unitSale']) {
                    $unit = Unit::where('id', $product_unit_sale_id['unitSale']->id)->first();
                }
                $unit = null;

                $data['no_unit'] = 0;
            }

            if ($detail->product_variant_id) {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)
                    ->where('product_variant_id', $detail->product_variant_id)
                    ->where('warehouse_id', $draft_sale_data->warehouse_id)
                    ->first();
                if ($item_product) {
                    $this->showAvailableStock(collect([$item_product]), (int) $draft_sale_data->warehouse_id);
                }

                $productsVariants = ProductVariant::where('product_id', $detail->product_id)
                    ->where('id', $detail->product_variant_id)->first();

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = $detail->product_variant_id;
                $data['code'] = $productsVariants->code;
                $data['name'] = '['.$productsVariants->name.']'.$detail['product']['name'];

                if ($unit && $unit->operator == '/') {
                    $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                } elseif ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                    $stock = 0;
                }

            } else {
                $item_product = product_warehouse::where('product_id', $detail->product_id)
                    ->where('deleted_at', '=', null)->where('warehouse_id', $draft_sale_data->warehouse_id)
                    ->where('product_variant_id', '=', null)->first();
                if ($item_product) {
                    $this->showAvailableStock(collect([$item_product]), (int) $draft_sale_data->warehouse_id);
                }

                $item_product ? $data['del'] = 0 : $data['del'] = 1;
                $data['product_variant_id'] = null;
                $data['code'] = $detail['product']['code'];
                $data['name'] = $detail['product']['name'];

                if ($unit && $unit->operator == '/') {
                    $stock = $item_product ? $item_product->qte * $unit->operator_value : 0;
                } elseif ($unit && $unit->operator == '*') {
                    $stock = $item_product ? $item_product->qte / $unit->operator_value : 0;
                } else {
                    $stock = 0;
                }

            }

            $data['id'] = $detail->id;
            $data['fix_stock'] = $detail['product']['type'] != 'is_service' ? $stock : '---';
            $data['current'] = $detail['product']['type'] != 'is_service' ? $stock : '---';

            $data['product_type'] = $detail['product']['type'];
            $data['detail_id'] = $detail_id += 1;
            $data['product_id'] = $detail->product_id;
            $data['total'] = $detail->total;
            $data['quantity'] = $detail->quantity;
            $data['qte_copy'] = $detail->quantity;
            $data['etat'] = 'current';
            $data['unitSale'] = $unit ? $unit->ShortName : '';
            $data['sale_unit_id'] = $unit ? $unit->id : '';
            $data['is_imei'] = $detail['product']['is_imei'];
            $data['imei_number'] = $detail->imei_number;
            $data['subtotal'] = $detail->total;
            $data['note'] = $detail->note;

            // Multi-Pack Selling: restore the selected pack + available packs
            // for this line's (product, variant) scope.
            $data['product_pack_id'] = $detail->product_pack_id;
            $data['pack_multiplier'] = $detail->pack_multiplier !== null ? (float) $detail->pack_multiplier : 1;
            $data['pack_name'] = $detail->pack_name;
            $data['packs'] = $mpPacksByKey[$detail->product_id.':'.($detail->product_variant_id ?? 0)] ?? [];

            if ($detail->discount_method == '2') {
                $data['DiscountNet'] = $detail->discount;
            } else {
                $data['DiscountNet'] = $detail->price * $detail->discount / 100;
            }

            $tax_price = $detail->TaxNet * (($detail->price - $data['DiscountNet']) / 100);
            $data['Unit_price'] = $detail->price;
            $data['price_type'] = method_exists($detail, 'getAttribute') && $detail->getAttribute('price_type') ? $detail->price_type : 'retail';

            $data['tax_percent'] = $detail->TaxNet;
            $data['tax_method'] = $detail->tax_method;
            $data['discount'] = $detail->discount;
            $data['discount_Method'] = $detail->discount_method;

            if ($detail->tax_method == '1') {
                $data['Net_price'] = $detail->price - $data['DiscountNet'];
                $data['taxe'] = $tax_price;
                $data['Total_price'] = $data['Net_price'] + $data['taxe'];
            } else {
                $data['Net_price'] = ($detail->price - $data['DiscountNet'] - $tax_price);
                $data['taxe'] = $detail->price - $data['Net_price'] - $data['DiscountNet'];
                $data['Total_price'] = $data['Net_price'] + $data['taxe'];
            }

            $details[] = $data;
        }

        $categories = Category::where('deleted_at', '=', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', '=', null)->get();
        $stripe_key = config('app.STRIPE_KEY');
        $payment_methods = PaymentMethod::where('deleted_at', '=', null)->get(['id', 'name', 'is_cash']);

        return response()->json([
            'stripe_key' => $stripe_key,
            'brands' => $brands,
            'warehouse_id' => $sale['warehouse_id'],
            'client_id' => $sale['client_id'],
            'client_name' => $client_name,
            'clients' => $clients,
            'warehouses' => $warehouses,
            'categories' => $categories,
            'accounts' => $accounts,
            'payment_methods' => $payment_methods,
            'sale' => $sale,
            'sales_agent_id' => $sale['sales_agent_id'],
            'GrandTotal' => $GrandTotal,
            'details' => $details,
            'defaultClient' => $defaultClient,
            'default_client_points' => $default_client_points,
            'default_client_eligible' => $default_client_eligible,
            'point_to_amount_rate' => $settings->point_to_amount_rate,
        ]);
    }

    // ------------ Get Products (POS) --------------\\
    //
    // NOTE:
    // Historically this endpoint implemented server‑side pagination
    // (offset/limit based on PosSetting::products_per_page and a `page`
    // query parameter). The POS UI has since been refactored to use a
    // single API call that loads the full filtered list for a warehouse
    // and performs pagination purely on the frontend.
    //
    // To support that, this method now always returns the complete
    // filtered collection for the given warehouse (no offset/limit),
    // while preserving the existing response shape:
    //   { products: [...], totalRows: <int> }
    // `totalRows` is the total number of matching products.

    public function GetProductsByParametre(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $data = [];

        // With overselling on, the POS may sell pieces the system shows at 0,
        // so it needs those rows too (it already lets the cashier scan them).
        $listEmptyStock = StockService::oversellingAllowed();

        // Eager-loaded / bulk-loaded below: the loop used to run two queries
        // per stock row (variant lookup + lazy productVariant).
        $product_warehouse_query = product_warehouse::where('warehouse_id', $request->warehouse_id)
            ->with('product', 'product.unitSale', 'productVariant')
            ->where('deleted_at', '=', null)
            ->where(function ($query) use ($request, $listEmptyStock) {
                return $query->whereHas('product', function ($q) {
                    $q->where('not_selling', '=', 0);
                })
                    ->where(function ($query) use ($request) {
                        return $query->whereHas('product', function ($q) use ($request) {
                            if (isset($request->product_combo) && $request->product_combo == '1') {
                                $q->whereIn('type', ['is_combo', 'is_single', 'is_variant', 'is_service']);
                            } elseif (! isset($request->product_combo) || $request->product_combo == '0') {
                                $q->whereNotIn('type', ['is_combo']);
                            }
                        });
                    })
                    ->where(function ($query) use ($request, $listEmptyStock) {
                        if ($request->stock == '1' && $request->product_service == '1' && $listEmptyStock) {
                            return $query;

                        } elseif ($request->stock == '1' && $request->product_service == '1') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', false);

                        } elseif ($request->stock == '1' && $request->product_service == '0') {
                            return $query->where('qte', '>', 0)->orWhere('manage_stock', true);

                        } else {
                            return $query->where('manage_stock', true);
                        }
                    });
            })

        // Filter
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('category_id'), function ($query) use ($request) {
                    return $query->whereHas('product', function ($q) use ($request) {
                        $q->where('category_id', '=', $request->category_id);
                    });
                });
            })
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('brand_id'), function ($query) use ($request) {
                    return $query->whereHas('product', function ($q) use ($request) {
                        $q->where('brand_id', '=', $request->brand_id);
                    });
                });
            })
            ->orderBy('product_id', 'desc');

        $totalRows = $product_warehouse_query->count();

        $product_warehouse_data = $product_warehouse_query->get();

        $this->showAvailableStock($product_warehouse_data, (int) $request->warehouse_id);

        // Live (not soft-deleted) variants of the listed rows, one query.
        $variantsById = ProductVariant::whereIn('id', $product_warehouse_data->pluck('product_variant_id')->filter()->unique()->values())
            ->where('deleted_at', null)
            ->get()
            ->keyBy('id');

        // Multi-Pack Selling: preload active packs (one query) when the feature
        // is enabled, keyed per (product, variant) — "productId:variantId" with 0
        // for the no-variant scope. Empty map otherwise, so POS is unchanged.
        $packsByKey = [];
        $mpSetting = Setting::whereNull('deleted_at')->first();
        if ((bool) ($mpSetting->enable_multi_pack_selling ?? false)) {
            $productIds = $product_warehouse_data->pluck('product_id')->unique()->values()->all();
            if (! empty($productIds)) {
                $packRows = ProductPack::whereIn('product_id', $productIds)
                    ->where('is_active', 1)
                    ->whereNull('deleted_at')
                    ->orderBy('is_default', 'desc')
                    ->orderBy('id')
                    ->get();
                foreach ($packRows as $pr) {
                    $packsByKey[$pr->product_id.':'.($pr->product_variant_id ?? 0)][] = [
                        'id' => $pr->id,
                        'name' => $pr->name,
                        'multiplier' => (float) $pr->multiplier,
                        'price' => (float) $pr->price,
                        'is_default' => (bool) $pr->is_default,
                    ];
                }
            }
        }

        foreach ($product_warehouse_data as $product_warehouse) {
            if ($product_warehouse->product_variant_id) {
                $productsVariants = $variantsById->get($product_warehouse->product_variant_id);
                if (! $productsVariants || (int) $productsVariants->product_id !== (int) $product_warehouse->product_id) {
                    // Stock row of a deleted variant: used to crash the whole list.
                    continue;
                }

                $item['product_variant_id'] = $product_warehouse->product_variant_id;
                $item['Variant'] = '['.$productsVariants->name.']'.$product_warehouse['product']->name;
                $item['name'] = '['.$productsVariants->name.']'.$product_warehouse['product']->name;

                $item['code'] = $productsVariants->code;
                $item['barcode'] = $productsVariants->code;

                $product_price = $product_warehouse['productVariant']->price;

            } else {
                $item['product_variant_id'] = null;
                $item['Variant'] = null;
                $item['code'] = $product_warehouse['product']->code;
                $item['name'] = $product_warehouse['product']->name;
                $item['barcode'] = $product_warehouse['product']->code;

                $product_price = $product_warehouse['product']->price;

            }
            $item['id'] = $product_warehouse->product_id;
            $firstimage = explode(',', (string) $product_warehouse['product']->image);
            $item['image'] = $firstimage[0];
            // Variant rows show their own uploaded image; the parent product's
            // image stays as the fallback when the variant has none.
            if ($product_warehouse->product_variant_id
                && ! empty($productsVariants)
                && $productsVariants->image
                && $productsVariants->image !== 'no-image.png') {
                $item['image'] = $productsVariants->image;
            }

            // Common product flags & meta
            $item['product_type'] = $product_warehouse['product']->type;
            $item['is_imei'] = $product_warehouse['product']->is_imei;
            $item['is_batch_tracked'] = (bool) ($product_warehouse['product']->is_batch_tracked ?? false);
            $item['not_selling'] = $product_warehouse['product']->not_selling;
            $item['hide_from_online_store'] = $product_warehouse['product']->hide_from_online_store ?? 0;

            // Multi-Pack Selling: each POS tile carries the packs of its own
            // (product, variant) scope.
            $item['packs'] = $packsByKey[$product_warehouse->product_id.':'.($item['product_variant_id'] ?? 0)] ?? [];

            // Persist tax/discount metadata so the POS can work without per‑click calls
            $item['tax_method'] = $product_warehouse['product']->tax_method;
            $item['tax_percent'] = $product_warehouse['product']->TaxNet;
            $item['discount_method'] = $product_warehouse['product']->discount_method;
            // Legacy camel-cased name used in some existing JS
            $item['discount_Method'] = $product_warehouse['product']->discount_method;
            $item['discount'] = $product_warehouse['product']->discount;

            if ($product_warehouse['product']['unitSale']) {

                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $item['qte_sale'] = $product_warehouse->qte * $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price / $product_warehouse['product']['unitSale']->operator_value;

                } else {
                    $item['qte_sale'] = $product_warehouse->qte / $product_warehouse['product']['unitSale']->operator_value;
                    $price = $product_price * $product_warehouse['product']['unitSale']->operator_value;

                }

            } else {
                $item['qte_sale'] = $product_warehouse['product']->type != 'is_service' ? $product_warehouse->qte : '---';
                $price = $product_price;
            }

            $item['unitSale'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->ShortName : '';
            $item['sale_unit_id'] = $product_warehouse['product']['unitSale'] ? $product_warehouse['product']['unitSale']->id : null;
            $item['qte'] = $product_warehouse['product']->type != 'is_service' ? $product_warehouse->qte : '---';

            // Base (retail) price per sale unit and original/base price (fix_price)
            $item['Unit_price'] = $price;
            $item['fix_price'] = $product_price;

            // --- Compute wholesale price per sale unit (min_price is returned raw from DB) ---
            // For variant products, prefer variant-level wholesale/min prices when available.
            $baseWholesale = null;
            $baseMinPrice = null;

            if ($product_warehouse->product_variant_id && isset($productsVariants)) {
                // Variant wholesale column is `wholesale` (NOT wholesale_price)
                if (isset($productsVariants->wholesale) && $productsVariants->wholesale > 0) {
                    $baseWholesale = $productsVariants->wholesale;
                }
                if (isset($productsVariants->min_price) && $productsVariants->min_price > 0) {
                    $baseMinPrice = $productsVariants->min_price;
                }
            }

            // Fallbacks for non-variant products or when variant values are empty/zero
            if ($baseWholesale === null || $baseWholesale <= 0) {
                if (isset($product_warehouse['product']->wholesale_price) && $product_warehouse['product']->wholesale_price > 0) {
                    $baseWholesale = $product_warehouse['product']->wholesale_price;
                } else {
                    // If no explicit wholesale is configured, use the regular product price
                    $baseWholesale = $product_price;
                }
            }

            if ($baseMinPrice === null || $baseMinPrice <= 0) {
                $baseMinPrice = $product_warehouse['product']->min_price ?? 0;
            }

            $wholesale_product_price = $baseWholesale;

            if ($product_warehouse['product']['unitSale']) {
                if ($product_warehouse['product']['unitSale']->operator == '/') {
                    $wholesale_unit_price = $wholesale_product_price / $product_warehouse['product']['unitSale']->operator_value;
                } else {
                    $wholesale_unit_price = $wholesale_product_price * $product_warehouse['product']['unitSale']->operator_value;
                }
            } else {
                $wholesale_unit_price = $wholesale_product_price;
            }

            // ---------------- Discount for base (retail) price ----------------
            if ($product_warehouse['product']->discount !== 0.0) {
                // percent %
                if ($product_warehouse['product']->discount_method == '1') {
                    $discount_price = $price * $product_warehouse['product']->discount / 100;
                    $price_discounted = $price - $discount_price;
                } else {
                    // fixed
                    $discount_price = $product_warehouse['product']->discount;
                    $price_discounted = $price - $product_warehouse['product']->discount;
                }
            } else {
                $discount_price = 0;
                $price_discounted = $price;
            }

            // Expose effective discount amount and meta so frontend can work without extra calls
            $item['DiscountNet'] = $discount_price;

            // ---------------- Tax & Net/Total price (base / retail) ----------------
            if ($product_warehouse['product']->TaxNet !== 0.0) {
                // Exclusive
                if ($product_warehouse['product']->tax_method == '1') {
                    $tax_price = $price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $item['Net_price'] = $price_discounted;
                    $item['tax_price'] = $tax_price;
                    $item['Total_price'] = $price_discounted + $tax_price;

                    // Inclusive
                } else {
                    $tax_price = $price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $item['Total_price'] = $price_discounted;
                    $item['Net_price'] = $price_discounted - $tax_price;
                    $item['tax_price'] = $tax_price;
                }
            } else {
                $tax_price = 0;
                $item['Net_price'] = $price_discounted;
                $item['Total_price'] = $price_discounted;
                $item['tax_price'] = 0;
            }

            // ---------------- Wholesale discount/tax/net ----------------
            if ($product_warehouse['product']->discount !== 0.0) {
                if ($product_warehouse['product']->discount_method == '1') {
                    $wholesale_discount = $wholesale_unit_price * $product_warehouse['product']->discount / 100;
                    $wholesale_price_discounted = $wholesale_unit_price - $wholesale_discount;
                } else {
                    $wholesale_discount = $product_warehouse['product']->discount;
                    $wholesale_price_discounted = $wholesale_unit_price - $wholesale_discount;
                }
            } else {
                $wholesale_discount = 0;
                $wholesale_price_discounted = $wholesale_unit_price;
            }

            if ($product_warehouse['product']->TaxNet !== 0.0) {
                if ($product_warehouse['product']->tax_method == '1') {
                    $wholesale_tax_price = $wholesale_price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $wholesale_net_price = $wholesale_price_discounted + $wholesale_tax_price;
                } else {
                    $wholesale_tax_price = $wholesale_price_discounted * $product_warehouse['product']->TaxNet / 100;
                    $wholesale_net_price = $wholesale_price_discounted;
                }
            } else {
                $wholesale_tax_price = 0;
                $wholesale_net_price = $wholesale_price_discounted;
            }

            $item['Unit_price_wholesale'] = $wholesale_unit_price;
            $item['wholesale_Net_price'] = $wholesale_net_price;
            // Return raw min price from DB without discount/tax/unit conversion
            $item['min_price'] = $baseMinPrice;

            $data[] = $item;
        }

        return response()->json([
            'products' => $data,
            'totalRows' => $totalRows,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    // --------------------- Delta: products stock changes -----------\\
    // Returns only the product_warehouse rows whose updated_at is newer
    // than the provided `since` timestamp. Used by the POS UI to keep
    // stock fresh across multiple cashiers without re-downloading the
    // full product list after every sale.
    public function GetProductsChanges(request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);

        $warehouseId = $request->warehouse_id;
        $since = $request->since;
        $serverTime = now()->toIso8601String();

        if (!$warehouseId) {
            return response()->json([
                'products' => [],
                'server_time' => $serverTime,
            ]);
        }

        $query = product_warehouse::where('warehouse_id', $warehouseId)
            ->whereNull('deleted_at')
            ->with('product.unitSale');

        if (!empty($since)) {
            try {
                // `since` is our own ISO-8601 server_time ("…T10:09:55+00:00").
                // Compared raw, MySQL applies the offset in the session time
                // zone (or compares it as text) and same-day changes were
                // missed. Compare in the app time zone the rows are written in;
                // >= so a change in the same second as server_time is not lost.
                $query->where('updated_at', '>=', Carbon::parse($since)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'));
            } catch (\Throwable $e) {
                // Ignore malformed since; fall through to full warehouse read.
            }
        }

        $rows = $query->get();
        $this->showAvailableStock($rows, (int) $warehouseId);
        $data = [];
        foreach ($rows as $pw) {
            $formatted = $this->formatStockRow($pw);
            if ($formatted !== null) {
                $data[] = $formatted;
            }
        }

        return response()->json([
            'products' => $data,
            'server_time' => $serverTime,
        ]);
    }

    /**
     * The POS shows what it may sell: qte − stock held by pending online
     * orders in this warehouse (in memory only, nothing is saved). With
     * overselling on, sales ignore reservations, so plain qte is shown.
     * Creating / releasing a reservation touches product_warehouse.updated_at
     * (StockReservationService), so get_products_pos_changes picks it up.
     */
    private function showAvailableStock($rows, int $warehouseId): void
    {
        if ($rows->isEmpty() || StockService::oversellingAllowed()) {
            return;
        }
        $reserved = app(StockReservationService::class)
            ->reservedMap([$warehouseId], $rows->pluck('product_id')->unique()->values()->all());
        if (! $reserved) {
            return;
        }
        foreach ($rows as $row) {
            $held = $reserved[$row->product_id.':'.($row->product_variant_id ?? 'p')] ?? 0.0;
            if ($held > 0) {
                $row->qte = max(0.0, (float) $row->qte - $held);
            }
        }
    }

    // Shared helper: format a product_warehouse row for stock-only responses.
    // Mirrors the qte / qte_sale computation used by GetProductsByParametre.
    private function formatStockRow($pw)
    {
        if (!$pw) return null;
        $product = $pw->product;
        if (!$product) return null;

        $isService = $product->type === 'is_service';
        $qte = $isService ? '---' : $pw->qte;

        if ($product->unitSale) {
            if ($product->unitSale->operator == '/') {
                $qteSale = $pw->qte * $product->unitSale->operator_value;
            } else {
                $qteSale = $pw->qte / $product->unitSale->operator_value;
            }
        } else {
            $qteSale = $isService ? '---' : $pw->qte;
        }

        return [
            'id' => $pw->product_id,
            'product_variant_id' => $pw->product_variant_id,
            'qte' => $qte,
            'qte_sale' => $qteSale,
        ];
    }

    // --------------------- Get Element POS ------------------------\\

    public function GetELementPos(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'Sales_pos', Sale::class);
        $clients = Client::where('deleted_at', '=', null)->get(['id', 'name', 'phone']);
        $settings = Setting::where('deleted_at', '=', null)->with('Client')->first();
        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id', 'account_name', 'account_type', 'cashier_id']);

        // get warehouses assigned to user
        $user_auth = auth()->user();
        if ($user_auth->is_all_warehouses) {
            $warehouses = Warehouse::where('deleted_at', '=', null)->get(['id', 'name']);

            if ($settings->warehouse_id) {
                if (Warehouse::where('id', $settings->warehouse_id)->where('deleted_at', '=', null)->first()) {
                    $defaultWarehouse = $settings->warehouse_id;
                } else {
                    $defaultWarehouse = '';
                }
            } else {
                $defaultWarehouse = '';
            }

        } else {
            $warehouses_id = UserWarehouse::where('user_id', $user_auth->id)->pluck('warehouse_id')->toArray();
            $warehouses = Warehouse::where('deleted_at', '=', null)->whereIn('id', $warehouses_id)->get(['id', 'name']);

            if ($settings->warehouse_id) {
                if (Warehouse::where('id', $settings->warehouse_id)->whereIn('id', $warehouses_id)->where('deleted_at', '=', null)->first()) {
                    $defaultWarehouse = $settings->warehouse_id;
                } else {
                    $defaultWarehouse = '';
                }
            } else {
                $defaultWarehouse = '';
            }
        }

        if ($settings->client_id) {
            $client = Client::where('id', $settings->client_id)
                ->whereNull('deleted_at')
                ->first();

            if ($client) {
                $defaultClient = $client->id;
                $default_client_name = $client->name;
                $default_client_points = $client->points;
                $default_client_eligible = $client->is_royalty_eligible; // ✅ New
            } else {
                $defaultClient = '';
                $default_client_name = '';
                $default_client_points = 0;
                $default_client_eligible = false;
            }
        } else {
            $defaultClient = '';
            $default_client_name = '';
            $default_client_points = 0;
            $default_client_eligible = false;
        }

        $categories = Category::where('deleted_at', '=', null)->get(['id', 'name']);
        $brands = Brand::where('deleted_at', '=', null)->get();
        $stripe_key = config('app.STRIPE_KEY');
        $pos_setting = PosSetting::where('deleted_at', '=', null)->first();
        $products_per_page = $pos_setting ? $pos_setting->products_per_page : 12;
        $payment_methods = PaymentMethod::where('deleted_at', '=', null)->get(['id', 'name', 'is_cash']);
        $languages_available = Language::supported()->where('is_active', true)->get(['name', 'locale', 'flag']);

        return response()->json([
            // Company / receipt header info (used for POS receipt + offline printing fallback)
            'setting' => [
                'logo' => $settings ? $settings->logo : null,
                'CompanyName' => $settings ? $settings->CompanyName : null,
                'CompanyAdress' => $settings ? $settings->CompanyAdress : null,
                'email' => $settings ? $settings->email : null,
                'CompanyPhone' => $settings ? $settings->CompanyPhone : null,
                'vat_number' => $settings ? ($settings->vat_number ?? null) : null,
                'company_name_ar' => $settings ? ($settings->company_name_ar ?? null) : null,
                'zatca_enabled' => $settings ? (bool) ($settings->zatca_enabled ?? false) : false,
                // Preferred invoice format for POS printing
                'invoice_format' => $settings && in_array($settings->invoice_format, ['thermal', 'a4'], true)
                    ? $settings->invoice_format
                    : 'thermal',
                // Offline sync toggle: when false, POS requires online and disables offline queueing
                'offline_sync_enabled' => $settings ? (bool) ($settings->offline_sync_enabled ?? true) : true,
            ],
            'stripe_key' => $stripe_key,
            'brands' => $brands,
            'defaultWarehouse' => $defaultWarehouse,
            'defaultClient' => $defaultClient,
            'default_client_name' => $default_client_name,
            'clients' => $clients,
            'warehouses' => $warehouses,
            'categories' => $categories,
            'accounts' => $accounts,
            'payment_methods' => $payment_methods,
            'languages_available' => $languages_available,
            'products_per_page' => $products_per_page,
            'default_client_points' => $default_client_points,
            'default_client_eligible' => $default_client_eligible,
            'point_to_amount_rate' => $settings->point_to_amount_rate,
            'default_tax' => $settings->default_tax ?? 0,
            'default_account_id' => $settings->default_account_id ?? null,
            'default_payment_method_id' => $settings->default_payment_method_id ?? null,
            'pos_settings' => $pos_setting,
        ]);
    }

    // ------------- Reference Number Draft -----------\\

    public function getNumberOrderDraft()
    {

        $last = DB::table('draft_sales')->latest('id')->first();

        if ($last) {
            $item = (string) ($last->Ref ?? '');
            // Accept DR_1111 or DR-1111 (and similar) without assuming array indexes.
            if (preg_match('/^([A-Za-z]+)[_-]?(\d+)$/', $item, $m)) {
                $prefix = $m[1];
                $inMsg = ((int) $m[2]) + 1;
                $code = $prefix.'_'.$inMsg;
            } else {
                $code = 'DR_1111';
            }
        } else {
            $code = 'DR_1111';
        }

        return $code;
    }

    // ------------- Phase 7: line notes / salesperson -----------\\

    /** Plain text, trimmed, at most 255 characters; empty -> null. */
    private function lineNote($note): ?string
    {
        if ($note === null || is_array($note)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $note)));

        return $clean === '' ? null : mb_substr($clean, 0, 255);
    }

    /** Optional salesperson: an existing, active, non-deleted sales agent. */
    private function salesAgentRule(): array
    {
        return ['nullable', 'integer', Rule::exists('sales_agents', 'id')->where(function ($query) {
            $query->whereNull('deleted_at')->where('is_active', 1);
        })];
    }

    // ------------- Phase 7: recent POS sales (reprint / return / exchange) -----------\\

    /**
     * GET pos/recent-sales?scope=mine|branch&warehouse_id=&q=&limit=
     *
     * mine   = the signed-in cashier's POS sales of today / the open shift
     *          (since the shift opened, if that was before today).
     * branch = every POS sale of the warehouse today; needs record_view
     *          (hasRecordView) and access to that warehouse.
     * q      = Ref, customer name or phone. A scanned receipt QR (the signed
     *          public invoice URL /invoice/{id}/{signature}) resolves to that
     *          sale. With q the date window is dropped (a receipt brought back
     *          for a return is often older); the scope's user/warehouse rules stay.
     */
    public function recentSales(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'Sales_pos', Sale::class);
        $request->validate([
            'scope' => 'nullable|in:mine,branch',
            'warehouse_id' => 'nullable|integer',
            'q' => 'nullable|string|max:500',
            'limit' => 'nullable|integer|min:1',
        ]);

        $scope = $request->input('scope', 'mine');
        $limit = min(100, max(1, (int) $request->input('limit', 30)));
        $q = trim((string) $request->input('q', ''));
        $canViewBranch = (bool) $user->hasRecordView();
        $warehouseIds = $user->is_all_warehouses
            ? null
            : UserWarehouse::where('user_id', $user->id)->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all();

        $query = Sale::with('client:id,name,phone', 'warehouse:id,name', 'user:id,username,firstname,lastname')
            ->whereNull('deleted_at')
            ->where('is_pos', 1);

        if ($scope === 'branch') {
            if (! $canViewBranch) {
                abort(403, app()->getLocale() === 'en'
                    ? 'You are not allowed to see other cashiers\' sales.'
                    : 'غير مسموح لك تشوف مبيعات باقي الكاشيرية.');
            }
            $request->validate(['warehouse_id' => 'required|integer']);
            app(SaleGuard::class)->assertWarehouse($user, (int) $request->warehouse_id);
            $query->where('warehouse_id', (int) $request->warehouse_id);
        } else {
            $query->where('user_id', $user->id);
            if ($warehouseIds !== null) {
                $query->whereIn('warehouse_id', $warehouseIds);
            }
        }

        if ($q !== '') {
            $saleId = $this->saleIdFromReceiptUrl($q);
            if ($saleId !== null) {
                // A receipt URL: exactly that sale, or nothing when the signature is wrong.
                $query->where('id', $saleId > 0 ? $saleId : 0);
            } else {
                if (str_contains($q, '/')) {
                    // Another URL / path: its last segment is taken as the reference.
                    $path = parse_url($q, PHP_URL_PATH) ?: $q;
                    $q = urldecode((string) collect(explode('/', trim($path, '/')))->last());
                }
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(function ($w) use ($like) {
                    $w->where('Ref', 'like', $like)
                        ->orWhereHas('client', function ($c) use ($like) {
                            $c->where('name', 'like', $like)->orWhere('phone', 'like', $like);
                        });
                });
            }
        } else {
            $this->applyRecentWindow($query, $scope === 'mine' ? $user : null);
        }

        $sales = $query->orderBy('id', 'desc')->limit($limit)->get();
        $returned = \App\Models\SaleReturn::whereIn('sale_id', $sales->pluck('id'))
            ->whereNull('deleted_at')->pluck('sale_id')->map(fn ($id) => (int) $id)->flip();
        $decimals = helpers::price_decimals();

        $rows = $sales->map(function ($sale) use ($returned, $decimals) {
            $cashier = $sale->user;

            return [
                'id' => (int) $sale->id,
                'Ref' => $sale->Ref,
                'date' => $sale->date,
                'time' => $sale->time,
                'client_id' => $sale->client_id ? (int) $sale->client_id : null,
                'client_name' => $sale->client ? $sale->client->name : '',
                'client_phone' => $sale->client ? $sale->client->phone : null,
                'GrandTotal' => number_format((float) $sale->GrandTotal, $decimals, '.', ''),
                'paid_amount' => number_format((float) $sale->paid_amount, $decimals, '.', ''),
                'due' => number_format(max(0, (float) $sale->GrandTotal - (float) $sale->paid_amount), $decimals, '.', ''),
                'payment_statut' => $sale->payment_statut,
                'statut' => $sale->statut,
                'warehouse_id' => $sale->warehouse_id ? (int) $sale->warehouse_id : null,
                'warehouse_name' => $sale->warehouse ? $sale->warehouse->name : '',
                'user_id' => (int) $sale->user_id,
                'cashier_name' => $cashier ? ($cashier->username ?: trim($cashier->firstname.' '.$cashier->lastname)) : '',
                'sale_has_return' => $returned->has((int) $sale->id) ? 'yes' : 'no',
            ];
        })->values();

        return response()->json([
            'sales' => $rows,
            'scope' => $scope,
            'can_view_branch' => $canViewBranch,
            'can_return' => \Illuminate\Support\Facades\Gate::forUser($user)->allows('create', \App\Models\SaleReturn::class),
        ]);
    }

    /**
     * Sale id from a scanned receipt QR (signed public invoice URL
     * .../invoice/{id}/{signature}, see SalesController::Print_Invoice_POS).
     * null = not such a URL; 0 = such a URL with a wrong signature.
     */
    private function saleIdFromReceiptUrl(string $value): ?int
    {
        $path = parse_url($value, PHP_URL_PATH);
        if (! is_string($path) || ! preg_match('~/invoice/(\d+)/([A-Za-z0-9]+)/?$~', $path, $m)) {
            return null;
        }
        $expected = substr(hash_hmac('sha256', $m[1], config('app.key')), 0, 32);

        return hash_equals($expected, $m[2]) ? (int) $m[1] : 0;
    }

    /** Today; for "mine" also since the cashier's open shift began, if that was earlier. */
    private function applyRecentWindow($query, ?User $cashier): void
    {
        $start = Carbon::today();
        if ($cashier) {
            $openedAt = \App\Models\CashRegister::where('user_id', $cashier->id)->where('status', 'open')->min('opened_at');
            if ($openedAt && Carbon::parse($openedAt)->lt($start)) {
                $start = Carbon::parse($openedAt);
            }
        }
        $day = $start->toDateString();
        $time = $start->toTimeString();
        $query->where(function ($w) use ($day, $time) {
            $w->where('date', '>', $day)
                ->orWhere(function ($same) use ($day, $time) {
                    $same->where('date', $day)->where(function ($t) use ($time) {
                        $t->whereNull('time')->orWhere('time', '>=', $time);
                    });
                });
        });
    }

    // ------------- Phase 4 – W2-A: exchange (استبدال) -----------\\

    /** Server value of the returned lines the cashier picked (for the difference shown before paying). */
    public function exchangePreview(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'Sales_pos', Sale::class);
        $this->authorizeForUser($user, 'create', \App\Models\SaleReturn::class);
        $request->validate([
            'original_sale_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'returned' => 'required|array|min:1',
            'returned.*.sale_detail_id' => 'required|integer',
            'returned.*.quantity' => 'required|numeric|min:0',
        ]);
        app(SaleGuard::class)->assertWarehouse($user, (int) $request->warehouse_id);

        return response()->json(app(\App\Services\SaleExchangeService::class)
            ->preview($user, (int) $request->original_sale_id, (int) $request->warehouse_id, (array) $request->returned));
    }

    /** One transaction: sale return + new POS sale + only the difference in money (SaleExchangeService). */
    public function exchange(Request $request)
    {
        $user = $request->user('api');
        $this->authorizeForUser($user, 'Sales_pos', Sale::class);
        $this->authorizeForUser($user, 'create', \App\Models\SaleReturn::class);
        $service = app(\App\Services\SaleExchangeService::class);

        // A retried submit of a saved exchange answers with it, before any check.
        if ($done = $service->existing($request->input('request_uuid'))) {
            return response()->json($this->exchangeResponse($done));
        }

        $data = $request->validate([
            'request_uuid' => 'required|string|max:64',
            'original_sale_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'reason' => 'required|string|max:500',
            'returned' => 'required|array|min:1',
            'returned.*.sale_detail_id' => 'required|integer',
            'returned.*.quantity' => 'required|numeric|min:0',
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|integer',
            'details.*.quantity' => 'required|numeric|gt:0',
            'details.*.Unit_price' => 'required|numeric|min:0',
            'details.*.discount' => 'nullable|numeric|min:0',
            'details.*.tax_percent' => 'nullable|numeric|min:0',
            'GrandTotal' => 'required|numeric',
            'expected_difference' => 'required|numeric',
            'discount' => 'nullable|numeric|min:0',
            'discount_Method' => 'nullable',
            'tax_rate' => 'nullable|numeric|min:0',
            'shipping' => 'nullable|numeric|min:0',
            'used_points' => 'nullable|numeric|min:0',
            'discount_from_points' => 'nullable|numeric|min:0',
            'promotion_code' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'payment_note' => 'nullable|string',
            'payments' => 'nullable|array',
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.payment_method_id' => 'required|integer|exists:payment_methods,id',
            'payments.*.account_id' => 'nullable|integer|exists:accounts,id',
            'refund_mode' => 'nullable|in:cash,credit',
            'refund_payment_method_id' => 'nullable|integer',
            'discount_approval_token' => 'nullable|string|max:100',
        ], [
            'reason.required' => __('sales_features.exchange_reason_required'),
            'returned.required' => __('sales_features.exchange_no_returned'),
            'details.required' => __('sales_features.exchange_no_new_items'),
        ]);
        // Keep the raw lines (extra keys such as price_type, pack data).
        $data['details'] = array_values((array) $request->input('details'));

        $exchange = $service->exchange($user, $data);

        return response()->json($this->exchangeResponse($exchange));
    }

    private function exchangeResponse(\App\Models\SaleExchange $exchange): array
    {
        return [
            'success' => true,
            'exchange_id' => $exchange->id,
            'id' => $exchange->new_sale_id,
            'sale_return_id' => $exchange->sale_return_id,
            'return_total' => $exchange->return_total,
            'sale_total' => $exchange->sale_total,
            'difference' => $exchange->difference,
            'settlement' => $exchange->settlement,
        ];
    }
}
