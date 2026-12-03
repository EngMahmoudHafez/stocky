<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Store admin writes need their own permission, not just "view store settings". */
class StorePermissionsTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private const NEW = ['store_orders_manage', 'store_refunds_manage', 'store_catalog_manage', 'store_settings_manage'];

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->storeSettings([$this->b['warehouse']]);
        foreach (self::NEW as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name]);
        }
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_05_300004_add_store_manage_permissions.php');
    }

    private function order(): int
    {
        $item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);

        return (int) $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'qty' => 1, 'price' => 349],
        ])->id;
    }

    public function test_view_only_user_can_list_but_not_change_orders(): void
    {
        $id = $this->order();
        $this->signIn($this->userWith(['Store_settings_view']));

        $this->getJson('/api/store/orders')->assertOk();
        $this->patchJson("/api/store/orders/{$id}", ['status' => 'cancelled'])->assertForbidden();
        $this->postJson('/api/store/coupons', ['code' => 'X1', 'type' => 'fixed', 'value' => 5])->assertForbidden();
        $this->postJson('/api/store/tax-rates', ['name' => 'VAT', 'country' => 'Egypt', 'rate' => 14])->assertForbidden();
    }

    public function test_orders_permission_allows_order_changes_only(): void
    {
        $id = $this->order();
        $this->signIn($this->userWith(['Store_settings_view', 'store_orders_manage']));

        $this->patchJson("/api/store/orders/{$id}", ['status' => 'cancelled'])->assertOk();
        $this->postJson('/api/store/tax-rates', ['name' => 'VAT', 'country' => 'Egypt', 'rate' => 14])->assertForbidden();
    }

    public function test_migration_grants_the_new_permissions_to_store_settings_roles(): void
    {
        $user = $this->userWith(['Store_settings_view']);
        $cashier = $this->userWith(['Sales_view']);

        $this->migration()->up();

        $granted = fn ($u) => DB::table('permission_role')->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('role_id', $u->role_id)->whereIn('permissions.name', self::NEW)->count();
        $this->assertSame(4, $granted($user));
        $this->assertSame(0, $granted($cashier));

        $this->migration()->up(); // idempotent
        $this->assertSame(4, $granted($user));
        $this->assertSame(4, DB::table('permissions')->whereIn('name', self::NEW)->count());
    }
}
