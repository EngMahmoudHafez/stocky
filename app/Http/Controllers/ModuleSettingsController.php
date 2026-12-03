<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Nwidart\Modules\Facades\Module;

class ModuleSettingsController extends Controller
{
    /**
     * Check if this is a SaaS tenant (has a plan assigned).
     * If yes, all module management features are locked down.
     */
    private function isSaasTenant(Request $request): bool
    {
        $saasTenant = $request->attributes->get('saasTenant');
        if (!$saasTenant) {
            // Try session as fallback
            $saasTenant = session('saas_tenant');
        }
        return $saasTenant && $saasTenant->plan;
    }

    /**
     * Get the current state of all modules, forcibly overridden by the SaaS Plan.
     * BLOCKED for SaaS tenants — only Super Admin can access this.
     */
    public function get_modules_info(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'module_settings', \App\Models\Setting::class);

        // ==========================================================
        // BLOCK SAAS TENANTS — Only Super Admin can view modules page
        // ==========================================================
        if ($this->isSaasTenant($request)) {
            return response()->json([
                'message' => 'Module management is restricted to Super Admin only.'
            ], 403);
        }
        // ==========================================================

        // Get the modules allowed by the SaaS Plan (injected by ResolveSaaSTenant)
        $saasModules = $request->attributes->get('saas_modules', []);
        $hasAllAccess = empty($saasModules) || in_array('*', $saasModules);

        // Normalize the plan's features to lowercase-without-separators for matching
        $normalizedPlanFeatures = array_map(function ($m) {
            return strtolower(str_replace(['_', '-', ' '], '', $m));
        }, $saasModules);

        $modules = Module::all();
        $result = [];
        $moduleFlags = [];

        foreach ($modules as $name => $module) {
            $moduleJson = json_decode(File::get($module->getPath() . '/module.json'), true);
            
            // Default status from disk
            $status = $module->isEnabled();
            
            if (!$hasAllAccess) {
                $normalizedName = strtolower(str_replace(['_', '-', ' '], '', $name));

                if (!in_array($normalizedName, $normalizedPlanFeatures)) {
                    $status = false;
                }
            }

            $flagKey = strtolower(str_replace(['_', '-', ' '], '_', $name));
            $moduleFlags[$flagKey] = $status;

            $result[] = [
                'module_name'     => $name,
                'current_version' => $moduleJson['version'] ?? '1.0.0',
                'status'          => $status,
            ];
        }

        if (!$hasAllAccess) {
            try {
                $setting = DB::table('settings')->whereNull('deleted_at')->first();
                if ($setting) {
                    DB::table('settings')->where('id', $setting->id)->update([
                        'module_flags' => json_encode($moduleFlags)
                    ]);
                }
            } catch (\Exception $e) {
                \Log::warning('Failed to save module flags: ' . $e->getMessage());
            }
        }

        return response()->json($result);
    }

    /**
     * Toggle a module. BLOCKED for SaaS tenants.
     */
    public function update_status_module(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'module_settings', \App\Models\Setting::class);

        // ==========================================================
        // BLOCK SAAS TENANTS — Only Super Admin can toggle modules
        // ==========================================================
        if ($this->isSaasTenant($request)) {
            return response()->json([
                'message' => 'Module management is restricted to Super Admin only.'
            ], 403);
        }
        // ==========================================================

        $request->validate([
            'name'   => 'required|string',
            'status' => 'required',
        ]);

        $saasModules = $request->attributes->get('saas_modules', []);
        $hasAllAccess = empty($saasModules) || in_array('*', $saasModules);
        $normalizedPlanFeatures = array_map(function ($m) {
            return strtolower(str_replace(['_', '-', ' '], '', $m));
        }, $saasModules);

        $normalizedName = strtolower(str_replace(['_', '-', ' '], '', $request->name));

        if (!$hasAllAccess && !in_array($normalizedName, $normalizedPlanFeatures)) {
            return response()->json(['message' => 'This module is not available on your plan.'], 403);
        }

        $module = Module::find($request->name);

        if (!$module) {
            return response()->json(['message' => 'Module not found'], 404);
        }

        if ($request->status) {
            $module->enable();
        } else {
            $module->disable();
        }

        return response()->json(['message' => 'Module status updated']);
    }

    // upload_module removed: it extracted any uploaded zip into Modules/ and
    // enabled it, with no permission check (remote code execution).

}