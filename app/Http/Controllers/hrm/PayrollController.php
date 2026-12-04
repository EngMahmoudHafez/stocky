<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Employee;
use App\Models\PaymentMethod;
use App\Models\Payroll;
use App\Services\Hr\PayrollPayoutService;
use App\Services\PayoutExpenseService;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PayrollController extends Controller
{
    // ----------- GET ALL Holidays --------------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Payroll::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $data = [];

        $payrolls = Payroll::with('account', 'employee')->where('deleted_at', '=', null)

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('Ref', 'LIKE', "%{$request->search}%")
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('account', function ($q) use ($request) {
                                $q->where('account_name', 'LIKE', "%{$request->search}%");
                            });
                        })
                        ->orWhere(function ($query) use ($request) {
                            return $query->whereHas('employee', function ($q) use ($request) {
                                $q->where('username', 'LIKE', "%{$request->search}%");
                            });
                        });
                });
            });
        $totalRows = $payrolls->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $payrolls_data = $payrolls->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        foreach ($payrolls_data as $payroll) {

            $item['id'] = $payroll->id;
            $item['Ref'] = $payroll->Ref;
            $item['account_id'] = $payroll->account_id;
            $item['employee_id'] = $payroll->employee_id;
            $item['account_name'] = $payroll['account'] ? $payroll['account']->account_name : '---';
            $item['employee_name'] = $payroll['employee']->username;
            $item['date'] = $payroll->date;
            $item['amount'] = $payroll->amount;
            $item['payment_method_id'] = $payroll->payment_method_id;
            $item['payment_status'] = $payroll->payment_status;
            $item['from_run'] = $payroll->payroll_run_line_id !== null;

            $data[] = $item;
        }

        $accounts = Account::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id', 'account_name']);
        $employees = Employee::where('deleted_at', '=', null)->orderBy('id', 'desc')->get(['id', 'username']);
        $payment_methods = PaymentMethod::where('deleted_at', '=', null)->get(['id', 'name']);

        return response()->json([
            'payrolls' => $data,
            'totalRows' => $totalRows,
            'accounts' => $accounts,
            'employees' => $employees,
            'payment_methods' => $payment_methods,
        ]);
    }

    public function create(Request $request)
    {
        //
    }

    // ----------- Store new Payroll --------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Payroll::class);

        $this->validatePayroll($request);

        \DB::transaction(function () use ($request) {
            // Same path as payroll runs: one row, the account moved once (atomic), one expense.
            app(PayrollPayoutService::class)->pay([
                'user_id' => Auth::user()->id,
                'date' => $request['date'],
                'employee_id' => $request['employee_id'],
                'account_id' => $request['account_id'] ? $request['account_id'] : null,
                'payment_method_id' => $request['payment_method_id'],
                'warehouse_id' => $request->filled('warehouse_id') ? (int) $request['warehouse_id'] : null,
            ], (float) $request['amount']);
        }, 10);

        return response()->json(['success' => true]);
    }

    // ------------ function show -----------\\

    public function show($id)
    {
        //

    }

    public function edit(Request $request, $id)
    {
        //

    }

    // -----------Update Payroll --------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Payroll::class);

        $this->validatePayroll($request);

        \DB::transaction(function () use ($id, $request) {
            $payroll = Payroll::whereNull('deleted_at')->lockForUpdate()->findOrFail($id);
            $this->assertNotFromRun($payroll);

            // Give the old amount back to the old account, take the new one from the new account.
            if ($payroll->account_id) {
                Account::whereKey($payroll->account_id)->increment('balance', $payroll->amount);
            }

            $payroll->update([
                'date' => $request['date'],
                'employee_id' => $request['employee_id'],
                'account_id' => $request['account_id'] ? $request['account_id'] : null,
                'amount' => $request['amount'],
                'payment_method_id' => $request['payment_method_id'],
            ]);

            if ($payroll->account_id) {
                Account::whereKey($payroll->account_id)->decrement('balance', $payroll->amount);
            }

            $this->syncExpense($payroll, $request);
        }, 10);

        return response()->json(['success' => true]);
    }

    // ----------- Delete  Payroll --------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Payroll::class);
        \DB::transaction(function () use ($id) {
            $payroll = Payroll::whereNull('deleted_at')->lockForUpdate()->findOrFail($id);
            $this->assertNotFromRun($payroll);

            $payroll->update(['deleted_at' => Carbon::now()]);

            if ($payroll->account_id) {
                Account::whereKey($payroll->account_id)->increment('balance', $payroll->amount);
            }

            app(PayoutExpenseService::class)->remove('payroll', (int) $payroll->id);
        }, 10);

        return response()->json(['success' => true]);
    }

    private function validatePayroll(Request $request): void
    {
        $request->validate([
            'date' => 'required|date',
            'employee_id' => 'required|integer|exists:employees,id',
            'amount' => 'required|numeric|gt:0',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
            'account_id' => 'nullable|integer|exists:accounts,id',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ]);
    }

    /** Salaries are a cost: mirror the payment as a "رواتب" expense so it reaches the P&L. */
    private function syncExpense(Payroll $payroll, Request $request): void
    {
        app(PayrollPayoutService::class)->syncExpense($payroll,
            $request->filled('warehouse_id') ? (int) $request['warehouse_id'] : null, (float) $payroll->amount);
    }

    /**
     * A salary paid by a payroll run carries the advance it recovered in its
     * expense: editing it here would resync the expense to the cash amount
     * and lose that. It is changed from the run (Phase 4 – W2-B).
     */
    private function assertNotFromRun(Payroll $payroll): void
    {
        if ($payroll->payroll_run_line_id) {
            $ref = \DB::table('payroll_run_lines')->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_run_lines.payroll_run_id')
                ->where('payroll_run_lines.id', $payroll->payroll_run_line_id)->value('payroll_runs.Ref');
            throw \Illuminate\Validation\ValidationException::withMessages(['payroll' => __('hr.payroll_from_run', ['ref' => $ref ?? ''])]);
        }
    }

    // ------------ Reference Number of Adjustement  -----------\\

    public function getNumberOrder()
    {
        return app(PayrollPayoutService::class)->nextRef();
    }
}
