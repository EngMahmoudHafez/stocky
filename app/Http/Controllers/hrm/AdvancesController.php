<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeAdvanceRecovery;
use App\Models\PaymentMethod;
use App\Services\Hr\AdvanceService;
use App\Services\Hr\HrAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B. Employee advances (سلف): list, pay out, cancel. */
class AdvancesController extends Controller
{
    public function __construct(private HrAccess $access, private AdvanceService $advances) {}

    public function index(Request $request)
    {
        $this->access->authorize($request->user('api'), 'hr_advances');

        $limit = (int) ($request->limit ?: 10);
        $query = EmployeeAdvance::query()
            ->leftJoin('employees', 'employees.id', '=', 'employee_advances.employee_id')
            ->leftJoin('accounts', 'accounts.id', '=', 'employee_advances.account_id')
            ->leftJoin('users', 'users.id', '=', 'employee_advances.approved_by')
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_advances.employee_id', (int) $request->employee_id))
            ->when($request->filled('status'), fn ($q) => $q->where('employee_advances.status', $request->status))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w
                ->where('employee_advances.Ref', 'LIKE', "%{$request->search}%")
                ->orWhere('employees.username', 'LIKE', "%{$request->search}%")));
        $total = (clone $query)->count();
        $sort = in_array($request->SortField, ['date', 'amount', 'Ref', 'id'], true) ? $request->SortField : 'id';
        $rows = $query->orderBy('employee_advances.'.$sort, $request->SortType === 'asc' ? 'asc' : 'desc')
            ->when($limit > 0, fn ($q) => $q->offset(max(0, ((int) $request->page ?: 1) - 1) * $limit)->limit($limit))
            ->get(['employee_advances.*', 'employees.username as employee_name', 'accounts.account_name', 'users.username as approved_by_name'])
            ->map(fn ($a) => $a->toArray() + ['remaining' => $a->remaining()]);

        return response()->json([
            'advances' => $rows,
            'totalRows' => $total,
            'employees' => Employee::whereNull('deleted_at')->whereNull('leaving_date')->orderBy('username')->get(['id', 'username']),
            'accounts' => Account::whereNull('deleted_at')->orderBy('account_name')->get(['id', 'account_name', 'account_type', 'balance']),
            'payment_methods' => PaymentMethod::whereNull('deleted_at')->get(['id', 'name']),
            'default_account_id' => DB::table('settings')->whereNull('deleted_at')->value('default_account_id'),
        ]);
    }

    public function show(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_advances');
        $advance = EmployeeAdvance::with('employee:id,username')->findOrFail($id);

        return response()->json([
            'advance' => $advance->toArray() + ['remaining' => $advance->remaining()],
            'recoveries' => EmployeeAdvanceRecovery::where('employee_advance_id', $advance->id)->orderBy('date')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_advances');
        $data = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date',
            'amount' => 'required|numeric|gt:0|max:99999999',
            'installments' => 'nullable|integer|min:1|max:120',
            'installment_amount' => 'nullable|numeric|gt:0',
            'start_month' => ['nullable', 'regex:/^\d{4}-\d{2}(-\d{2})?$/'],
            'reason' => 'nullable|string|max:1000',
            'account_id' => 'nullable|integer|exists:accounts,id',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
        ]);

        $advance = $this->advances->create($user, $data);

        return response()->json(['success' => true, 'id' => $advance->id, 'Ref' => $advance->Ref]);
    }

    /** Cancel (only while nothing was recovered): the amount returns to its account. */
    public function destroy(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_advances');
        $this->advances->cancel((int) $id);

        return response()->json(['success' => true]);
    }
}
