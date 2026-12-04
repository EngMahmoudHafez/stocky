<?php

namespace App\Http\Controllers;

use App\Services\DashboardOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardOverviewController extends Controller
{
    /** The dashboard polls this; a 60-second cache per user/warehouse/period keeps it off the database. */
    private const TTL_SECONDS = 60;

    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'period' => 'nullable|in:week,month',
            'warehouse_id' => 'nullable|integer|min:1',
        ]);

        $user = $request->user();
        $days = ($filters['period'] ?? 'week') === 'month' ? 30 : 7;
        $warehouseId = isset($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        // Database name in the key: tenants share the cache store but not user ids.
        $key = sprintf('dashboard_overview:%s:%d:%s:%d', \DB::connection()->getDatabaseName(), $user->id, $warehouseId ?? 'all', $days);

        $snapshot = Cache::remember($key, self::TTL_SECONDS,
            fn () => (new DashboardOverview($user, $days, $warehouseId))->snapshot());

        return response()->json($snapshot);
    }
}
