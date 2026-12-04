<?php

namespace App\Services\AccountingV2;

use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * NEW FEATURE - SAFE ADDITION
 *
 * Generates double-entry journal entries without modifying legacy modules.
 * All writes are to new acc_* tables only.
 */
class AccountingHelper
{
    /* ------------------------------------------------------------------
     | Documents: sale, sale return, purchase, purchase return, expense.
     |
     | A document is always posted whole from its current database state.
     | An edit reverses everything posted for it and posts it again; a
     | delete only reverses (reversal nets what was posted, so repeating it
     | is harmless). Posting waits for the surrounding transaction to
     | commit: the header row is saved, and its event fires, before its
     | detail lines exist, and COGS needs the lines.
     * ------------------------------------------------------------------ */

    /** Chart-of-accounts codes used by automatic posting (created on demand). */
    public const ACCOUNTS = [
        'cash' => ['1000-CASH', 'Cash', 'asset'],
        'ar' => ['1100-AR', 'Accounts Receivable', 'asset'],
        'inventory' => ['1200-INV', 'Inventory', 'asset'],
        'vat_in' => ['1300-VAT-IN', 'VAT Recoverable', 'asset'],
        'ap' => ['2100-AP', 'Accounts Payable', 'liability'],
        'vat_out' => ['2200-VAT-OUT', 'VAT Payable', 'liability'],
        'revenue' => ['4000-REV', 'Sales Revenue', 'income'],
        'returns' => ['4010-RET', 'Sales Returns', 'income'],
        'shipping_income' => ['4020-SHIP', 'Shipping Income', 'income'],
        'cogs' => ['5100-COGS', 'Cost of Goods Sold', 'expense'],
        'expense' => ['EXP', 'Expenses', 'expense'],
    ];

    public static function fromSale($sale): void
    {
        self::afterCommit(fn () => self::postSale((int) ($sale->id ?? 0)));
    }

    public static function fromSaleAdjustment($sale): void
    {
        self::afterCommit(fn () => self::repost('sale', (int) ($sale->id ?? 0), fn ($id) => self::postSale($id)));
    }

    public static function reverseSale($sale): void
    {
        self::afterCommit(fn () => self::reverseByReference('sale', (int) ($sale->id ?? 0), 'Reverse Sale #'.($sale->Ref ?? $sale->id ?? '')));
    }

    public static function fromSaleReturn($saleReturn): void
    {
        self::afterCommit(fn () => self::postSaleReturn((int) ($saleReturn->id ?? 0)));
    }

    public static function fromSaleReturnAdjustment($saleReturn): void
    {
        self::afterCommit(fn () => self::repost('sale_return', (int) ($saleReturn->id ?? 0), fn ($id) => self::postSaleReturn($id)));
    }

    public static function reverseSaleReturn($saleReturn): void
    {
        self::afterCommit(fn () => self::reverseByReference('sale_return', (int) ($saleReturn->id ?? 0), 'Reverse Sale Return #'.($saleReturn->Ref ?? $saleReturn->id ?? '')));
    }

    public static function fromPurchase($purchase): void
    {
        self::afterCommit(fn () => self::postPurchase((int) ($purchase->id ?? 0)));
    }

    public static function fromPurchaseAdjustment($purchase): void
    {
        self::afterCommit(fn () => self::repost('purchase', (int) ($purchase->id ?? 0), fn ($id) => self::postPurchase($id)));
    }

    public static function reversePurchase($purchase): void
    {
        self::afterCommit(fn () => self::reverseByReference('purchase', (int) ($purchase->id ?? 0), 'Reverse Purchase #'.($purchase->Ref ?? $purchase->id ?? '')));
    }

    public static function fromPurchaseReturn($purchaseReturn): void
    {
        self::afterCommit(fn () => self::postPurchaseReturn((int) ($purchaseReturn->id ?? 0)));
    }

    public static function fromPurchaseReturnAdjustment($purchaseReturn): void
    {
        self::afterCommit(fn () => self::repost('purchase_return', (int) ($purchaseReturn->id ?? 0), fn ($id) => self::postPurchaseReturn($id)));
    }

