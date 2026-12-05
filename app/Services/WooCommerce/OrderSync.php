<?php

namespace App\Services\WooCommerce;

use App\Models\Brand as PosBrand;
use App\Models\Category as PosCategory;
use App\Models\Client as PosClient;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\PaymentSale;
use App\Models\PaymentMethod;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WooCommerceLog;
use App\Models\WooCommerceSetting;
use App\Services\WooCommerce\Concerns\WooSyncCore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;
use App\Services\WooCommerce\Concerns\WooAddressing;
use App\Services\WooCommerce\Concerns\WooProductImages;
use App\Services\WooCommerce\Concerns\WooBrandImages;

/**
 * Order import: pull all or one WooCommerce order into a Stocky sale (status,
 * payment, notes, line mapping), reversal of cancelled / refunded imports, and
 * the legacy syncOrders entry point.
 *
 * Moved verbatim from SyncService, which builds this class with its Client and
 * delegates to it, so every caller keeps using SyncService.
 */
class OrderSync
{
    use WooSyncCore;
    use WooAddressing;

    /**
     * Compose Stocky Sale notes from a WooCommerce order payload.
     *
     * - Always includes an import marker.
     * - Appends WooCommerce `customer_note` when present.
     * - Best-effort fetches WooCommerce order notes via `/orders/{id}/notes` and appends them.
     */
    private function composeSaleNotesFromWooOrder(array $order, int $wooOrderId): string
    {
        $orderNumber = trim((string) ($order['number'] ?? ''));
        $base = 'Imported from WooCommerce order #'.($orderNumber !== '' ? $orderNumber : $wooOrderId);

        $parts = [$base];

        $customerNote = trim((string) ($order['customer_note'] ?? ''));
        if ($customerNote !== '') {
            $parts[] = "Customer note:\n".$customerNote;
        }

        $max = (int) env('WOO_PULL_ORDER_NOTES_MAX', 25);
        if ($max <= 0) {
            return implode("\n\n", $parts);
        }

        try {
            $collected = [];
            $perPage = 100;
            $page = 1;
            $pageCap = 3; // safety cap

            while (count($collected) < $max && $page <= $pageCap) {
                $res = $this->client->getNoRetry('orders/'.$wooOrderId.'/notes', [
                    'per_page' => $perPage,
                    'page' => $page,
                ], 12, 5);

                if (!$res->successful()) {
                    break;
                }

                $data = $res->json();
                $notesArr = is_array($data) ? ($data['notes'] ?? $data['order_notes'] ?? $data) : [];
                if (!is_array($notesArr) || empty($notesArr)) {
                    break;
                }

                foreach ($notesArr as $n) {
                    if (!is_array($n)) continue;
                    $txt = trim(strip_tags((string) ($n['note'] ?? '')));
                    if ($txt === '') continue;

                    // avoid duplicating customer_note if Woo also returns it in notes list
                    if ($customerNote !== '' && $txt === trim(strip_tags($customerNote))) {
                        continue;
                    }

                    $isCustomer = (bool) ($n['customer_note'] ?? false);
                    $created = trim((string) ($n['date_created'] ?? ''));
                    $prefix = $isCustomer ? 'Customer' : 'Private';
                    $line = $prefix.($created !== '' ? ' '.$created : '').': '.$txt;
                    $collected[] = $line;

                    if (count($collected) >= $max) {
                        break;
                    }
                }

                if (count($notesArr) < $perPage) {
                    break;
                }
                $page++;
            }

            if (!empty($collected)) {
                $parts[] = "Order notes:\n".implode("\n", $collected);
            }
        } catch (\Throwable $e) {
            // Best-effort: do not fail order import if notes fetch fails
            $this->log('orders.pull', 'warning', 'Failed fetching Woo order notes: '.$e->getMessage(), [
                'woocommerce_order_id' => $wooOrderId,
            ]);
        }

        return implode("\n\n", $parts);
    }

    // ---------------------------------------------------------------------
    // Orders (WooCommerce -> Stocky)
    // ---------------------------------------------------------------------
    /**
     * Map Woo order status to Stocky sale statut (3-state).
     *
     * Mapping (as requested):
     * - Woo completed -> Stocky completed
     * - Woo processing / on-hold -> Stocky ordered
     * - Woo pending / failed / cancelled / refunded (and everything else) -> Stocky pending
     */
    private function mapWooOrderStatusToStockyStatut(string $wooStatus): string
    {
        $s = strtolower(trim($wooStatus));
        if ($s === 'completed') {
            return 'completed';
        }
        if (in_array($s, ['processing', 'on-hold'], true)) {
            return 'ordered';
        }
        return 'pending';
    }

    /**
     * Woo statuses that should NOT result in a Stocky Sale (or, if a Sale was
     * previously imported, should cause it to be reversed/soft-deleted).
     */
    private const WOO_REVERSAL_STATUSES = ['cancelled', 'canceled', 'failed', 'refunded', 'trash', 'checkout-draft'];

    private function isWooReversalStatus(string $wooStatus): bool
    {
        return in_array(strtolower(trim($wooStatus)), self::WOO_REVERSAL_STATUSES, true);
    }

    /**
     * Compute paid amount + payment status from the Woo order payload.
     *
     * Conservative rules:
     *   - completed + no refunds         -> fully paid
     *   - date_paid set + no refunds     -> fully paid (Woo only sets date_paid
     *                                        once a gateway captures payment)
     *   - partial refund                 -> partial = grand_total - refunded
     *   - everything else                -> unpaid (e.g. processing without
     *                                        date_paid covers BACS/COD/auth-only)
     */
    private function computePaymentFromWooOrder(array $order, float $grandTotal): array
    {
        $status = strtolower((string) ($order['status'] ?? ''));
        $datePaid = trim((string) ($order['date_paid'] ?? ''));

        // Woo refunds are negative amounts; sum absolute values.
        $totalRefunded = 0.0;
        if (isset($order['refunds']) && is_array($order['refunds'])) {
            foreach ($order['refunds'] as $r) {
                if (!is_array($r)) continue;
                $totalRefunded += abs((float) ($r['total'] ?? 0));
            }
        }

        if ($totalRefunded > 0 && $totalRefunded < $grandTotal) {
            return [
                'paid_amount' => round(max(0, $grandTotal - $totalRefunded), 2),
                'payment_statut' => 'partial',
            ];
        }

        if ($totalRefunded >= $grandTotal && $totalRefunded > 0) {
            return ['paid_amount' => 0.0, 'payment_statut' => 'unpaid'];
        }

        if ($status === 'completed' || $datePaid !== '') {
            return ['paid_amount' => $grandTotal, 'payment_statut' => 'paid'];
        }

        return ['paid_amount' => 0.0, 'payment_statut' => 'unpaid'];
    }

