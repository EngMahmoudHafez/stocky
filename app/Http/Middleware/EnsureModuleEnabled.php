<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 403 for the API of a module the admin switched off (settings.module_flags,
 * same flags the SPA uses to hide it). Only the prefixes listed in
 * config/module_gate.php are checked; every other route passes untouched, and
 * the settings row is read only when a listed prefix matches.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next)
    {
        $segments = $request->segments();
        if (($segments[0] ?? null) !== 'api' || ! isset($segments[1])) {
            return $next($request);
        }

        $module = config('module_gate.gated_api_prefixes', [])[$segments[1]] ?? null;
        if ($module !== null && ! $this->enabled($module)) {
            return response()->json([
                'success' => false,
                'message' => __('modules.disabled'),
                'module' => $module,
            ], 403);
        }

        return $next($request);
    }

    private function enabled(string $module): bool
    {
        try {
            $raw = DB::table('settings')->whereNull('deleted_at')->value('module_flags');
        } catch (\Throwable $e) {
            return true;   // never lock people out because the flags could not be read
        }

        $flags = $raw ? json_decode((string) $raw, true) : null;

        return ! is_array($flags) || ($flags[$module] ?? true) !== false;
    }
}