    public static function reversePurchaseReturn($purchaseReturn): void
    {
        self::afterCommit(fn () => self::reverseByReference('purchase_return', (int) ($purchaseReturn->id ?? 0), 'Reverse Purchase Return #'.($purchaseReturn->Ref ?? $purchaseReturn->id ?? '')));
    }

    public static function fromExpense($expense): void
    {
        self::afterCommit(fn () => self::postExpense((int) ($expense->id ?? 0)));
    }

    public static function fromExpenseAdjustment($expense): void
    {
        self::afterCommit(fn () => self::repost('expense', (int) ($expense->id ?? 0), fn ($id) => self::postExpense($id)));
    }

    public static function reverseExpense($expense): void
    {
        self::afterCommit(fn () => self::reverseByReference('expense', (int) ($expense->id ?? 0), 'Reverse Expense #'.($expense->id ?? '')));
    }

    /**
     * Completed sale: Dr A/R (GrandTotal); Cr revenue (net of VAT and shipping),
     * Cr VAT payable, Cr shipping income; Dr COGS / Cr inventory at cost.
     */
    public static function postSale(int $saleId): void
    {
        self::safe(function () use ($saleId) {
            $sale = DB::table('sales')->where('id', $saleId)->first();
            if (! $sale || $sale->deleted_at !== null || $sale->statut !== 'completed') {
                return;
            }
            [$grand, $tax, $ship] = self::totals($sale);
            if ($grand <= 0) {
                return;
            }
            $cost = self::costOfLines('sale_details', 'sale_id', $saleId);
            self::createBalancedEntry([
                'journal' => self::journal($sale->date, 'Sale #'.($sale->Ref ?? $saleId), 'sale', $saleId),
                'lines' => array_merge(
                    [self::dr('ar', $grand, 'Accounts Receivable'), self::cr('revenue', $grand - $tax - $ship, 'Sales Revenue (net)')],
                    $tax != 0.0 ? [self::cr('vat_out', $tax, 'VAT Payable')] : [],
                    $ship != 0.0 ? [self::cr('shipping_income', $ship, 'Shipping')] : [],
                    $cost > 0 ? [self::dr('cogs', $cost, 'Cost of Goods Sold'), self::cr('inventory', $cost, 'Inventory relief')] : [],
                ),
            ]);
        });
    }

    /** Received sale return: mirror of a sale, and the goods go back into inventory at cost. */
    public static function postSaleReturn(int $returnId): void
    {
        self::safe(function () use ($returnId) {
            $return = DB::table('sale_returns')->where('id', $returnId)->first();
            if (! $return || $return->deleted_at !== null || $return->statut !== 'received') {
                return;
            }
            [$grand, $tax, $ship] = self::totals($return);
            if ($grand <= 0) {
                return;
            }
            $cost = self::costOfLines('sale_return_details', 'sale_return_id', $returnId);
            self::createBalancedEntry([
                'journal' => self::journal($return->date, 'Sale Return #'.($return->Ref ?? $returnId), 'sale_return', $returnId),
                'lines' => array_merge(
                    [self::dr('returns', $grand - $tax - $ship, 'Sales Return (net)'), self::cr('ar', $grand, 'Reduce A/R')],
                    $tax != 0.0 ? [self::dr('vat_out', $tax, 'VAT Payable reversed')] : [],
                    $ship != 0.0 ? [self::dr('shipping_income', $ship, 'Shipping reversed')] : [],
                    $cost > 0 ? [self::dr('inventory', $cost, 'Back to inventory'), self::cr('cogs', $cost, 'COGS reversed')] : [],
                ),
            ]);
        });
    }

