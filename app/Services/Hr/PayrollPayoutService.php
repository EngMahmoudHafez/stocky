<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Account;
use App\Models\Employee;
use App\Models\Payroll;
use App\Services\DocumentSequence;
use App\Services\PayoutExpenseService;
use Illuminate\Support\Facades\DB;

/**
 * The one salary-payment path: a payrolls row, the account moved once
 * (atomic decrement), and the "رواتب" expense mirrored once through
 * PayoutExpenseService. Used by the manual payroll screen and by payroll
 * runs. Call inside the caller's transaction.
 *
 * $cash is what leaves the account; $expense is the salary cost of the
 * month. They differ only when payroll recovers an advance: the advance
 * cash left the account when it was paid (no expense then), so its
 * recovered installment is added to the expense now, never to the cash.
 */
class PayrollPayoutService
{
    public function pay(array $attributes, float $cash, ?float $expense = null): Payroll
    {
        $payroll = Payroll::create([
            'user_id' => $attributes['user_id'],
            'Ref' => $this->nextRef(),
            'date' => $attributes['date'],
            'employee_id' => $attributes['employee_id'],
            'account_id' => $attributes['account_id'] ?? null,
            'amount' => round($cash, 2),
            'payment_method_id' => $attributes['payment_method_id'] ?? null,
            'payment_status' => 'paid',
            'payroll_run_line_id' => $attributes['payroll_run_line_id'] ?? null,
        ]);

        if ($payroll->account_id && $cash > 0) {
            Account::whereKey($payroll->account_id)->decrement('balance', round($cash, 2));
        }

        $this->syncExpense($payroll, $attributes['warehouse_id'] ?? null, $expense ?? $cash);

        return $payroll;
    }

    /** Salaries are a cost: mirror the payment as a "رواتب" expense so it reaches the P&L. */
    public function syncExpense(Payroll $payroll, ?int $warehouseId, float $amount): void
    {
        $employee = Employee::find($payroll->employee_id);
        if ($amount <= 0) {
            app(PayoutExpenseService::class)->remove('payroll', (int) $payroll->id);

            return;
        }
        app(PayoutExpenseService::class)->sync('payroll', (int) $payroll->id, PayoutExpenseService::SALARIES, [
            'date' => $payroll->date,
            'amount' => $amount,
            'account_id' => $payroll->account_id,
            'payment_method_id' => $payroll->payment_method_id,
            'warehouse_id' => $warehouseId,
            'details' => trim('Payroll '.$payroll->Ref.' — '.($employee->username ?? '')),
        ]);
    }

    /**
     * PS_n, continuing the legacy numbering of payrolls. Taken through
     * DocumentSequence (row lock), so two payments at the same moment never
     * get the same number; a GET to getNumberOrder only previews it.
     */
    public function nextRef(): string
    {
        $last = (string) (DB::table('payrolls')->latest('id')->value('Ref') ?? '');
        $head = 'PS';
        $lastNumber = 0;
        if ($last !== '' && preg_match('/^(.*)_(\d+)$/', $last, $m)) {
            $head = $m[1];
            $lastNumber = (int) $m[2];
        }
        $format = fn (int $n) => $head.'_'.$n;
        $taken = fn (int $n) => DB::table('payrolls')->where('Ref', $format($n))->exists();
        $sequence = app(DocumentSequence::class);
        $series = 'payroll:'.$head.'_';

        return $format(DocumentSequence::displayOnly()
            ? $sequence->peek($series, fn () => $lastNumber, $taken)
            : $sequence->next($series, fn () => $lastNumber, $taken));
    }
}
