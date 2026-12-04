<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CashRegisterAccess;
use App\Services\SaleGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-A: «سجل العمليات» — read-only list of audit_logs.
 *
 * Filters: from/to (dates), user_id, action, warehouse_id, document (Ref or
 * document id), search. Branch-restricted users only see their branches'
 * rows plus rows that belong to no branch (role / user changes).
 */
class AuditLogController extends Controller
{
    private const EXPORT_CAP = 5000;

    public function index(Request $request, SaleGuard $guard, CashRegisterAccess $access)
    {
        $user = $request->user('api');
        abort_unless($user && $guard->can($user, 'audit_log_view'), 403, __('sales_features.audit_forbidden'));

        $limit = (int) ($request->limit ?? 25);
        $limit = $limit <= 0 ? self::EXPORT_CAP : min($limit, 500);
        $page = max(1, (int) ($request->page ?? 1));

        $allowed = $user->is_all_warehouses ? null : $access->warehouseIds($user)->map(fn ($id) => (int) $id)->all();

        $query = DB::table('audit_logs')
            ->when($allowed !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('warehouse_id')->orWhereIn('warehouse_id', $allowed ?: [0])))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->from.' 00:00:00'))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->to.' 23:59:59'))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->user_id))
            ->when($request->filled('action'), fn ($q) => str_ends_with((string) $request->action, '.*')
                ? $q->where('action', 'like', substr((string) $request->action, 0, -1).'%')
                : $q->where('action', $request->action))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('warehouse_id', (int) $request->warehouse_id))
            ->when($request->filled('document'), function ($q) use ($request) {
                $doc = trim((string) $request->document);
                $q->where(fn ($w) => ctype_digit($doc)
                    ? $w->where('ref', 'like', "%{$doc}%")->orWhere('subject_id', (int) $doc)
                    : $w->where('ref', 'like', "%{$doc}%"));
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = (string) $request->search;
                $q->where(fn ($w) => $w->where('ref', 'like', "%{$s}%")->orWhere('action', 'like', "%{$s}%")
                    ->orWhere('meta', 'like', "%{$s}%"));
            });

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get();

        $userNames = User::whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('username', 'id');
        $warehouseNames = DB::table('warehouses')->whereIn('id', $rows->pluck('warehouse_id')->filter()->unique())->pluck('name', 'id');

        $logs = $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'created_at' => $r->created_at,
            'user_id' => $r->user_id !== null ? (int) $r->user_id : null,
            'user_name' => $r->user_id ? ($userNames[$r->user_id] ?? '#'.$r->user_id) : null,
            'action' => $r->action,
            'subject_type' => $r->subject_type,
            'subject_id' => $r->subject_id !== null ? (int) $r->subject_id : null,
            'warehouse_id' => $r->warehouse_id !== null ? (int) $r->warehouse_id : null,
            'warehouse_name' => $r->warehouse_id ? ($warehouseNames[$r->warehouse_id] ?? null) : null,
            'ref' => $r->ref,
            'before' => $r->before !== null ? json_decode($r->before, true) : null,
            'after' => $r->after !== null ? json_decode($r->after, true) : null,
            'meta' => $r->meta !== null ? json_decode($r->meta, true) : null,
            'ip' => $r->ip,
        ])->values();

        return response()->json([
            'logs' => $logs,
            'totalRows' => $total,
            'users' => User::orderBy('username')->get(['id', 'username'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->username])->values(),
            'warehouses' => DB::table('warehouses')->whereNull('deleted_at')->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed ?: [0]))
                ->orderBy('name')->get(['id', 'name']),
            'actions' => DB::table('audit_logs')->distinct()->orderBy('action')->pluck('action'),
        ]);
    }
}
