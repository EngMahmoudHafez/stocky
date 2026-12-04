<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\PaymentMethod;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Services\Hr\HrAccess;
use App\Services\Hr\HrSettings;
use App\Services\Hr\PayrollRunService;
use App\Services\Hr\Payslip;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B. Monthly payroll runs (مسير المرتبات) and payslips. */
class PayrollRunsController extends Controller
{
    public function __construct(private HrAccess $access, private PayrollRunService $runs) {}

    private function authorize_(Request $request)
    {
        $user = $request->user('api');
        $this->access->authorize($user, 'hr_payroll_runs');

        return $user;
    }

    public function index(Request $request)
    {
        $this->authorize_($request);
        $limit = (int) ($request->limit ?: 10);
        $query = PayrollRun::whereNull('payroll_runs.deleted_at')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'payroll_runs.warehouse_id')
            ->when($request->filled('search'), fn ($q) => $q->where('payroll_runs.Ref', 'LIKE', "%{$request->search}%"));
        $total = (clone $query)->count();
        $runs = $query->orderBy('payroll_runs.month', 'desc')->orderBy('payroll_runs.id', 'desc')
            ->when($limit > 0, fn ($q) => $q->offset(max(0, ((int) $request->page ?: 1) - 1) * $limit)->limit($limit))
            ->get(['payroll_runs.*', 'warehouses.name as warehouse_name']);
        $totals = PayrollRunLine::whereIn('payroll_run_id', $runs->pluck('id'))
            ->groupBy('payroll_run_id')
            ->selectRaw('payroll_run_id, COUNT(*) AS employees, SUM(net_pay) AS net, SUM(advance_deduction) AS advances')
            ->get()->keyBy('payroll_run_id');

        return response()->json([
            'runs' => $runs->map(fn ($r) => $r->toArray() + [
                'employees' => (int) ($totals[$r->id]->employees ?? 0),
                'total_net' => round((float) ($totals[$r->id]->net ?? 0), 2),
                'total_advances' => round((float) ($totals[$r->id]->advances ?? 0), 2),
            ]),
            'totalRows' => $total,
            'warehouses' => DB::table('warehouses')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->authorize_($request);
        $data = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'notes' => 'nullable|string|max:1000',
        ]);
        $run = $this->runs->create($user, Carbon::createFromFormat('Y-m-d', $data['month'].'-01'),
            $data['warehouse_id'] ?? null, $data['notes'] ?? null);

        return response()->json(['success' => true, 'id' => $run->id]);
    }

    public function show(Request $request, $id)
    {
        $this->authorize_($request);
        $run = PayrollRun::whereNull('deleted_at')->findOrFail($id);
        $lines = PayrollRunLine::where('payroll_run_id', $run->id)
            ->leftJoin('employees', 'employees.id', '=', 'payroll_run_lines.employee_id')
            ->orderBy('employees.username')
            ->get(['payroll_run_lines.*', 'employees.username as employee_name']);

        return response()->json([
            'run' => $run->toArray() + [
                'warehouse_name' => $run->warehouse_id ? DB::table('warehouses')->where('id', $run->warehouse_id)->value('name') : null,
                'total_net' => round((float) $lines->sum('net_pay'), 2),
                'total_earned' => round((float) $lines->sum(fn ($l) => $l->earned()), 2),
                'total_advances' => round((float) $lines->sum('advance_deduction'), 2),
            ],
            'lines' => $lines,
            'settings' => app(HrSettings::class)->all(),
            'accounts' => Account::whereNull('deleted_at')->orderBy('account_name')->get(['id', 'account_name', 'account_type', 'balance']),
            'payment_methods' => PaymentMethod::whereNull('deleted_at')->get(['id', 'name']),
            'default_account_id' => DB::table('settings')->whereNull('deleted_at')->value('default_account_id'),
        ]);
    }

    public function recalculate(Request $request, $id)
    {
        $this->authorize_($request);
        $this->runs->recalculate((int) $id);

        return response()->json(['success' => true]);
    }

    public function updateLine(Request $request, $lineId)
    {
        $this->authorize_($request);
        $data = $request->validate([
            'manual_adjustment' => 'sometimes|numeric|between:-99999999,99999999',
            'advance_deduction' => 'sometimes|nullable|numeric|min:0',
            'note' => 'sometimes|nullable|string|max:1000',
        ]);
        $line = $this->runs->updateLine((int) $lineId, $data);

        return response()->json(['success' => true, 'line' => $line]);
    }

    public function approve(Request $request, $id)
    {
        $user = $this->authorize_($request);
        $this->runs->approve($user, (int) $id);

        return response()->json(['success' => true]);
    }

    public function unapprove(Request $request, $id)
    {
        $this->authorize_($request);
        $this->runs->unapprove((int) $id);

        return response()->json(['success' => true]);
    }

    public function pay(Request $request, $id)
    {
        $user = $this->authorize_($request);
        $data = $request->validate([
            'date' => 'nullable|date',
            'account_id' => 'nullable|integer|exists:accounts,id',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
        ]);
        $this->runs->pay($user, (int) $id, $data);

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request, $id)
    {
        $this->authorize_($request);
        $this->runs->delete((int) $id);

        return response()->json(['success' => true]);
    }

    public function payslip(Request $request, $lineId)
    {
        $this->authorize_($request);
        $line = PayrollRunLine::whereHas('run', fn ($q) => $q->whereNull('deleted_at'))->findOrFail($lineId);

        return response()->json(Payslip::present($line));
    }
}
