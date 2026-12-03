<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Expense;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors a payout document (payroll payment, commission receipt) as an
 * Expense row so it reaches the P&L. The row only records the cost: the
 * caller moves the account balance exactly once, so this service never
 * touches balances. Call it inside the caller's transaction.
 */
class PayoutExpenseService
{
    public const SALARIES = 'رواتب';

    public const COMMISSIONS = 'عمولات';

    /** Create or update the expense mirroring $sourceType #$sourceId. */
    public function sync(string $sourceType, int $sourceId, string $category, array $attributes): Expense
    {
        $expense = Expense::where('source_type', $sourceType)->where('source_id', $sourceId)
            ->whereNull('deleted_at')->lockForUpdate()->first();
        $userId = (int) ($attributes['user_id'] ?? auth()->id() ?? DB::table('users')->value('id'));
        $values = [
            'date' => $attributes['date'],
            'amount' => round((float) $attributes['amount'], 3),
            'account_id' => $attributes['account_id'] ?? null,
            'payment_method_id' => $attributes['payment_method_id'] ?? null,
            'warehouse_id' => $attributes['warehouse_id'] ?? $this->defaultWarehouseId(),
            'expense_category_id' => $this->categoryId($category, $userId),
            'details' => mb_substr((string) $attributes['details'], 0, 192),
        ];

        if ($expense) {
            $expense->fill($values)->save();

            return $expense;
        }

        $expense = new Expense;
        $expense->forceFill($values + [
            'user_id' => $userId,
            'Ref' => app(\App\Http\Controllers\ExpensesController::class)->getNumberOrder(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
        ])->save();

        return $expense;
    }

    /** Soft-delete the mirrored expense (the source was deleted). */
    public function remove(string $sourceType, int $sourceId): void
    {
        $expense = Expense::where('source_type', $sourceType)->where('source_id', $sourceId)
            ->whereNull('deleted_at')->lockForUpdate()->first();
        if (! $expense) {
            return;
        }
        $expense->forceFill(['deleted_at' => now()])->save();
        \App\Services\AccountingV2\AccountingHelper::reverseExpense($expense);
    }

    /**
     * Company-level costs (salaries, commission payouts) carry no branch of
     * their own: they are booked to the default warehouse from settings, or the
     * first warehouse when none is set.
     */
    public function defaultWarehouseId(): int
    {
        $id = DB::table('settings')->whereNull('deleted_at')->value('warehouse_id');
        if ($id && DB::table('warehouses')->where('id', $id)->whereNull('deleted_at')->exists()) {
            return (int) $id;
        }

        return (int) DB::table('warehouses')->whereNull('deleted_at')->orderBy('id')->value('id');
    }

    private function categoryId(string $name, int $userId): int
    {
        $id = DB::table('expense_categories')->whereNull('deleted_at')->where('name', $name)->value('id');

        return (int) ($id ?? DB::table('expense_categories')->insertGetId([
            'user_id' => $userId, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
