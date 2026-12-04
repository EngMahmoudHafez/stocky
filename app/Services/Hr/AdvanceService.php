<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeAdvanceRecovery;
use App\Models\User;
use App\Services\CashRegisterService;
use App\Services\DocumentSequence;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employee advances (سلف).
 *
 * Accounting: an advance is a receivable from the employee. Paying it takes
 * the money out of the chosen account (atomic decrement, refused when the
 * balance is short or when the account is an open cashier drawer — drawer
 * cash moves through the cashier treasury screen only) and posts NO expense.
 * Each payroll run recovers installments; the recovered amount becomes part
 * of that month's salary expense (PayrollRunService), so the money is a
 * cost exactly once, in the month it is earned.
 */
class AdvanceService
{
    public function create(User $user, array $data): EmployeeAdvance
    {
        $amount = round((float) $data['amount'], 2);
        [$count, $installment] = $this->plan($amount, $data['installments'] ?? null, $data['installment_amount'] ?? null);
        $date = Carbon::parse($data['date'])->toDateString();
        $startMonth = ! empty($data['start_month'])
            ? Carbon::parse($data['start_month'].(strlen((string) $data['start_month']) === 7 ? '-01' : ''))->startOfMonth()
            : Carbon::parse($date)->addMonthNoOverflow()->startOfMonth();
        $accountId = ! empty($data['account_id']) ? (int) $data['account_id'] : null;

        return DB::transaction(function () use ($user, $data, $amount, $count, $installment, $date, $startMonth, $accountId) {
            Employee::whereNull('deleted_at')->findOrFail((int) $data['employee_id']);
            if ($accountId) {
                app(CashRegisterService::class)->lockGeneralAccounts([$accountId]);
                $balance = (float) Account::whereKey($accountId)->value('balance');
                if ($balance + 0.0001 < $amount) {
                    throw ValidationException::withMessages(['account_id' => __('hr.insufficient_balance')]);
                }
                Account::whereKey($accountId)->decrement('balance', $amount);
            }

            $number = app(DocumentSequence::class)->next('hr_advance', fn () => (int) EmployeeAdvance::count());

            return EmployeeAdvance::create([
                'Ref' => 'ADV-'.$number,
                'employee_id' => (int) $data['employee_id'],
                'date' => $date,
                'amount' => $amount,
                'installments' => $count,
                'installment_amount' => $installment,
                'start_month' => $startMonth->toDateString(),
                'recovered_amount' => 0,
                'status' => 'active',
                'reason' => $data['reason'] ?? null,
                'account_id' => $accountId,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'approved_by' => $user->id,
                'user_id' => $user->id,
            ]);
        }, 3);
    }

    /** Cancel an advance nothing was recovered from yet: the money goes back to its account. */
    public function cancel(int $advanceId): void
    {
        DB::transaction(function () use ($advanceId) {
            $advance = EmployeeAdvance::lockForUpdate()->findOrFail($advanceId);
            if ($advance->status === 'cancelled') {
                return;
            }
            if ($advance->recovered_amount > 0 || EmployeeAdvanceRecovery::where('employee_advance_id', $advance->id)->exists()) {
                throw ValidationException::withMessages(['advance' => __('hr.advance_has_recoveries')]);
            }
            if ($advance->account_id) {
                app(CashRegisterService::class)->lockGeneralAccounts([$advance->account_id]);
                Account::whereKey($advance->account_id)->increment('balance', $advance->amount);
            }
            $advance->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }, 3);
    }

    /**
     * Installments due in $month per active advance: [advance_id => amount],
     * each at most the installment and at most what is still owed.
     */
    public function dueFor(int $employeeId, Carbon $month): array
    {
        $due = [];
        $advances = EmployeeAdvance::where('employee_id', $employeeId)->where('status', 'active')
            ->whereDate('start_month', '<=', $month->copy()->startOfMonth()->toDateString())
            ->orderBy('date')->orderBy('id')->get();
        foreach ($advances as $advance) {
            $remaining = $advance->remaining();
            // 1000 / 3 = 333.33: the last installment takes the rounding cents
            // instead of leaving 0.01 for a fourth month.
            $amount = $remaining - $advance->installment_amount <= 0.01 * $advance->installments + 0.001
                ? $remaining : round($advance->installment_amount, 2);
            if ($amount > 0) {
                $due[$advance->id] = $amount;
            }
        }

        return $due;
    }

    /** Total still owed by the employee on active advances. */
    public function outstanding(int $employeeId): float
    {
        return round((float) EmployeeAdvance::where('employee_id', $employeeId)->where('status', 'active')
            ->sum(DB::raw('amount - recovered_amount')), 2);
    }

    /**
     * Spread $amount over the employee's active advances (oldest first) and
     * record the recoveries for a payroll line. Call inside the pay transaction.
     */
    public function recover(int $employeeId, float $amount, int $lineId, string $date): void
    {
        $left = round($amount, 2);
        if ($left <= 0) {
            return;
        }
        $advances = EmployeeAdvance::where('employee_id', $employeeId)->where('status', 'active')
            ->orderBy('date')->orderBy('id')->lockForUpdate()->get();
        foreach ($advances as $advance) {
            if ($left <= 0) {
                break;
            }
            $take = round(min($left, $advance->remaining()), 2);
            if ($take <= 0) {
                continue;
            }
            EmployeeAdvanceRecovery::create([
                'employee_advance_id' => $advance->id,
                'employee_id' => $employeeId,
                'payroll_run_line_id' => $lineId,
                'amount' => $take,
                'date' => $date,
            ]);
            $recovered = round($advance->recovered_amount + $take, 2);
            $advance->update([
                'recovered_amount' => $recovered,
                'status' => $recovered + 0.001 >= $advance->amount ? 'settled' : 'active',
            ]);
            $left = round($left - $take, 2);
        }
    }

    /** [installments, installment amount] from either input; the last installment absorbs rounding. */
    private function plan(float $amount, $installments, $installmentAmount): array
    {
        if ($installments !== null && $installments !== '' && (int) $installments >= 1) {
            $count = (int) $installments;

            return [$count, round($amount / $count, 2)];
        }
        if ($installmentAmount !== null && $installmentAmount !== '' && (float) $installmentAmount > 0) {
            $per = round(min((float) $installmentAmount, $amount), 2);

            return [(int) ceil($amount / $per - 0.00001), $per];
        }
        throw ValidationException::withMessages(['installments' => __('hr.advance_installments_invalid')]);
    }
}