    /**
     * Reverse a previously-imported Sale that was created from a Woo order
     * which has since been cancelled/refunded/failed. Restores stock,
     * soft-deletes payments and the sale itself.
     */
    private function reverseImportedSale(Sale $sale, string $reason, ?string $newWooStatus = null): void
    {
        DB::transaction(function () use ($sale, $reason, $newWooStatus) {
            // Restore stock — only if the sale was previously decremented
            // (i.e. statut was 'completed'). Mirrors SalesController::destroy.
            if (($sale->statut ?? '') === 'completed') {
                $details = SaleDetail::where('sale_id', $sale->id)
                    ->whereNull('deleted_at')
                    ->get();
                foreach ($details as $d) {
                    $unit = $d->sale_unit_id ? Unit::find($d->sale_unit_id) : null;
                    if (!$unit) {
                        $product = Product::find($d->product_id);
                        if ($product && $product->unit_sale_id) {
                            $unit = Unit::find($product->unit_sale_id);
                        }
                    }

                    $qty = (float) $d->quantity;
                    $opv = max((float) ($unit->operator_value ?? 1), 1);
                    $addQ = ($unit && ($unit->operator ?? '') === '/') ? ($qty / $opv) : ($qty * $opv);

                    $pwQuery = product_warehouse::whereNull('deleted_at')
                        ->where('warehouse_id', $sale->warehouse_id)
                        ->where('product_id', $d->product_id);
                    if ($d->product_variant_id) {
                        $pwQuery->where('product_variant_id', $d->product_variant_id);
                    } else {
                        $pwQuery->whereNull('product_variant_id');
                    }
                    $pw = $pwQuery->first();
                    if ($pw && $unit) {
                        // Locked + logged (stock_movements); no clamp at 0: the ledger must add up.
                        app(\App\Services\StockService::class)->move((int) $sale->warehouse_id, (int) $d->product_id,
                            $d->product_variant_id ? (int) $d->product_variant_id : null, $addQ, 'woocommerce_sale', (int) $sale->id,
                            ['allow_negative' => true, 'reason' => 'WooCommerce order reversed']);
                    }
                }
            }

            // Soft-delete payments tied to this sale
            PaymentSale::where('sale_id', $sale->id)
                ->whereNull('deleted_at')
                ->get()
                ->each(fn ($p) => $p->delete());

            // Soft-delete sale details and the sale itself
            SaleDetail::where('sale_id', $sale->id)
                ->whereNull('deleted_at')
                ->get()
                ->each(fn ($d) => $d->delete());

            if ($newWooStatus !== null) {
                $sale->woocommerce_order_status = $newWooStatus;
            }
            $sale->save();
            $sale->delete();
        }, 3);

        $this->log('orders.pull', 'info', 'Reversed imported sale due to Woo status change', [
            'sale_id' => $sale->id,
            'woocommerce_order_id' => $sale->woocommerce_order_id,
            'new_woo_status' => $newWooStatus,
            'reason' => $reason,
        ]);
    }

    /**
     * Pull WooCommerce orders into Stocky sales.
     *
     * Notes:
     * - Idempotency via sales.woocommerce_order_id (unique).
     * - Skips orders whose line items cannot be mapped to local products.
     */
    public function pullOrders(int $userId, ?int $warehouseId = null, ?callable $progress = null): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;
        $processed = 0;

        // Pick default warehouse if not provided
        if (!$warehouseId || $warehouseId <= 0) {
            $settings = Setting::whereNull('deleted_at')->first();
            $candidate = $settings ? (int) ($settings->warehouse_id ?? 0) : 0;
            $warehouseId = $candidate > 0 && Warehouse::where('id', $candidate)->whereNull('deleted_at')->exists()
                ? $candidate
                : (int) (Warehouse::whereNull('deleted_at')->min('id') ?? 0);
        }

        if (!$warehouseId || $warehouseId <= 0) {
            return ['ok' => false, 'error' => 'No warehouse configured for order import'];
        }

        $page = 1;
        $perPage = 50;

