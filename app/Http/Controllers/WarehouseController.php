<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Inventory\DeleteGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    // ----------- GET ALL  Warehouse --------------\\

    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', Warehouse::class);

        // How many items do you want to display.
        $perPage = $request->limit;
        $pageStart = \Request::get('page', 1);
        // Start displaying items from this number;
        $offSet = ($pageStart * $perPage) - $perPage;
        $order = $request->SortField;
        $dir = $request->SortType;

        $warehouses = Warehouse::where('deleted_at', '=', null)

        // Search With Multiple Param
            ->where(function ($query) use ($request) {
                return $query->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('name', 'LIKE', "%{$request->search}%")
                        ->orWhere('mobile', 'LIKE', "%{$request->search}%")
                        ->orWhere('country', 'LIKE', "%{$request->search}%")
                        ->orWhere('city', 'LIKE', "%{$request->search}%")
                        ->orWhere('zip', 'LIKE', "%{$request->search}%")
                        ->orWhere('email', 'LIKE', "%{$request->search}%");
                });
            });
        $totalRows = $warehouses->count();
        if ($perPage == '-1') {
            $perPage = $totalRows;
        }
        $warehouses = $warehouses->offset($offSet)
            ->limit($perPage)
            ->orderBy($order, $dir)
            ->get();

        return response()->json([
            'warehouses' => $warehouses,
            'totalRows' => $totalRows,
        ]);
    }

    // ----------- Store new Warehouse --------------\\

    public function store(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'create', Warehouse::class);

        request()->validate([
            'name' => 'required',
        ]);

        \DB::transaction(function () use ($request) {

            $Warehouse = new Warehouse;
            $Warehouse->name = $request['name'];
            $Warehouse->mobile = $request['mobile'];
            $Warehouse->country = $request['country'];
            $Warehouse->city = $request['city'];
            $Warehouse->zip = $request['zip'];
            $Warehouse->email = $request['email'];
            $Warehouse->save();
            $this->saveBranchTier($request, (int) $Warehouse->id);

            $products = Product::where('deleted_at', '=', null)->get(['id', 'type']);

            if ($products) {
                foreach ($products as $product) {
                    $product_warehouse = [];
                    $Product_Variants = ProductVariant::where('product_id', $product->id)
                        ->where('deleted_at', null)
                        ->get();

                    if ($Product_Variants->isNotEmpty()) {
                        foreach ($Product_Variants as $product_variant) {

                            $product_warehouse[] = [
                                'product_id' => $product->id,
                                'warehouse_id' => $Warehouse->id,
                                'product_variant_id' => $product_variant->id,
                                'manage_stock' => $product->type == 'is_service' ? 0 : 1,
                            ];
                        }
                    } else {
                        $product_warehouse[] = [
                            'product_id' => $product->id,
                            'warehouse_id' => $Warehouse->id,
                            'product_variant_id' => null,
                            'manage_stock' => $product->type == 'is_service' ? 0 : 1,
                        ];
                    }

                    product_warehouse::insert($product_warehouse);
                }
            }

        }, 10);

        return response()->json(['success' => true]);
    }

    // ------------ function show -----------\\

    public function show($id)
    {
        //

    }

    // -----------Update Warehouse --------------\\

    public function update(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'update', Warehouse::class);

        request()->validate([
            'name' => 'required',
        ]);

        Warehouse::whereId($id)->update([
            'name' => $request['name'],
            'mobile' => $request['mobile'],
            'country' => $request['country'],
            'city' => $request['city'],
            'zip' => $request['zip'],
            'email' => $request['email'],
        ]);
        $this->saveBranchTier($request, (int) $id);

        return response()->json(['success' => true]);
    }

    /**
     * The branch's price level (customers without their own level pay it at
     * this branch). It changes selling prices, so it needs the same right as
     * editing the levels (setting_system); without it the field is ignored.
     */
    private function saveBranchTier(Request $request, int $warehouseId): void
    {
        if (! $request->exists('customer_tier_id') || ! \App\Services\CustomerTierPricing::branchReady()) {
            return;
        }
        $user = $request->user('api');
        if (! app(\App\Services\SaleGuard::class)->can($user, 'setting_system')) {
            return;
        }
        $tierId = $request->integer('customer_tier_id') ?: null;
        if ($tierId && ! \DB::table('customer_tiers')->whereNull('deleted_at')->where('id', $tierId)->exists()) {
            abort(422, app()->getLocale() === 'en' ? 'Unknown price level.' : 'شريحة الأسعار دي مش موجودة.');
        }
        $before = \DB::table('warehouses')->where('id', $warehouseId)->value('customer_tier_id');
        if ((int) $before === (int) $tierId) {
            return;
        }
        \DB::table('warehouses')->where('id', $warehouseId)->update(['customer_tier_id' => $tierId]);
        \App\Services\AuditLog::record('warehouse.customer_tier', ['warehouse', $warehouseId], ['before' => ['customer_tier_id' => $before], 'after' => ['customer_tier_id' => $tierId]]);
    }

    // ----------- Delete  Warehouse --------------\\

    public function destroy(Request $request, $id)
    {
        $this->authorizeForUser($request->user('api'), 'delete', Warehouse::class);

        // Deleting used to soft-delete the stock rows with their quantities:
        // refused (422) while the warehouse holds stock or has open transfers.
        DeleteGuard::warehouse((int) $id);

        \DB::transaction(function () use ($id) {

            Warehouse::whereId($id)->update([
                'deleted_at' => Carbon::now(),
            ]);

            product_warehouse::where('warehouse_id', $id)->update([
                'deleted_at' => Carbon::now(),
            ]);

        }, 10);

        return response()->json(['success' => true]);
    }

    // -------------- Delete by selection  ---------------\\

    public function delete_by_selection(Request $request)
    {

        $this->authorizeForUser($request->user('api'), 'delete', Warehouse::class);

        $request->validate(['selectedIds' => ['required', 'array'], 'selectedIds.*' => ['integer']]);
        foreach ($request->selectedIds as $warehouse_id) {
            DeleteGuard::warehouse((int) $warehouse_id);
        }

        \DB::transaction(function () use ($request) {
            $selectedIds = $request->selectedIds;
            foreach ($selectedIds as $warehouse_id) {
                Warehouse::whereId($warehouse_id)->update([
                    'deleted_at' => Carbon::now(),
                ]);

                product_warehouse::where('warehouse_id', $warehouse_id)->update([
                    'deleted_at' => Carbon::now(),
                ]);
            }

        }, 10);

        return response()->json(['success' => true]);
    }

    // ----------- GET ALL  Warehouse --------------\\

    public function Get_Warehouses()
    {
        $Warehouses = Warehouse::where('deleted_at', '=', null)->get();

        return response()->json($Warehouses);
    }
}
