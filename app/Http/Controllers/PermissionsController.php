<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Services\AuditLog;
use App\utils\helpers;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PermissionsController extends BaseController
{
    // ----------- GET ALL Roles --------------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Role::class);
        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;
        $helpers = new helpers;

        $roles = Role::where('deleted_at', '=', null)
        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('description', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $roles->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $roles = $roles->withCount('permissions')
            ->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        return response()->json([
            'roles' => $roles,
            'totalRows' => $totalRows,
            'totalPermissions' => Permission::count(),
        ]);
    }

    // ----------- Store new Role --------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Role::class);

        try {
            request()->validate([
                'role.name' => 'required',
            ] + $this->discountLimitRules());

            \DB::transaction(function () use ($request) {

                // -- Create New Role
                $Role = new Role;
                $Role->name = $request['role']['name'];
                $Role->label = $request['role']['name'];
                $Role->status = 0;
                $Role->description = $request['role']['description'];
                $Role->forceFill($this->discountLimits((array) $request['role']));
                $Role->save();

                $role = Role::findOrFail($Role->id);
                $role->permissions()->detach();
                $permissions = $request->permissions;

                foreach ($permissions as $permission_slug) {
                    $perm = Permission::firstOrCreate(['name' => $permission_slug]);
                    $data[] = $perm->id;
                }

                $role->permissions()->attach($data);

                // Phase 4 – W2-A: role changes go to «سجل العمليات».
                AuditLog::record('role.create', $role, ['after' => ['name' => $role->name, 'permissions' => array_values((array) $permissions)] + $this->discountLimits($role->toArray())]);

            }, 10);

            return response()->json(['success' => true]);

        } catch (ValidationException $e) {

            return response()->json([
                'status' => 422,
                'msg' => 'error',
                'errors' => $e->errors(),
            ], 422);
        }

    }

    // ------------ function show -----------\\

    public function show($id)
    {
        //

    }

    // ----------- Update Role --------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Role::class);

        try {
            request()->validate([
                'role.name' => 'required',
            ] + $this->discountLimitRules());

            \DB::transaction(function () use ($request, $id) {

                $auditRole = Role::find($id);
                $auditBefore = [
                    'name' => $auditRole?->name,
                    'description' => $auditRole?->description,
                    'permissions' => $auditRole ? $auditRole->permissions()->pluck('name')->sort()->values()->all() : [],
                ] + $this->discountLimits($auditRole?->toArray() ?? []);

                // Only the role's own fields (the request used to be written as-is).
                $input = (array) $request['role'];
                Role::whereId($id)->update(array_intersect_key($input, array_flip(['name', 'description', 'label', 'status']))
                    + $this->discountLimits($input));

                $role = Role::findOrFail($id);
                $role->permissions()->detach();
                $permissions = $request->permissions;

                foreach ($permissions as $permission_slug) {

                    // get the permission object by name
                    $perm = Permission::firstOrCreate(['name' => $permission_slug]);
                    $data[] = $perm->id;
                }

                $role->permissions()->attach($data);

                $afterPermissions = collect((array) $permissions)->sort()->values()->all();
                $limitKeys = ['max_line_discount_pct', 'max_invoice_discount_pct'];
                AuditLog::record('role.update', $role, [
                    'before' => ['name' => $auditBefore['name'], 'description' => $auditBefore['description']] + array_intersect_key($auditBefore, array_flip($limitKeys)),
                    'after' => ['name' => $role->name, 'description' => $role->description] + $this->discountLimits($role->toArray()),
                    'meta' => [
                        'added' => array_values(array_diff($afterPermissions, $auditBefore['permissions'])),
                        'removed' => array_values(array_diff($auditBefore['permissions'], $afterPermissions)),
                    ],
                ]);

            }, 10);

            return response()->json(['success' => true]);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => 422,
                'msg' => 'error',
                'errors' => $e->errors(),
            ], 422);
        }

    }

    // ----------- Delete Role --------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Role::class);

        Role::whereId($id)->update([
            'deleted_at' => Carbon::now(),
        ]);
        AuditLog::record('role.delete', ['role', (int) $id], ['before' => ['name' => Role::whereKey($id)->value('name')]]);

        return response()->json(['success' => true]);
    }

    // -------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Role::class);

        $selectedIds = $request->selectedIds;
        foreach ($selectedIds as $role_id) {
            Role::whereId($role_id)->update([
                'deleted_at' => Carbon::now(),
            ]);
            AuditLog::record('role.delete', ['role', (int) $role_id], ['before' => ['name' => Role::whereKey($role_id)->value('name')]]);
        }

        return response()->json(['success' => true]);
    }

    // ----------- GET ALL Roles without paginate --------------\\

    public function getRoleswithoutpaginate()
    {
        $roles = Role::where('deleted_at', null)->get(['id', 'name']);

        return response()->json($roles);
    }

    // ------------- Show Form Edit Permissions -----------\\

    public function edit(Request $request, $id)
    {

        $this->authorizeForUser($request->user('api'), 'update', Role::class);

        if ($id != '1') {
            $Role = Role::with('permissions')->where('deleted_at', '=', null)->findOrFail($id);
            if ($Role) {
                $item['name'] = $Role->name;
                $item['description'] = $Role->description;
                $item['max_line_discount_pct'] = $Role->max_line_discount_pct ?? null;
                $item['max_invoice_discount_pct'] = $Role->max_invoice_discount_pct ?? null;
                $data = [];
                if ($Role) {
                    foreach ($Role->permissions as $permission) {
                        $data[] = $permission->name;
                    }
                }
            }

            return response()->json([
                'permissions' => $data,
                'role' => $item,
            ]);

        } else {
            return response()->json([
                'success' => false,
            ], 401);
        }
    }

    // Phase 4 – W2-A: discount limits per role (NULL / empty = no limit).

    private function discountLimitRules(): array
    {
        return [
            'role.max_line_discount_pct' => 'nullable|numeric|min:0|max:100',
            'role.max_invoice_discount_pct' => 'nullable|numeric|min:0|max:100',
        ];
    }

    /** The limit fields present in $input (absent = untouched), '' → NULL. */
    private function discountLimits(array $input): array
    {
        if (! \App\Services\DiscountApproval::ready()) {
            return [];
        }
        $out = [];
        foreach (['max_line_discount_pct', 'max_invoice_discount_pct'] as $key) {
            if (array_key_exists($key, $input)) {
                $out[$key] = $input[$key] === null || $input[$key] === '' ? null : round((float) $input[$key], 2);
            }
        }

        return $out;
    }
}