        try {
            while (true) {
                if ($progress) {
                    $progress(['stage' => 'fetching', 'page' => $page, 'processed' => $processed]);
                }

                $res = $this->client->getNoRetry('orders', [
                    'page' => $page,
                    'per_page' => $perPage,
                    'orderby' => 'id',
                    'order' => 'asc',
                    // default: all statuses; Woo API returns recent
                ], 20, 5);

                if (!$res->successful()) {
                    $errors++;
                    $this->log('orders.pull', 'error', 'Failed to fetch WooCommerce orders', [
                        'status' => $res->status(),
                        'body' => $res->body(),
                        'page' => $page,
                    ]);
                    break;
                }

                $body = $res->json();
                $orders = is_array($body) ? ($body['orders'] ?? $body) : [];
                if (!is_array($orders) || empty($orders)) {
                    break;
                }

                foreach ($orders as $order) {
                    $processed++;

                    try {
                        $wooOrderId = (int) ($order['id'] ?? 0);
                        if ($wooOrderId <= 0) {
                            $skipped++;
                            continue;
                        }

                        $wooStatus = (string) ($order['status'] ?? '');

                        // Idempotency:
                        // - If an active sale exists => update STATUS ONLY (do not re-import lines/payments/stock).
                        //   If the new Woo status is a reversal (cancelled/refunded/failed),
                        //   reverse the imported sale: restore stock + soft-delete payments + soft-delete sale.
                        // - If a sale exists but is soft-deleted => allow inserting a new sale (do NOT restore).
                        $existingActiveSale = Sale::whereNull('deleted_at')->where('woocommerce_order_id', $wooOrderId)->first();
                        if ($existingActiveSale) {
                            if ($this->isWooReversalStatus($wooStatus)) {
                                $this->reverseImportedSale($existingActiveSale, 'woo status changed to '.$wooStatus, $wooStatus);
                                $updated++;
                                continue;
                            }
                            $existingActiveSale->statut = $this->mapWooOrderStatusToStockyStatut($wooStatus);
                            $existingActiveSale->woocommerce_order_status = $wooStatus;
                            $existingActiveSale->woocommerce_order_number = (string) ($order['number'] ?? $existingActiveSale->woocommerce_order_number ?? '');
                            $existingActiveSale->save();
                            $updated++;
                            continue;
                        }

                        // Skip new orders that are in a non-sale status (cancelled / failed / refunded / trash / draft).
                        if ($this->isWooReversalStatus($wooStatus)) {
                            $skipped++;
                            $this->log('orders.pull', 'info', 'Skipped order: non-sale Woo status', [
                                'woocommerce_order_id' => $wooOrderId,
                                'woo_status' => $wooStatus,
                            ]);
                            continue;
                        }

                        $wooCustomerId = (int) ($order['customer_id'] ?? 0);
                        $billing = $order['billing'] ?? [];
                        $billingEmail = is_array($billing) ? trim((string) ($billing['email'] ?? '')) : '';
                        $normalizedEmail = $this->normalizeEmail($billingEmail);

                        // Resolve client: prefer woocommerce_id -> fallback to email -> else default client (if configured)
                        $client = null;
                        if ($wooCustomerId > 0) {
                            $client = PosClient::whereNull('deleted_at')->where('woocommerce_id', $wooCustomerId)->first();
                        }
                        if (!$client && $normalizedEmail !== '') {
                            $client = PosClient::whereNull('deleted_at')
                                ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                                ->first();
                        }
                        if (!$client) {
                            $settings = Setting::whereNull('deleted_at')->with('Client')->first();
                            $defaultClientId = $settings ? (int) ($settings->client_id ?? 0) : 0;
                            if ($defaultClientId > 0) {
                                $client = PosClient::whereNull('deleted_at')->find($defaultClientId);
                            }
                        }

                        // If no client and we have an email, create one
                        if (!$client && $normalizedEmail !== '') {
                            $maxCode = PosClient::max('code') ?? 0;
                            $newCode = $maxCode + 1;

                            $clientName = '';
                            if (is_array($billing)) {
                                $fn = trim((string) ($billing['first_name'] ?? ''));
                                $ln = trim((string) ($billing['last_name'] ?? ''));
                                $clientName = trim($fn.' '.$ln);
                            }
                            if ($clientName === '') {
                                $clientName = $billingEmail;
                            }

                            $validator = Validator::make(
                                ['email' => $billingEmail],
                                ['email' => ['required', 'email', Rule::unique('clients', 'email')->whereNull('deleted_at')]]
                            );
                            if ($validator->fails()) {
                                $skipped++;
                                $errors++;
                                $this->log('orders.pull', 'warning', 'Skipped order: customer email conflicts with existing client', [
                                    'woocommerce_order_id' => $wooOrderId,
                                    'email' => $billingEmail,
                                    'error' => $validator->errors()->first('email'),
                                ]);
                                continue;
                            }

                            $client = PosClient::create([
                                'name' => $clientName,
                                'code' => $newCode,
                                'email' => $billingEmail,
                                'phone' => is_array($billing) ? ((string) ($billing['phone'] ?? '')) : '',
                                'adresse' => is_array($billing) ? $this->joinAddressLines((string) ($billing['address_1'] ?? ''), (string) ($billing['address_2'] ?? '')) : '',
                                'city' => is_array($billing) ? ((string) ($billing['city'] ?? '')) : '',
                                'state' => is_array($billing) ? $this->resolveWooStateName((string) ($billing['state'] ?? ''), (string) ($billing['country'] ?? '')) : '',
                                'zip' => is_array($billing) ? ((string) ($billing['postcode'] ?? '')) : '',
                                'country' => is_array($billing) ? $this->resolveWooCountryName((string) ($billing['country'] ?? '')) : '',
                                'woocommerce_id' => $wooCustomerId > 0 ? $wooCustomerId : null,
                            ]);
                        }

                        if (!$client) {
                            $skipped++;
                            $errors++;
                            $this->log('orders.pull', 'warning', 'Skipped order: could not resolve customer', [
                                'woocommerce_order_id' => $wooOrderId,
                                'customer_id' => $wooCustomerId,
                                'billing_email' => $billingEmail,
                            ]);
                            continue;
                        }

                        $status = (string) ($order['status'] ?? '');
                        $dateCreated = (string) ($order['date_created'] ?? $order['date_created_gmt'] ?? '');
                        $date = $dateCreated !== '' ? substr($dateCreated, 0, 10) : now()->toDateString();
                        $time = $dateCreated !== '' ? substr(str_replace('T', ' ', $dateCreated), 11, 8) : now()->toTimeString();

                        $grandTotal = (float) ($order['total'] ?? 0);
                        $taxNet = (float) ($order['total_tax'] ?? 0);
                        $shipping = (float) ($order['shipping_total'] ?? 0);
                        $discount = (float) ($order['discount_total'] ?? 0);

                        $payment = $this->computePaymentFromWooOrder($order, $grandTotal);
                        $paidAmount = $payment['paid_amount'];
                        $paymentStatut = $payment['payment_statut'];

                        $saleStatut = $this->mapWooOrderStatusToStockyStatut($status);

                        $ref = 'WO-'.$wooOrderId;
                        $notes = $this->composeSaleNotesFromWooOrder($order, $wooOrderId);

                        $lineItems = $order['line_items'] ?? [];
                        if (!is_array($lineItems) || empty($lineItems)) {
                            $skipped++;
                            continue;
                        }

                        // Build sale detail rows + stock adjustments
                        $detailRows = [];
                        $stockAdjustments = [];

                        foreach ($lineItems as $li) {
                            if (!is_array($li)) {
                                continue;
                            }

                            $qty = (float) ($li['quantity'] ?? 0);
                            if ($qty <= 0) {
                                continue;
                            }

                            $wooProductId = (int) ($li['product_id'] ?? 0);
                            $wooVariationId = (int) ($li['variation_id'] ?? 0);
                            $sku = trim((string) ($li['sku'] ?? ''));

                            $resolved = $this->resolveLineItemMapping($wooProductId, $wooVariationId, $sku);
                            $product = $resolved['product'];
                            $variant = $resolved['variant'];

                            if (!$product) {
                                $errors++;
                                $skipped++;
                                $this->log('orders.pull', 'warning', 'Skipped order: could not map line item product', [
                                    'woocommerce_order_id' => $wooOrderId,
                                    'woo_product_id' => $wooProductId,
                                    'woo_variation_id' => $wooVariationId,
                                    'sku' => $sku,
                                ]);
                                // Abort whole order for safety
                                throw new \RuntimeException('Order contains unmapped products');
                            }

                            $unitId = (int) ($product->unit_sale_id ?? 0);
                            $unit = $unitId > 0 ? Unit::find($unitId) : null;

                            $price = (float) ($li['price'] ?? 0);
                            if ($price <= 0) {
                                $subtotal = (float) ($li['subtotal'] ?? $li['total'] ?? 0);
                                $price = $qty > 0 ? ($subtotal / $qty) : 0;
                            }
                            $lineTotal = (float) ($li['total'] ?? $li['subtotal'] ?? 0);

                            $detailRows[] = [
                                'date' => $date,
                                'sale_id' => 0, // filled after sale create
                                'sale_unit_id' => $unitId > 0 ? $unitId : null,
                                'quantity' => $qty,
                                'price' => $price,
                                'TaxNet' => 0,
                                'tax_method' => '1',
                                'discount' => 0,
                                'discount_method' => '1',
                                'product_id' => (int) $product->id,
                                'product_variant_id' => $variant ? (int) $variant->id : null,
                                'total' => $lineTotal,
                                'price_type' => 'retail',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ];

                            $stockAdjustments[] = [
                                'product_id' => (int) $product->id,
                                'product_variant_id' => $variant ? (int) $variant->id : null,
                                'unit' => $unit,
                                'qty' => $qty,
                            ];
                        }

                        DB::transaction(function () use (
                            $wooOrderId,
                            $order,
                            $warehouseId,
                            $userId,
                            $date,
                            $time,
                            $ref,
                            $client,
                            $grandTotal,
                            $taxNet,
                            $discount,
                            $shipping,
                            $paidAmount,
                            $paymentStatut,
                            $saleStatut,
                            $notes,
                            &$detailRows,
                            $stockAdjustments,
                            &$created
                        ) {
                            $saleAttrs = [
                                'date' => $date,
                                'time' => $time,
                                'Ref' => $ref,
                                'is_pos' => 0,
                                'client_id' => (int) $client->id,
                                'warehouse_id' => (int) $warehouseId,
                                'user_id' => (int) $userId,
                                'GrandTotal' => $grandTotal,
                                'TaxNet' => $taxNet,
                                'tax_rate' => 0,
                                'discount' => $discount,
                                'discount_Method' => '2',
                                'shipping' => $shipping,
                                'statut' => $saleStatut,
                                'payment_statut' => $paymentStatut,
                                'paid_amount' => $paidAmount,
                                'notes' => $notes,
                                'woocommerce_order_id' => $wooOrderId,
                                'woocommerce_order_number' => (string) ($order['number'] ?? ''),
                                'woocommerce_order_status' => (string) ($order['status'] ?? ''),
                            ];

                            // Ensure idempotency inside transaction too (active only).
                            // If a sale exists but is soft-deleted, we still insert a new one.
                            if (Sale::whereNull('deleted_at')->where('woocommerce_order_id', $wooOrderId)->exists()) {
                                return;
                            }

                            $sale = Sale::create($saleAttrs);

                            foreach ($detailRows as &$r) {
                                $r['sale_id'] = (int) $sale->id;
                            }
                            unset($r);

                            DB::table('sale_details')->insert($detailRows);

                            // Create a payment_sales record for paid Woo orders (idempotent per sale)
                            if ($paidAmount > 0) {
                                // Prefix with WO- so the Ref doesn't collide with manually-created
                                // payments whose Ref happens to be the same numeric string.
                                $wooPayRef = 'WO-'.$wooOrderId;
                                // Idempotency:
                                // - If an active payment exists for this sale, update it (avoid duplicates).
                                // - Else if an active payment exists by Ref, update/link it to this sale.
                                // - If a matching payment is soft-deleted, create a NEW payment (do NOT restore).
                                $activePaymentForSale = PaymentSale::whereNull('deleted_at')
                                    ->where('sale_id', $sale->id)
                                    ->orderByDesc('id')
                                    ->first();
                                $activePaymentByRef = PaymentSale::whereNull('deleted_at')->where('Ref', $wooPayRef)->first();

                                if ($activePaymentForSale) {
                                    $activePaymentForSale->Ref = $wooPayRef;
                                    $activePaymentForSale->date = $date;
                                    $activePaymentForSale->montant = $paidAmount;
                                    $activePaymentForSale->account_id = null;
                                    $activePaymentForSale->save();
                                } elseif ($activePaymentByRef) {
                                    $activePaymentByRef->sale_id = $sale->id;
                                    $activePaymentByRef->date = $date;
                                    $activePaymentByRef->montant = $paidAmount;
                                    $activePaymentByRef->account_id = null;
                                    $activePaymentByRef->save();
                                } else {
                                    $paymentTitle = trim((string) ($order['payment_method_title'] ?? $order['payment_method'] ?? ''));
                                    $paymentMethodId = null;
                                    if ($paymentTitle !== '') {
                                        $pm = PaymentMethod::where('name', $paymentTitle)->first();
                                        if ($pm) {
                                            $paymentMethodId = (int) $pm->id;
                                        }
                                    }
                                    if (!$paymentMethodId) {
                                        // Fallback: first payment method
                                        $pm = PaymentMethod::orderBy('id')->first();
                                        $paymentMethodId = $pm ? (int) $pm->id : null;
                                    }

                                    PaymentSale::create([
                                        'sale_id' => $sale->id,
                                        'date' => $date,
                                        'montant' => $paidAmount,
                                        // Use Woo order id as idempotency reference
                                        'Ref' => $wooPayRef,
                                        'change' => 0,
                                        'payment_method_id' => $paymentMethodId,
                                        'user_id' => $userId,
                                        'notes' => 'Imported from WooCommerce order #'.((string) ($order['number'] ?? $wooOrderId)).($paymentTitle !== '' ? ' ('.$paymentTitle.')' : ''),
                                        'account_id' => null,
                                    ]);
                                }
                            }

                            // Adjust stock only for completed-like orders
                            // Adjust stock for completed-like orders (treat soft-deleted as new import)
                            if ($saleStatut === 'completed') {
                                foreach ($stockAdjustments as $adj) {
                                    $pw = product_warehouse::where('deleted_at', '=', null)
                                        ->where('warehouse_id', $warehouseId)
                                        ->where('product_id', $adj['product_id']);
                                    if ($adj['product_variant_id']) {
                                        $pw->where('product_variant_id', $adj['product_variant_id']);
                                    }
                                    $pw = $pw->first();

                                    $unit = $adj['unit'];
                                    if ($pw && $unit) {
                                        // Locked + logged; an order already taken on WooCommerce is never refused here.
                                        $stockService = app(\App\Services\StockService::class);
                                        $stockService->move((int) $warehouseId, (int) $adj['product_id'], $adj['product_variant_id'] ? (int) $adj['product_variant_id'] : null,
                                            -$stockService->toBaseUnits((float) $adj['qty'], $unit), 'woocommerce_sale', (int) $sale->id,
                                            ['allow_negative' => true, 'reason' => 'WooCommerce order import']);
                                    }
                                }
                            }

                            $created++;
                        }, 3);
                    } catch (\Throwable $e) {
                        $errors++;
                        $this->log('orders.pull', 'error', 'Failed to import order: '.$e->getMessage(), [
                            'woocommerce_order_id' => $order['id'] ?? null,
                        ]);
                    }
                }

                if (count($orders) < $perPage) {
                    break;
                }
                $page++;
            }
        } catch (\Throwable $e) {
            $errors++;
            $this->log('orders.pull', 'error', 'Fatal error during orders pull: '.$e->getMessage(), []);
        }

