<?php

namespace App\Providers;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * NEW FEATURE - SAFE ADDITION
 *
 * Modular provider for Advanced Accounting (V2). Registers observers and console commands.
 * Does not modify legacy modules.
 */
class AccountingV2ServiceProvider extends ServiceProvider
{
    public function register()
    {
        // Merge default config
        $this->mergeConfigFrom(
            base_path('config/accounting_v2.php'), 'accounting_v2'
        );

        // Register commands here to avoid touching Console Kernel
        $this->commands([
            \App\Console\Commands\AccountingCloseYear::class,
        ]);
    }

    public function boot()
    {
        if (! Config::get('accounting_v2.enabled', true)) {
            return; // allow disabling without impacting legacy modules
        }

        $this->registerModelObservers();
    }

    protected function registerModelObservers(): void
    {
        // Documents. Most controllers soft-delete with ->update(['deleted_at' => …]),
        // which fires "updated", not "deleted": that change has to dispatch the
        // Deleted event or nothing is ever reversed. A restore re-posts.
        $this->observeDocument(\App\Models\Sale::class, \App\Events\SaleCreated::class, \App\Events\SaleUpdated::class, \App\Events\SaleDeleted::class);
        $this->observeDocument(\App\Models\Purchase::class, \App\Events\PurchaseCreated::class, \App\Events\PurchaseUpdated::class, \App\Events\PurchaseDeleted::class);
        $this->observeDocument(\App\Models\Expense::class, \App\Events\ExpenseCreated::class, \App\Events\ExpenseUpdated::class, \App\Events\ExpenseDeleted::class, ['amount', 'account_id', 'date']);
        $this->observeDocument(\App\Models\SaleReturn::class, \App\Events\SaleReturned::class, \App\Events\SaleReturnUpdated::class, \App\Events\SaleReturnDeleted::class);
        $this->observeDocument(\App\Models\PurchaseReturn::class, \App\Events\PurchaseReturnCreated::class, \App\Events\PurchaseReturnUpdated::class, \App\Events\PurchaseReturnDeleted::class);

        // Payments (SoftDeletes models): ->delete() fires "deleted", ->update(['deleted_at'])
        // fires "updated"; both reverse. Reversal nets what was posted, so both firing is harmless.
        $this->observePayment(\App\Models\PaymentSale::class, \App\Events\PaymentCreated::class, \App\Events\PaymentDeleted::class);
        $this->observePayment(\App\Models\PaymentPurchase::class, \App\Events\PaymentPurchaseCreated::class, \App\Events\PaymentPurchaseDeleted::class);
        $this->observePayment(\App\Models\PaymentSaleReturns::class, \App\Events\PaymentSaleReturnCreated::class, \App\Events\PaymentSaleReturnDeleted::class);
        $this->observePayment(\App\Models\PaymentPurchaseReturns::class, \App\Events\PaymentPurchaseReturnCreated::class, \App\Events\PaymentPurchaseReturnDeleted::class);

        // Kept for webhooks; the ledger posts nothing on shift opening (see AccountingHelper).
        if (class_exists(\App\Models\CashRegister::class)) {
            \App\Models\CashRegister::created(fn ($register) => $this->dispatch(new \App\Events\CashRegisterOpened($register)));
        }
    }

    /** Fields whose change alters what a document posts. */
    private const POSTED_FIELDS = ['GrandTotal', 'TaxNet', 'shipping', 'statut', 'date', 'warehouse_id', 'client_id', 'provider_id'];

    private function observeDocument(string $model, string $created, string $updated, string $deleted, array $fields = self::POSTED_FIELDS): void
    {
        if (! class_exists($model)) {
            return;
        }
        $model::created(fn ($m) => $this->dispatch(new $created($m)));
        $model::updated(function ($m) use ($created, $updated, $deleted, $fields) {
            if ($m->wasChanged('deleted_at')) {
                $this->dispatch($m->deleted_at !== null ? new $deleted($m) : new $created($m));
            } elseif ($m->deleted_at === null && $m->wasChanged($fields)) {
                $this->dispatch(new $updated($m));
            }
        });
        $model::deleted(fn ($m) => $this->dispatch(new $deleted($m)));
    }

    private function observePayment(string $model, string $created, string $deleted): void
    {
        if (! class_exists($model)) {
            return;
        }
        $model::created(fn ($m) => $this->dispatch(new $created($m)));
        $model::updated(function ($m) use ($deleted) {
            if ($m->wasChanged('deleted_at') && $m->deleted_at !== null) {
                $this->dispatch(new $deleted($m));
            }
        });
        $model::deleted(fn ($m) => $this->dispatch(new $deleted($m)));
    }

    /** A failing listener must not break the request, but it is an error, not a warning. */
    private function dispatch(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::error('[AccountingV2] '.class_basename($event).' dispatch failed: '.$e->getMessage(), ['exception' => $e]);
        }
    }
}
