<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\User;
use App\Services\CashRegisterService;
use App\Services\DocumentSequence;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll run: draft (recalculate / edit lines) → approved (locked,
 * adjustments marked as used) → paid (one salary payment per line through
 * PayrollPayoutService, advance installments recovered). An approved run can
 * go back to draft until it is paid; a paid run never changes.
 *
 * One line per employee per month (unique index), so an all-branches run
 * and a branch run can never pay the same person twice.
 */
class PayrollRunService
{
    public function __construct(private PayrollCalculator $calculator, private AdvanceService $advances) {}

    public function create(User $user, Carbon $month, ?int $warehouseId, ?string $notes = null): PayrollRun
    {
        $month = $month->copy()->startOfMonth();

        return DB::transaction(function () use ($user, $month, $warehouseId, $notes) {
            // Taking the number locks the sequence row, which serialises run
            // creation (no two drafts for the same scope); a refusal rolls it back.
            $number = app(DocumentSequence::class)->next('hr_payroll_run', fn () => (int) PayrollRun::count());
            $exists = PayrollRun::whereNull('deleted_at')->whereDate('month', $month->toDateString())
                ->where(fn ($q) => $warehouseId ? $q->where('warehouse_id', $warehouseId) : $q->whereNull('warehouse_id'))
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages(['month' => __('hr.run_exists')]);
            }

            $run = PayrollRun::create([
                'Ref' => 'PRUN-'.$number,
                'month' => $month->toDateString(),
                'warehouse_id' => $warehouseId,
                'status' => 'draft',
                'notes' => $notes,
                'user_id' => $user->id,
            ]);
            $this->fill($run);

            return $run->fresh();
        }, 3);
    }

    /** Draft only: recompute every line, keeping the reviewer's manual adjustment, advance override and note. */
    public function recalculate(int $runId): PayrollRun
    {
        return DB::transaction(function () use ($runId) {
            $run = $this->locked($runId);
            $this->assertStatus($run, 'draft', 'run_locked');
            $this->fill($run);

            return $run->fresh();
        }, 3);
    }

    public function updateLine(int $lineId, array $edits): PayrollRunLine
    {
        return DB::transaction(function () use ($lineId, $edits) {
            $line = PayrollRunLine::findOrFail($lineId);
            $run = $this->locked($line->payroll_run_id);
            $this->assertStatus($run, 'draft', 'run_locked');
            $line = PayrollRunLine::lockForUpdate()->findOrFail($lineId);

            $keep = [
                'manual_adjustment' => array_key_exists('manual_adjustment', $edits) ? (float) $edits['manual_adjustment'] : $line->manual_adjustment,
                'advance_override' => array_key_exists('advance_deduction', $edits)
                    ? ($edits['advance_deduction'] === null ? null : (float) $edits['advance_deduction'])
                    : $line->advance_override,
            ];
            if ($keep['advance_override'] !== null) {
                $outstanding = $this->advances->outstanding($line->employee_id);
                if ($keep['advance_override'] > $outstanding + 0.001) {
                    throw ValidationException::withMessages(['advance_deduction' => __('hr.advance_deduction_too_big', ['remaining' => number_format($outstanding, 2)])]);
                }
            }
            $employee = Employee::findOrFail($line->employee_id);
            $line->update($this->calculator->calculate($employee, Carbon::parse($run->month), $keep)
                + ['note' => array_key_exists('note', $edits) ? $edits['note'] : $line->note]);

            return $line->fresh();
        }, 3);
    }

    /** Recalculate one last time and lock: the figures paid are the figures approved. */
    public function approve(User $user, int $runId): PayrollRun
    {
        return DB::transaction(function () use ($user, $runId) {
            $run = $this->locked($runId);
            $this->assertStatus($run, 'draft', 'run_not_draft');
            $this->fill($run);
            $lines = $run->lines()->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['run' => __('hr.run_empty')]);
            }
            foreach ($lines as $line) {
                EmployeeAdjustment::whereIn('id', $line->details['adjustment_ids'] ?? [])->update(['payroll_run_line_id' => $line->id]);
            }
            $run->update(['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now()]);

            return $run->fresh();
        }, 3);
    }

    public function unapprove(int $runId): PayrollRun
    {
        return DB::transaction(function () use ($runId) {
            $run = $this->locked($runId);
            $this->assertStatus($run, 'approved', 'run_not_approved');
            EmployeeAdjustment::whereIn('payroll_run_line_id', $run->lines()->pluck('id'))->update(['payroll_run_line_id' => null]);
            $run->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);

            return $run->fresh();
        }, 3);
    }

    /**
     * Pay an approved run. Idempotent: the run row is locked and its status
     * checked, so a double submit pays once. Every line with cash or an
     * advance recovery gets one payrolls row (cash = net pay) whose salary
     * expense = net pay + advance recovered, booked to the employee's branch.
     */
    public function pay(User $user, int $runId, array $data): PayrollRun
    {
        return DB::transaction(function () use ($user, $runId, $data) {
            $run = $this->locked($runId);
            if ($run->status === 'paid') {
                throw ValidationException::withMessages(['run' => __('hr.run_already_paid')]);
            }
            $this->assertStatus($run, 'approved', 'run_not_approved');

            $accountId = ! empty($data['account_id']) ? (int) $data['account_id'] : null;
            $lines = $run->lines()->with('employee')->lockForUpdate()->get();
            $cash = round((float) $lines->sum('net_pay'), 2);
            if ($accountId) {
                app(CashRegisterService::class)->lockGeneralAccounts([$accountId]);
                if ((float) Account::whereKey($accountId)->value('balance') + 0.0001 < $cash) {
                    throw ValidationException::withMessages(['account_id' => __('hr.insufficient_balance')]);
                }
            }
            $date = Carbon::parse($data['date'] ?? Carbon::today())->toDateString();

            foreach ($lines as $line) {
                if ($line->payroll_id || ($line->net_pay <= 0 && $line->advance_deduction <= 0)) {
                    continue;
                }
                $payroll = app(PayrollPayoutService::class)->pay([
                    'user_id' => $user->id,
                    'date' => $date,
                    'employee_id' => $line->employee_id,
                    'account_id' => $accountId,
                    'payment_method_id' => $data['payment_method_id'] ?? null,
                    'warehouse_id' => $line->employee?->warehouse_id ?: $run->warehouse_id,
                    'payroll_run_line_id' => $line->id,
                ], $line->net_pay, $line->earned());
                $this->advances->recover($line->employee_id, $line->advance_deduction, $line->id, $date);
                $line->update(['payroll_id' => $payroll->id]);
            }

            $run->update([
                'status' => 'paid', 'paid_by' => $user->id, 'paid_at' => now(), 'paid_date' => $date,
                'account_id' => $accountId, 'payment_method_id' => $data['payment_method_id'] ?? null,
            ]);

            return $run->fresh();
        }, 3);
    }

    /** Draft only: delete the run and its lines (frees the employees for another run). */
    public function delete(int $runId): void
    {
        DB::transaction(function () use ($runId) {
            $run = $this->locked($runId);
            $this->assertStatus($run, 'draft', 'run_locked');
            $run->lines()->delete();
            $run->update(['deleted_at' => now()]);
        }, 3);
    }

    /** Employees the run covers: live, in the branch (if any), employed during the month. */
    public function eligible(PayrollRun $run): Collection
    {
        $month = Carbon::parse($run->month)->startOfMonth();

        return Employee::whereNull('deleted_at')
            ->when($run->warehouse_id, fn ($q) => $q->where('warehouse_id', $run->warehouse_id))
            ->where(fn ($q) => $q->whereNull('joining_date')->orWhere('joining_date', '<=', $month->copy()->endOfMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('leaving_date')->orWhere('leaving_date', '>=', $month->toDateString()))
            ->orderBy('username')->get();
    }

    /** (Re)build the lines of a draft run. Employees already in another run of the month are skipped. */
    private function fill(PayrollRun $run): void
    {
        $month = Carbon::parse($run->month)->startOfMonth();
        $existing = $run->lines()->get()->keyBy('employee_id');
        $elsewhere = PayrollRunLine::whereDate('month', $month->toDateString())->where('payroll_run_id', '!=', $run->id)->pluck('employee_id')->all();
        $keep = [];

        foreach ($this->eligible($run) as $employee) {
            if (in_array($employee->id, $elsewhere, true)) {
                continue;
            }
            $line = $existing->get($employee->id);
            $values = $this->calculator->calculate($employee, $month, [
                'manual_adjustment' => $line?->manual_adjustment ?? 0,
                'advance_override' => $line?->advance_override,
            ]);
            if ($line) {
                $line->update($values);
            } else {
                $line = PayrollRunLine::create($values + ['payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'month' => $month->toDateString()]);
            }
            $keep[] = $line->id;
        }

        $run->lines()->whereNotIn('id', $keep ?: [0])->delete();
        $run->update(['calculated_at' => now()]);
    }

    private function locked(int $runId): PayrollRun
    {
        return PayrollRun::whereNull('deleted_at')->lockForUpdate()->findOrFail($runId);
    }

    private function assertStatus(PayrollRun $run, string $status, string $message): void
    {
        if ($run->status !== $status) {
            throw ValidationException::withMessages(['run' => __('hr.'.$message)]);
        }
    }
}
