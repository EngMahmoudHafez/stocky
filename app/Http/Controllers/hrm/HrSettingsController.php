<?php

namespace App\Http\Controllers\hrm;

use App\Http\Controllers\Controller;
use App\Services\Hr\HrAccess;
use App\Services\Hr\HrSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-B. HR switches (GPS enforcement, payroll deduction rules) and
 * the location / allowed radius of each branch used by GPS attendance.
 */
class HrSettingsController extends Controller
{
    public function __construct(private HrAccess $access, private HrSettings $settings) {}

    public function show(Request $request)
    {
        $this->access->authorize($request->user('api'), 'hr_settings');

        return response()->json([
            'settings' => $this->settings->all(),
            'branches' => DB::table('warehouses')->whereNull('deleted_at')->orderBy('id')
                ->get(['id', 'name', 'city', 'latitude', 'longitude', 'geofence_radius']),
        ]);
    }

    public function update(Request $request)
    {
        $this->access->authorize($request->user('api'), 'hr_settings');

        $data = $request->validate([
            'gps_enforced' => 'sometimes|boolean',
            'gps_default_radius' => 'sometimes|integer|min:10|max:5000',
            'gps_accuracy_cap' => 'sometimes|integer|min:0|max:500',
            'absence_deduction' => 'sometimes|boolean',
            'late_deduction' => 'sometimes|boolean',
            'late_grace_minutes' => 'sometimes|integer|min:0|max:240',
        ]);

        return response()->json(['success' => true, 'settings' => $this->settings->save($data)]);
    }

    public function updateBranchLocation(Request $request, $id)
    {
        $this->access->authorize($request->user('api'), 'hr_settings');

        $data = $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90|required_with:longitude',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
            'geofence_radius' => 'nullable|integer|min:10|max:5000',
        ]);
        $exists = DB::table('warehouses')->whereNull('deleted_at')->where('id', $id)->exists();
        abort_unless($exists, 404);

        DB::table('warehouses')->where('id', $id)->update([
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'geofence_radius' => $data['geofence_radius'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }
}