    /** Received purchase: Dr inventory (net of VAT), Dr VAT recoverable; Cr A/P. */
    public static function postPurchase(int $purchaseId): void
    {
        self::safe(function () use ($purchaseId) {
            $purchase = DB::table('purchases')->where('id', $purchaseId)->first();
            if (! $purchase || $purchase->deleted_at !== null || $purchase->statut !== 'received') {
                return;
            }
            [$grand, $tax] = self::totals($purchase);
            if ($grand <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => self::journal($purchase->date, 'Purchase #'.($purchase->Ref ?? $purchaseId), 'purchase', $purchaseId),
                'lines' => array_merge(
                    [self::dr('inventory', $grand - $tax, 'Inventory'), self::cr('ap', $grand, 'Accounts Payable')],
                    $tax != 0.0 ? [self::dr('vat_in', $tax, 'VAT Recoverable')] : [],
                ),
            ]);
        });
    }

    /** Completed purchase return: Dr A/P; Cr inventory (net of VAT), Cr VAT recoverable. */
    public static function postPurchaseReturn(int $returnId): void
    {
        self::safe(function () use ($returnId) {
            $return = DB::table('purchase_returns')->where('id', $returnId)->first();
            if (! $return || $return->deleted_at !== null || $return->statut !== 'completed') {
                return;
            }
            [$grand, $tax] = self::totals($return);
            if ($grand <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => self::journal($return->date, 'Purchase Return #'.($return->Ref ?? $returnId), 'purchase_return', $returnId),
                'lines' => array_merge(
                    [self::dr('ap', $grand, 'Reduce A/P'), self::cr('inventory', $grand - $tax, 'Inventory out')],
                    $tax != 0.0 ? [self::cr('vat_in', $tax, 'VAT Recoverable reversed')] : [],
                ),
            ]);
        });
    }

    /** Expense: Dr expenses; Cr the paying account (or Cash when none was chosen). */
    public static function postExpense(int $expenseId): void
    {
        self::safe(function () use ($expenseId) {
            $expense = DB::table('expenses')->where('id', $expenseId)->first();
            if (! $expense || $expense->deleted_at !== null) {
                return;
            }
            $amount = round((float) $expense->amount, 2);
            if ($amount <= 0) {
                return;
            }
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($expense->account_id) ?: self::coa('cash');
            self::createBalancedEntry([
                'journal' => self::journal($expense->date, 'Expense #'.($expense->Ref ?? $expenseId), 'expense', $expenseId),
                'lines' => [
                    self::dr('expense', $amount, 'Expense'),
                    ['coa_id' => $cashCoaId, 'debit' => 0, 'credit' => $amount, 'memo' => 'Cash'],
                ],
            ]);
        });
    }

    /** Edit: take back everything posted for the document, then post it as it is now. */
    protected static function repost(string $referenceType, int $id, callable $post): void
    {
        self::reverseByReference($referenceType, $id, 'Re-post '.$referenceType.' #'.$id);
        $post($id);
    }

    /** Run after the surrounding transaction commits (immediately when there is none). */
    protected static function afterCommit(callable $fn): void
    {
        self::safe(fn () => DB::afterCommit(fn () => self::safe($fn)));
    }

    /** [GrandTotal, TaxNet, shipping] rounded to 2 decimals. */
    protected static function totals(object $document): array
    {
        return [round((float) $document->GrandTotal, 2), round((float) ($document->TaxNet ?? 0), 2), round((float) ($document->shipping ?? 0), 2)];
    }

    /** Cost of a document's lines: quantity × variant cost (else product cost); services carry none. */
    protected static function costOfLines(string $table, string $foreignKey, int $id): float
    {
        return round((float) DB::table("$table as d")
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'd.product_variant_id')
            ->where("d.$foreignKey", $id)
            ->where('p.type', '!=', 'is_service')
            ->sum(DB::raw('d.quantity * COALESCE(NULLIF(v.cost, 0), p.cost, 0)')), 2);
    }

    protected static function journal($date, string $description, string $type, int $id): array
    {
        return ['date' => self::dateFrom($date), 'description' => $description, 'reference_type' => $type, 'reference_id' => $id];
    }

    public static function coa(string $key): int
    {
        [$code, $name, $type] = self::ACCOUNTS[$key];

        return self::getOrCreateCoa($code, $name, $type);
    }

    /** A debit line; a negative amount becomes a credit. */
    protected static function dr(string $key, float $amount, string $memo): array
    {
        $amount = round($amount, 2);

        return ['coa_id' => self::coa($key), 'debit' => max($amount, 0), 'credit' => max(-$amount, 0), 'memo' => $memo];
    }

    /** A credit line; a negative amount becomes a debit. */
    protected static function cr(string $key, float $amount, string $memo): array
    {
        $amount = round($amount, 2);

        return ['coa_id' => self::coa($key), 'debit' => max(-$amount, 0), 'credit' => max($amount, 0), 'memo' => $memo];
    }

    protected static function reverseByReference(string $referenceType, int $referenceId, string $desc): void
    {
        self::safe(function () use ($referenceType, $referenceId, $desc) {
            if (! Schema::hasTable('acc_journal_entries') || ! Schema::hasTable('acc_journal_entry_lines')) {
                return;
            }
            $groups = DB::table('acc_journal_entries as j')
                ->join('acc_journal_entry_lines as l', 'l.journal_entry_id', '=', 'j.id')
                ->select('l.coa_id', 'l.account_id', DB::raw('SUM(l.debit) as debit'), DB::raw('SUM(l.credit) as credit'))
                ->where('j.status', 'posted')
                ->where('j.reference_type', $referenceType)
                ->where('j.reference_id', $referenceId)
                ->groupBy('l.coa_id', 'l.account_id')
                ->get();
            if ($groups->isEmpty()) {
                return;
            }
            $lines = [];
            foreach ($groups as $g) {
                $net = round((float) $g->debit - (float) $g->credit, 6);
                if (abs($net) <= 0.0001) {
                    continue;
                }
                if ($net > 0) {
                    // previously debit > credit -> now credit net
                    $lines[] = ['coa_id' => $g->coa_id, 'account_id' => $g->account_id, 'debit' => 0, 'credit' => abs($net), 'memo' => 'Reversal'];
                } else {
                    $lines[] = ['coa_id' => $g->coa_id, 'account_id' => $g->account_id, 'debit' => abs($net), 'credit' => 0, 'memo' => 'Reversal'];
                }
            }
            if (empty($lines)) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => Carbon::now()->toDateString(),
                    'description' => $desc,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                ],
                'lines' => $lines,
            ]);
        });
    }

    protected static function getPostedAmount(string $referenceType, int $referenceId): float
    {
        return (float) self::safeReturn(function () use ($referenceType, $referenceId) {
            if (! Schema::hasTable('acc_journal_entries') || ! Schema::hasTable('acc_journal_entry_lines')) {
                return 0.0;
            }
            // Net each account first, then sum the net-debit side. Adjustment
            // entries add equally to raw debit and credit totals, so
            // max(debits, credits) overstates the posted amount after any edit
            // and later deltas would compound the error.
            $rows = DB::table('acc_journal_entries as j')
                ->join('acc_journal_entry_lines as l', 'l.journal_entry_id', '=', 'j.id')
                ->select('l.coa_id', DB::raw('SUM(l.debit) as debits'), DB::raw('SUM(l.credit) as credits'))
                ->where('j.status', 'posted')
                ->where('j.reference_type', $referenceType)
                ->where('j.reference_id', $referenceId)
                ->groupBy('l.coa_id')
                ->get();
            $amount = 0.0;
            foreach ($rows as $row) {
                $net = (float) ($row->debits ?? 0) - (float) ($row->credits ?? 0);
                if ($net > 0) {
                    $amount += $net;
                }
            }

            return $amount;
        }) ?: 0.0;
    }

    public static function fromPaymentSale($payment): void
    {
        self::safe(function () use ($payment) {
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($payment->account_id);
            if (! $cashCoaId) {
                $cashCoaId = self::getOrCreateCoa('1000-CASH', 'Cash', 'asset');
            }
            $arCoaId = self::getOrCreateCoa('1100-AR', 'Accounts Receivable', 'asset');
            $amount = (float) ($payment->montant ?? $payment->amount ?? 0);
            if ($amount <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($payment->date ?? null),
                    'description' => 'Payment Sale #'.($payment->id ?? ''),
                    'reference_type' => 'payment_sale',
                    'reference_id' => $payment->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $cashCoaId,   'debit' => $amount, 'credit' => 0, 'memo' => 'Cash In'],
                    ['coa_id' => $arCoaId,     'debit' => 0,       'credit' => $amount, 'memo' => 'Clear A/R'],
                ],
            ]);
        });
    }

    public static function fromPaymentPurchase($payment): void
    {
        self::safe(function () use ($payment) {
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($payment->account_id);
            if (! $cashCoaId) {
                $cashCoaId = self::getOrCreateCoa('1000-CASH', 'Cash', 'asset');
            }
            $apCoaId = self::getOrCreateCoa('2100-AP', 'Accounts Payable', 'liability');
            $amount = (float) ($payment->montant ?? $payment->amount ?? 0);
            if ($amount <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($payment->date ?? null),
                    'description' => 'Payment Purchase #'.($payment->id ?? ''),
                    'reference_type' => 'payment_purchase',
                    'reference_id' => $payment->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $apCoaId,   'debit' => $amount, 'credit' => 0, 'memo' => 'Reduce A/P'],
                    ['coa_id' => $cashCoaId, 'debit' => 0,       'credit' => $amount, 'memo' => 'Cash Out'],
                ],
            ]);
        });
    }

    /** Nets out what was posted for the payment, so a repeated delete event cannot reverse twice. */
    public static function reversePaymentSale($payment): void
    {
        self::reverseByReference('payment_sale', (int) ($payment->id ?? 0), 'Reversal Payment Sale #'.($payment->id ?? ''));
    }

    public static function reversePaymentPurchase($payment): void
    {
        self::reverseByReference('payment_purchase', (int) ($payment->id ?? 0), 'Reversal Payment Purchase #'.($payment->id ?? ''));
    }

    public static function fromDeposit($deposit): void
    {
        self::safe(function () use ($deposit) {
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($deposit->account_id);
            $equityCoaId = self::getOrCreateCoa(Config::get('accounting_v2.codes.retained_earnings', '3100'), 'Retained Earnings', 'equity');
            $amount = (float) ($deposit->amount ?? 0);
            if ($amount <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($deposit->date ?? null),
                    'description' => 'Deposit #'.($deposit->id ?? ''),
                    'reference_type' => 'deposit',
                    'reference_id' => $deposit->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $cashCoaId,   'debit' => $amount, 'credit' => 0, 'memo' => 'Cash In'],
                    ['coa_id' => $equityCoaId, 'debit' => 0,       'credit' => $amount, 'memo' => 'Equity'],
                ],
            ]);
        });
    }

    public static function fromTransferMoney($transfer): void
    {
        self::safe(function () use ($transfer) {
            $fromCoaId = self::getOrCreateCoaForLegacyAccount($transfer->from_account_id ?? $transfer->account_from_id ?? null);
            $toCoaId = self::getOrCreateCoaForLegacyAccount($transfer->to_account_id ?? $transfer->account_to_id ?? null);
            $amount = (float) ($transfer->amount ?? 0);
            if ($amount <= 0 || ! $fromCoaId || ! $toCoaId) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($transfer->date ?? null),
                    'description' => 'Transfer #'.($transfer->id ?? ''),
                    'reference_type' => 'transfer',
                    'reference_id' => $transfer->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $toCoaId,   'debit' => $amount, 'credit' => 0, 'memo' => 'To'],
                    ['coa_id' => $fromCoaId, 'debit' => 0,      'credit' => $amount, 'memo' => 'From'],
                ],
            ]);
        });
    }

    public static function fromPaymentSaleReturn($payment): void
    {
        self::safe(function () use ($payment) {
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($payment->account_id);
            if (! $cashCoaId) {
                $cashCoaId = self::getOrCreateCoa('1000-CASH', 'Cash', 'asset');
            }
            $arCoaId = self::getOrCreateCoa('1100-AR', 'Accounts Receivable', 'asset');
            $amount = (float) ($payment->montant ?? $payment->amount ?? 0);
            if ($amount <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($payment->date ?? null),
                    'description' => 'Payment Sale Return #'.($payment->id ?? ''),
                    'reference_type' => 'payment_sale_return',
                    'reference_id' => $payment->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $arCoaId,   'debit' => $amount, 'credit' => 0,       'memo' => 'Settle Customer Credit'],
                    ['coa_id' => $cashCoaId, 'debit' => 0,       'credit' => $amount, 'memo' => 'Cash Refunded'],
                ],
            ]);
        });
    }

    public static function reversePaymentSaleReturn($payment): void
    {
        self::reverseByReference('payment_sale_return', (int) ($payment->id ?? 0), 'Reversal Payment Sale Return #'.($payment->id ?? ''));
    }

    public static function fromPaymentPurchaseReturn($payment): void
    {
        self::safe(function () use ($payment) {
            $cashCoaId = self::getOrCreateCoaForLegacyAccount($payment->account_id);
            if (! $cashCoaId) {
                $cashCoaId = self::getOrCreateCoa('1000-CASH', 'Cash', 'asset');
            }
            $apCoaId = self::getOrCreateCoa('2100-AP', 'Accounts Payable', 'liability');
            $amount = (float) ($payment->montant ?? $payment->amount ?? 0);
            if ($amount <= 0) {
                return;
            }
            self::createBalancedEntry([
                'journal' => [
                    'date' => self::dateFrom($payment->date ?? null),
                    'description' => 'Payment Purchase Return #'.($payment->id ?? ''),
                    'reference_type' => 'payment_purchase_return',
                    'reference_id' => $payment->id ?? null,
                ],
                'lines' => [
                    ['coa_id' => $cashCoaId, 'debit' => $amount, 'credit' => 0,       'memo' => 'Cash Received'],
                    ['coa_id' => $apCoaId,   'debit' => 0,       'credit' => $amount, 'memo' => 'Settle Supplier Credit'],
                ],
            ]);
        });
    }

    public static function reversePaymentPurchaseReturn($payment): void
    {
        self::reverseByReference('payment_purchase_return', (int) ($payment->id ?? 0), 'Reversal Payment Purchase Return #'.($payment->id ?? ''));
    }

    /**
     * Opening a shift posts nothing. The float is cash already sitting in the
     * cashier's drawer account (moved there from the treasury by a transfer),
     * so the old Dr Cash / Cr Retained Earnings entry invented equity on every
     * shift and counted the same cash again.
     */
    public static function fromCashRegisterOpening($cashRegister): void
    {
    }

    /**
     * Post a journal entry, never throwing into the business flow: a rejected
     * entry is logged as an error with its reference (see postEntry()).
     */
    public static function createBalancedEntry(array $data): void
    {
        self::safe(fn () => self::postEntry($data));
    }

    /**
     * Validate and insert a journal entry with its lines in one transaction.
     * Every line needs an existing chart account and a non-negative debit or
     * credit (not both); total debits must equal total credits. Throws
     * InvalidArgumentException before anything is written otherwise.
     */
    public static function postEntry(array $data): ?int
    {
        if (! Schema::hasTable('acc_journal_entries') || ! Schema::hasTable('acc_journal_entry_lines')) {
            return null; // not installed yet
        }

        $ref = ($data['journal']['reference_type'] ?? 'manual').'#'.($data['journal']['reference_id'] ?? '-');
        $lines = array_values(array_filter($data['lines'] ?? [], fn ($l) => round((float) ($l['debit'] ?? 0), 2) != 0.0 || round((float) ($l['credit'] ?? 0), 2) != 0.0));
        if (count($lines) < 2) {
            throw new \InvalidArgumentException("[AccountingV2] Journal {$ref} needs at least two non-zero lines.");
        }
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $i => $line) {
            $d = round((float) ($line['debit'] ?? 0), 2);
            $c = round((float) ($line['credit'] ?? 0), 2);
            $coa = (int) ($line['coa_id'] ?? 0);
            if ($d < 0 || $c < 0 || ($d > 0 && $c > 0)) {
                throw new \InvalidArgumentException("[AccountingV2] Journal {$ref} line {$i}: debit {$d} / credit {$c} is not a valid line.");
            }
            if ($coa <= 0 || ! DB::table('acc_chart_of_accounts')->where('id', $coa)->exists()) {
                throw new \InvalidArgumentException("[AccountingV2] Journal {$ref} line {$i}: chart account '".($line['coa_id'] ?? '')."' does not exist.");
            }
            $debit += $d;
            $credit += $c;
        }
        if (abs(round($debit - $credit, 2)) > 0.001) {
            throw new \InvalidArgumentException("[AccountingV2] Journal {$ref} is unbalanced: debit {$debit} ≠ credit {$credit}.");
        }

        return DB::transaction(function () use ($data, $lines) {
            $posted = Config::get('accounting_v2.auto_post_journals', true);
            $journalId = DB::table('acc_journal_entries')->insertGetId([
                'date' => $data['journal']['date'] ?? Carbon::now()->toDateString(),
                'reference_type' => $data['journal']['reference_type'] ?? null,
                'reference_id' => $data['journal']['reference_id'] ?? null,
                'description' => $data['journal']['description'] ?? null,
                'status' => $posted ? 'posted' : 'draft',
                'posted_at' => $posted ? Carbon::now() : null,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
            foreach ($lines as $line) {
                DB::table('acc_journal_entry_lines')->insert([
                    'journal_entry_id' => $journalId,
                    'coa_id' => (int) $line['coa_id'],
                    'account_id' => $line['account_id'] ?? null,
                    'debit' => round((float) ($line['debit'] ?? 0), 2),
                    'credit' => round((float) ($line['credit'] ?? 0), 2),
                    'memo' => $line['memo'] ?? null,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            }

            return $journalId;
        });
    }

    public static function getOrCreateCoaForLegacyAccount($accountId): ?int
    {
        if (! $accountId) {
            return null;
        }

        return self::safeReturn(function () use ($accountId) {
            if (! Schema::hasTable('acc_chart_of_accounts')) {
                return null;
            }
            $existing = DB::table('acc_chart_of_accounts')->where('account_id', $accountId)->first();
            if ($existing) {
                return (int) $existing->id;
            }
            $legacy = DB::table('accounts')->where('id', $accountId)->first();
            $code = '1010-'.(string) $accountId;
            $name = $legacy->account_name ?? ('Account #'.$accountId);

            return DB::table('acc_chart_of_accounts')->insertGetId([
                'account_id' => $accountId,
                'code' => $code,
                'name' => $name,
                'type' => 'asset',
                'parent_id' => null,
                'level' => 1,
                'is_active' => true,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        });
    }

    public static function getOrCreateCoa(string $code, string $name, string $type): int
    {
        return self::safeReturn(function () use ($code, $name, $type) {
            if (! Schema::hasTable('acc_chart_of_accounts')) {
                return 0;
            }
            $existing = DB::table('acc_chart_of_accounts')->where('code', $code)->first();
            if ($existing) {
                return (int) $existing->id;
            }

            return DB::table('acc_chart_of_accounts')->insertGetId([
                'account_id' => null,
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'parent_id' => null,
                'level' => 0,
                'is_active' => true,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        });
    }

    protected static function dateFrom($date): string
    {
        try {
            return $date ? Carbon::parse($date)->toDateString() : Carbon::now()->toDateString();
        } catch (\Throwable $e) {
            return Carbon::now()->toDateString();
        }
    }

    /**
     * Ledger automation must never break a sale or a payment, but a failure is
     * an accounting error someone has to fix: log it at error level with the
     * exception, never swallow it silently.
     */
    protected static function safe(callable $fn): void
    {
        try {
            if (! config('accounting_v2.enabled', true)) {
                return;
            }
            $fn();
        } catch (\Throwable $e) {
            Log::error('[AccountingV2] '.$e->getMessage(), ['exception' => $e]);
        }
    }

    protected static function safeReturn(callable $fn)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::error('[AccountingV2] '.$e->getMessage(), ['exception' => $e]);

            return null;
        }
    }
}
