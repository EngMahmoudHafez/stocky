<?php

namespace App\Http\Controllers;

use App\Services\AuditLog;
use App\Services\CustomerTierPricing;
use App\Services\SaleGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 – W2-A: customer price tiers (شرائح الأسعار).
 *
 *   GET    customer-tiers              list (any signed-in user: POS, sale form, customer form)
 *   POST   customer-tiers              create  ┐
 *   PUT    customer-tiers/{id}         edit    ├ setting_system (they change selling prices)
 *   DELETE customer-tiers/{id}         delete  ┘ (customers on it fall back to normal prices)
 *   GET    customer-tiers/client/{id}  the level that applies to one customer (POS / sale
 *                                      form auto-apply): their own, else ?warehouse_id's
 *
 * A level may carry its own price per item (product_tier_prices, set on the
 * product form) and be a branch's level (warehouses.customer_tier_id, set on
 * the warehouse form).
 */
class CustomerTierController extends Controller
{
    public function index()
    {
        return response()->json(['tiers' => $this->tiers()]);
    }

    public function forClient(Request $request, int $id, CustomerTierPricing $pricing)
    {
        $own = $pricing->tierForClient($id);
        $tier = $own ?? $pricing->tierForWarehouse($request->integer('warehouse_id') ?: null);

        return response()->json(['tier' => $tier ? [
            'id' => (int) $tier->id, 'name' => $tier->name, 'price_type' => $tier->price_type, 'discount_pct' => (float) $tier->discount_pct,
            'source' => $own ? 'client' : 'branch',
        ] : null]);
    }

    public function store(Request $request, SaleGuard $guard)
    {
        $this->authorizeManage($request, $guard);
        $data = $this->validated($request);
        $id = DB::table('customer_tiers')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        AuditLog::record('customer_tier.create', ['customer_tier', $id], ['after' => $data]);

        return response()->json(['success' => true, 'id' => $id, 'tiers' => $this->tiers()]);
    }

    public function update(Request $request, int $id, SaleGuard $guard)
    {
        $this->authorizeManage($request, $guard);
        $before = (array) DB::table('customer_tiers')->whereNull('deleted_at')->where('id', $id)->first(['name', 'price_type', 'discount_pct', 'is_active', 'sort_order']);
        abort_if($before === [], 404);
        $data = $this->validated($request);
        DB::table('customer_tiers')->where('id', $id)->update($data + ['updated_at' => now()]);
        AuditLog::record('customer_tier.update', ['customer_tier', $id], AuditLog::diff($before, $data));

        return response()->json(['success' => true, 'tiers' => $this->tiers()]);
    }

    public function destroy(Request $request, int $id, SaleGuard $guard)
    {
        $this->authorizeManage($request, $guard);
        $name = DB::table('customer_tiers')->whereNull('deleted_at')->where('id', $id)->value('name');
        abort_if($name === null, 404);
        DB::transaction(function () use ($id) {
            DB::table('customer_tiers')->where('id', $id)->update(['deleted_at' => now()]);
            DB::table('clients')->where('customer_tier_id', $id)->update(['customer_tier_id' => null]);
            if (CustomerTierPricing::branchReady()) {
                DB::table('warehouses')->where('customer_tier_id', $id)->update(['customer_tier_id' => null]);
            }
            if (CustomerTierPricing::itemPricesReady()) {
                DB::table('product_tier_prices')->where('customer_tier_id', $id)->delete();
            }
        });
        AuditLog::record('customer_tier.delete', ['customer_tier', $id], ['before' => ['name' => $name]]);

        return response()->json(['success' => true, 'tiers' => $this->tiers()]);
    }

    private function tiers(): array
    {
        if (! CustomerTierPricing::ready()) {
            return [];
        }
        $counts = DB::table('clients')->whereNull('deleted_at')->whereNotNull('customer_tier_id')
            ->groupBy('customer_tier_id')->selectRaw('customer_tier_id, COUNT(*) as n')->pluck('n', 'customer_tier_id');

        return DB::table('customer_tiers')->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name', 'price_type', 'discount_pct', 'is_active', 'sort_order'])
            ->map(fn ($t) => [
                'id' => (int) $t->id, 'name' => $t->name, 'price_type' => $t->price_type,
                'discount_pct' => (float) $t->discount_pct, 'is_active' => (bool) $t->is_active,
                'sort_order' => (int) $t->sort_order, 'clients_count' => (int) ($counts[$t->id] ?? 0),
            ])->values()->all();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'price_type' => 'required|in:retail,wholesale',
            'discount_pct' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        return [
            'name' => trim($data['name']),
            'price_type' => $data['price_type'],
            'discount_pct' => round((float) ($data['discount_pct'] ?? 0), 2),
            'is_active' => array_key_exists('is_active', $data) ? (int) (bool) $data['is_active'] : 1,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];
    }

    private function authorizeManage(Request $request, SaleGuard $guard): void
    {
        abort_unless($guard->can($request->user('api'), 'setting_system'), 403, __('sales_features.tier_forbidden'));
    }
}