        if ($progress) {
            $progress(['stage' => 'completed', 'processed' => $processed, 'created' => $created, 'skipped' => $skipped, 'errors' => $errors]);
        }

        return ['ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors, 'processed' => $processed];
    }

    /**
     * Pull a single WooCommerce order into Stocky sales (idempotent).
     *
     * This is a focused version of pullOrders() used by the UI per-row sync button.
     */
    public function pullSingleOrder(int $wooOrderId, int $userId, ?int $warehouseId = null): array
    {
        if ($wooOrderId <= 0) {
            return ['ok' => false, 'error' => 'Invalid WooCommerce order id'];
        }

        // Pick default warehouse if not provided (same as pullOrders)
        if (!$warehouseId || $warehouseId <= 0) {
            $settings = Setting::whereNull('deleted_at')->first();
            $candidate = $settings ? (int) ($settings->warehouse_id ?? 0) : 0;
            $warehouseId = $candidate > 0 && Warehouse::where('id', $candidate)->whereNull('deleted_at')->exists()
                ? $candidate
                : (int) (Warehouse::whereNull('deleted_at')->min('id') ?? 0);
        }
        if (!$warehouseId || $warehouseId <= 0) {
            return ['ok' => false, 'error' => 'No warehouse configured for order import'];
        }

        // Idempotency:
        // - If an active sale exists => update STATUS ONLY (do not re-import lines/payments/stock).
        // - If a sale exists but is soft-deleted => allow inserting a new sale (do NOT restore).
        $existingActiveSale = Sale::whereNull('deleted_at')->where('woocommerce_order_id', $wooOrderId)->first();

        $res = $this->client->getNoRetry('orders/'.$wooOrderId, [], 20, 5);
        if (!$res->successful()) {
            return ['ok' => false, 'error' => 'Failed to fetch WooCommerce order', 'status' => $res->status(), 'body' => $res->body()];
        }

        $order = $res->json();
        if (!is_array($order)) {
            return ['ok' => false, 'error' => 'Invalid response from WooCommerce'];
        }

        try {
            $wooOrderId = (int) ($order['id'] ?? 0);
            if ($wooOrderId <= 0) {
                return ['ok' => false, 'error' => 'Invalid WooCommerce order payload'];
            }

            $wooStatus = (string) ($order['status'] ?? '');

            // If already imported, update status only and exit. If the new Woo
            // status is a reversal (cancelled/refunded/failed), reverse the
            // imported sale instead.
            if ($existingActiveSale) {
                if ($this->isWooReversalStatus($wooStatus)) {
                    $this->reverseImportedSale($existingActiveSale, 'woo status changed to '.$wooStatus, $wooStatus);
                    return ['ok' => true, 'created' => 0, 'updated' => 1, 'skipped' => 0, 'errors' => 0, 'processed' => 1, 'reversed' => true];
                }
                $existingActiveSale->statut = $this->mapWooOrderStatusToStockyStatut($wooStatus);
                $existingActiveSale->woocommerce_order_status = $wooStatus;
                $existingActiveSale->woocommerce_order_number = (string) ($order['number'] ?? $existingActiveSale->woocommerce_order_number ?? '');
                $existingActiveSale->save();

                return ['ok' => true, 'created' => 0, 'updated' => 1, 'skipped' => 0, 'errors' => 0, 'processed' => 1, 'already_imported' => true];
            }

            // Skip new orders that are in a non-sale status.
            if ($this->isWooReversalStatus($wooStatus)) {
                $this->log('orders.pull', 'info', 'Skipped order: non-sale Woo status', [
                    'woocommerce_order_id' => $wooOrderId,
                    'woo_status' => $wooStatus,
                ]);
                return ['ok' => true, 'created' => 0, 'updated' => 0, 'skipped' => 1, 'errors' => 0, 'processed' => 1, 'skipped_reason' => 'non_sale_status'];
            }

            // Resolve client: prefer woocommerce_id -> fallback to email -> else default client (if configured)
            $wooCustomerId = (int) ($order['customer_id'] ?? 0);
            $billing = $order['billing'] ?? [];
            $billingEmail = is_array($billing) ? trim((string) ($billing['email'] ?? '')) : '';
            $normalizedEmail = $this->normalizeEmail($billingEmail);

            $client = null;
            if ($wooCustomerId > 0) {
                $client = PosClient::whereNull('deleted_at')->where('woocommerce_id', $wooCustomerId)->first();
            }
            if (!$client && $normalizedEmail !== '') {
                $client = PosClient::whereNull('deleted_at')
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                    ->first();
            }
            if (!$client) {
                $settings = Setting::whereNull('deleted_at')->with('Client')->first();
                $defaultClientId = $settings ? (int) ($settings->client_id ?? 0) : 0;
                if ($defaultClientId > 0) {
                    $client = PosClient::whereNull('deleted_at')->find($defaultClientId);
                }
            }

            // If no client and we have an email, create one (only if unique)
            if (!$client && $normalizedEmail !== '') {
                $validator = Validator::make(
                    ['email' => $billingEmail],
                    ['email' => ['required', 'email', Rule::unique('clients', 'email')->whereNull('deleted_at')]]
                );
                if ($validator->fails()) {
                    return ['ok' => false, 'error' => 'Order customer email conflicts with existing client: '.$validator->errors()->first('email')];
                }

                $maxCode = PosClient::max('code') ?? 0;
                $newCode = $maxCode + 1;

                $clientName = '';
                if (is_array($billing)) {
                    $fn = trim((string) ($billing['first_name'] ?? ''));
                    $ln = trim((string) ($billing['last_name'] ?? ''));
                    $clientName = trim($fn.' '.$ln);
                }
                if ($clientName === '') {
                    $clientName = $billingEmail;
                }

                $client = PosClient::create([
                    'name' => $clientName,
                    'code' => $newCode,
                    'email' => $billingEmail,
                    'phone' => is_array($billing) ? ((string) ($billing['phone'] ?? '')) : '',
                    'adresse' => is_array($billing) ? $this->joinAddressLines((string) ($billing['address_1'] ?? ''), (string) ($billing['address_2'] ?? '')) : '',
                    'city' => is_array($billing) ? ((string) ($billing['city'] ?? '')) : '',
                    'state' => is_array($billing) ? $this->resolveWooStateName((string) ($billing['state'] ?? ''), (string) ($billing['country'] ?? '')) : '',
                    'zip' => is_array($billing) ? ((string) ($billing['postcode'] ?? '')) : '',
                    'country' => is_array($billing) ? $this->resolveWooCountryName((string) ($billing['country'] ?? '')) : '',
                    'woocommerce_id' => $wooCustomerId > 0 ? $wooCustomerId : null,
                ]);
            }

            if (!$client) {
                return ['ok' => false, 'error' => 'Could not resolve order customer'];
            }

            $status = (string) ($order['status'] ?? '');
            $dateCreated = (string) ($order['date_created'] ?? $order['date_created_gmt'] ?? '');
            $date = $dateCreated !== '' ? substr($dateCreated, 0, 10) : now()->toDateString();
            $time = $dateCreated !== '' ? substr(str_replace('T', ' ', $dateCreated), 11, 8) : now()->toTimeString();

            $grandTotal = (float) ($order['total'] ?? 0);
            $taxNet = (float) ($order['total_tax'] ?? 0);
            $shipping = (float) ($order['shipping_total'] ?? 0);
            $discount = (float) ($order['discount_total'] ?? 0);

            $payment = $this->computePaymentFromWooOrder($order, $grandTotal);
            $paidAmount = $payment['paid_amount'];
            $paymentStatut = $payment['payment_statut'];

            $saleStatut = $this->mapWooOrderStatusToStockyStatut($status);
            $ref = 'WO-'.$wooOrderId;
            $notes = $this->composeSaleNotesFromWooOrder($order, $wooOrderId);

            $lineItems = $order['line_items'] ?? [];
            if (!is_array($lineItems) || empty($lineItems)) {
                return ['ok' => false, 'error' => 'Order has no line items'];
            }

            $detailRows = [];
            $stockAdjustments = [];

            foreach ($lineItems as $li) {
                if (!is_array($li)) continue;
                $qty = (float) ($li['quantity'] ?? 0);
                if ($qty <= 0) continue;

                $wooProductId = (int) ($li['product_id'] ?? 0);
                $wooVariationId = (int) ($li['variation_id'] ?? 0);
                $sku = trim((string) ($li['sku'] ?? ''));

                $resolved = $this->resolveLineItemMapping($wooProductId, $wooVariationId, $sku);
                $product = $resolved['product'];
                $variant = $resolved['variant'];

                if (!$product) {
                    return ['ok' => false, 'error' => 'Order contains unmapped products'];
                }

                $unitId = (int) ($product->unit_sale_id ?? 0);
                $unit = $unitId > 0 ? Unit::find($unitId) : null;

                $price = (float) ($li['price'] ?? 0);
                if ($price <= 0) {
                    $subtotal = (float) ($li['subtotal'] ?? $li['total'] ?? 0);
                    $price = $qty > 0 ? ($subtotal / $qty) : 0;
                }
                $lineTotal = (float) ($li['total'] ?? $li['subtotal'] ?? 0);

                $detailRows[] = [
                    'date' => $date,
                    'sale_id' => 0,
                    'sale_unit_id' => $unitId > 0 ? $unitId : null,
                    'quantity' => $qty,
                    'price' => $price,
                    'TaxNet' => 0,
                    'tax_method' => '1',
                    'discount' => 0,
                    'discount_method' => '1',
                    'product_id' => (int) $product->id,
                    'product_variant_id' => $variant ? (int) $variant->id : null,
                    'total' => $lineTotal,
                    'price_type' => 'retail',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $stockAdjustments[] = [
                    'product_id' => (int) $product->id,
                    'product_variant_id' => $variant ? (int) $variant->id : null,
                    'unit' => $unit,
                    'qty' => $qty,
                ];
            }

            DB::transaction(function () use (
                $wooOrderId,
                $order,
                $warehouseId,
                $userId,
                $date,
                $time,
                $ref,
                $client,
                $grandTotal,
                $taxNet,
                $discount,
                $shipping,
                $paidAmount,
                $paymentStatut,
                $saleStatut,
                $notes,
                &$detailRows,
                $stockAdjustments
            ) {
                $saleAttrs = [
                    'date' => $date,
                    'time' => $time,
                    'Ref' => $ref,
                    'is_pos' => 0,
                    'client_id' => (int) $client->id,
                    'warehouse_id' => (int) $warehouseId,
                    'user_id' => (int) $userId,
                    'GrandTotal' => $grandTotal,
                    'TaxNet' => $taxNet,
                    'tax_rate' => 0,
                    'discount' => $discount,
                    'discount_Method' => '2',
                    'shipping' => $shipping,
                    'statut' => $saleStatut,
                    'payment_statut' => $paymentStatut,
                    'paid_amount' => $paidAmount,
                    'notes' => $notes,
                    'woocommerce_order_id' => $wooOrderId,
                    'woocommerce_order_number' => (string) ($order['number'] ?? ''),
                    'woocommerce_order_status' => (string) ($order['status'] ?? ''),
                ];

                // Ensure idempotency inside transaction too (active only).
                if (Sale::whereNull('deleted_at')->where('woocommerce_order_id', $wooOrderId)->exists()) {
                    return;
                }

                $sale = Sale::create($saleAttrs);

                foreach ($detailRows as &$r) {
                    $r['sale_id'] = (int) $sale->id;
                }
                unset($r);

                DB::table('sale_details')->insert($detailRows);

                // Create a payment_sales record for paid Woo orders (idempotent per sale)
                if ($paidAmount > 0) {
                    // Prefix with WO- so the Ref doesn't collide with manually-created
                    // payments whose Ref happens to be the same numeric string.
                    $wooPayRef = 'WO-'.$wooOrderId;
                    $activePaymentForSale = PaymentSale::whereNull('deleted_at')
                        ->where('sale_id', $sale->id)
                        ->orderByDesc('id')
                        ->first();
                    $activePaymentByRef = PaymentSale::whereNull('deleted_at')->where('Ref', $wooPayRef)->first();

                    if ($activePaymentForSale) {
                        $activePaymentForSale->Ref = $wooPayRef;
                        $activePaymentForSale->date = $date;
                        $activePaymentForSale->montant = $paidAmount;
                        $activePaymentForSale->account_id = null;
                        $activePaymentForSale->save();
                    } elseif ($activePaymentByRef) {
                        $activePaymentByRef->sale_id = $sale->id;
                        $activePaymentByRef->date = $date;
                        $activePaymentByRef->montant = $paidAmount;
                        $activePaymentByRef->account_id = null;
                        $activePaymentByRef->save();
                    } else {
                        $paymentTitle = trim((string) ($order['payment_method_title'] ?? $order['payment_method'] ?? ''));
                        $paymentMethodId = null;
                        if ($paymentTitle !== '') {
                            $pm = PaymentMethod::where('name', $paymentTitle)->first();
                            if ($pm) {
                                $paymentMethodId = (int) $pm->id;
                            }
                        }
                        if (!$paymentMethodId) {
                            $pm = PaymentMethod::orderBy('id')->first();
                            $paymentMethodId = $pm ? (int) $pm->id : null;
                        }

                        PaymentSale::create([
                            'sale_id' => $sale->id,
                            'date' => $date,
                            'montant' => $paidAmount,
                            // Use Woo order id as idempotency reference
                            'Ref' => $wooPayRef,
                            'change' => 0,
                            'payment_method_id' => $paymentMethodId,
                            'user_id' => $userId,
                            'notes' => 'Imported from WooCommerce order #'.((string) ($order['number'] ?? $wooOrderId)).($paymentTitle !== '' ? ' ('.$paymentTitle.')' : ''),
                            'account_id' => null,
                        ]);
                    }
                }

                // Adjust stock for completed-like orders (treat soft-deleted as new import)
                if ($saleStatut === 'completed') {
                    foreach ($stockAdjustments as $adj) {
                        $pw = product_warehouse::where('deleted_at', '=', null)
                            ->where('warehouse_id', $warehouseId)
                            ->where('product_id', $adj['product_id']);
                        if ($adj['product_variant_id']) {
                            $pw->where('product_variant_id', $adj['product_variant_id']);
                        }
                        $pw = $pw->first();

                        $unit = $adj['unit'];
                        if ($pw && $unit) {
                            // Locked + logged; an order already taken on WooCommerce is never refused here.
                            $stockService = app(\App\Services\StockService::class);
                            $stockService->move((int) $warehouseId, (int) $adj['product_id'], $adj['product_variant_id'] ? (int) $adj['product_variant_id'] : null,
                                -$stockService->toBaseUnits((float) $adj['qty'], $unit), 'woocommerce_sale', (int) $sale->id,
                                ['allow_negative' => true, 'reason' => 'WooCommerce order import']);
                        }
                    }
                }
            }, 3);

            return ['ok' => true, 'created' => 1, 'skipped' => 0, 'errors' => 0, 'processed' => 1];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------------
    // Orders (Woo -> POS)
    // ---------------------------------------------------------------------
    public function syncOrders(?callable $progress = null): array
    {
        $imported = 0;
        $errors = 0;
        $page = 1;
        $perPage = 25;

        while (true) {
            $res = $this->client->getNoRetry('orders', [
                'page' => $page,
                'per_page' => $perPage,
                'status' => 'any',
            ], 20, 5);

            if (!$res->successful()) {
                break;
            }

            $orders = $res->json();
            if (empty($orders) || !is_array($orders)) {
                break;
            }

            foreach ($orders as $o) {
                try {
                    DB::transaction(function () use ($o) {
                        $sale = new Sale;
                        $sale->date = now()->toDateString();
                        $sale->time = now()->format('H:i');
                        $sale->Ref = 'WC-'.($o['id'] ?? '');
                        $sale->client_id = optional(\App\Models\Client::first())->id ?? 1;
                        $sale->warehouse_id = optional(\App\Models\Warehouse::first())->id ?? 1;
                        $sale->user_id = auth()->id() ?? 1;
                        $sale->is_pos = 0;
                        $sale->statut = 'completed';
                        $sale->payment_statut = 'paid';
                        $sale->GrandTotal = (float) ($o['total'] ?? 0);
                        $sale->discount = 0;
                        $sale->shipping = (float) ($o['shipping_total'] ?? 0);
                        $sale->save();

                        foreach (($o['line_items'] ?? []) as $item) {
                            $code = (string) ($item['sku'] ?? ('WC-'.($item['product_id'] ?? '')));
                            $product = Product::where('code', $code)->first();
                            if (!$product) {
                                continue;
                            }

                            $detail = new SaleDetail;
                            $detail->sale_id = $sale->id;
                            $detail->product_id = $product->id;
                            $detail->quantity = (float) ($item['quantity'] ?? 1);
                            $detail->price = isset($item['price']) ? (float) $item['price'] : (float) ($product->price ?? 0);
                            $detail->total = round($detail->price * $detail->quantity, 2);
                            $detail->tax_method = '1';
                            $detail->discount = 0;
                            $detail->TaxNet = 0;
                            $detail->save();
                        }
                    }, 3);

                    $imported++;
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('orders.sync', 'error', $e->getMessage(), ['order' => $o]);
                }
            }

            if ($progress) {
                $progress(['page' => $page, 'imported' => $imported]);
            }

            if (count($orders) < $perPage) {
                break;
            }

            $page++;
        }

        $this->log('orders.sync', 'info', 'Orders sync completed', ['imported' => $imported, 'errors' => $errors]);

        return ['imported' => $imported, 'errors' => $errors];
    }

    // ---------------------------------------------------------------------
    // Order line item -> local Product/Variant resolution
    // ---------------------------------------------------------------------
    /**
     * Resolve a Woo order line item (product_id, variation_id, sku) to a local
     * Stocky Product (and optional ProductVariant). Used by both bulk and
     * single-order pull paths so the lookup logic stays in one place.
     *
     * Returns ['product' => Product|null, 'variant' => ProductVariant|null].
     * If product is null the caller should treat the line as unmapped.
     *
     * Lookup order:
     *   1. ProductVariant by woocommerce_variation_id (with parent product
     *      cross-check against woo product_id, soft-deleted excluded).
     *   2. Product by woocommerce_id (soft-deleted excluded).
     *   3. SKU fallback: ProductVariant.code first (variation SKUs in Woo are
     *      stored on the variation, not the parent), then Product.code. Only
     *      matches when exactly one row matches — ambiguous matches return null.
     */
    private function resolveLineItemMapping(int $wooProductId, int $wooVariationId, string $sku): array
    {
        $product = null;
        $variant = null;

        if ($wooVariationId > 0) {
            $candidate = ProductVariant::where('woocommerce_variation_id', $wooVariationId)
                ->whereNull('deleted_at')
                ->first();
            if ($candidate) {
                $candidateProduct = Product::where('id', $candidate->product_id)
                    ->whereNull('deleted_at')
                    ->first();
                // Sanity check: the variant's parent must agree with the line
                // item's woo product_id. If they disagree the mapping is stale
                // (e.g. a Woo product was deleted and its ID was reused).
                if ($candidateProduct
                    && ($wooProductId <= 0
                        || (int) $candidateProduct->woocommerce_id === $wooProductId)) {
                    $variant = $candidate;
                    $product = $candidateProduct;
                }
            }
        }

        if (!$product && $wooProductId > 0) {
            $product = Product::where('woocommerce_id', $wooProductId)
                ->whereNull('deleted_at')
                ->first();
        }

        if (!$product && $sku !== '') {
            // Try variant SKU first — Woo stores variation SKUs on the variation,
            // and resolving at the variant level lets us decrement the right
            // stock row instead of the parent.
            $variantHits = ProductVariant::where('product_variants.code', $sku)
                ->whereNull('product_variants.deleted_at')
                ->whereExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('products')
                        ->whereColumn('products.id', 'product_variants.product_id')
                        ->whereNull('products.deleted_at');
                })
                ->limit(2)
                ->get();

            if ($variantHits->count() === 1) {
                $variant = $variantHits->first();
                $product = Product::where('id', $variant->product_id)
                    ->whereNull('deleted_at')
                    ->first();
            } elseif ($variantHits->count() === 0) {
                // No variant match — try parent product code, but only if the
                // match is unambiguous.
                $productHits = Product::where('code', $sku)
                    ->whereNull('deleted_at')
                    ->limit(2)
                    ->get();
                if ($productHits->count() === 1) {
                    $product = $productHits->first();
                }
            }
        }

        return ['product' => $product, 'variant' => $variant];
    }
}
