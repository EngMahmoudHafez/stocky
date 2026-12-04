<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Database\Seeders\PermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Base for tests that need the real schema (sales, stock, payments…).
 * RefreshDatabase loads database/schema/mysql-schema.sql into the *_testing
 * database once per run, then wraps each test in a transaction.
 */
abstract class MysqlTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) DB::connection()->getDatabaseName();
        if (DB::connection()->getDriverName() !== 'mysql' || ! preg_match('/_testing(_[a-z0-9]+)?$/', $database)) {
            $this->fail("Refusing to run: database '{$database}' is not a *_testing MySQL database.");
        }
    }

    /** Owner-role user holding every permission (seeded + any extra names). */
    protected function owner(array $extraPermissions = []): User
    {
        if (! DB::table('permissions')->exists()) {
            $this->seed(PermissionsSeeder::class);
        }
        foreach ($extraPermissions as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name]);
        }
        $roleId = DB::table('roles')->insertGetId(['name' => 'Owner', 'label' => 'Owner', 'status' => 1]);
        DB::table('permission_role')->insert(
            DB::table('permissions')->pluck('id')->map(fn ($id) => ['permission_id' => $id, 'role_id' => $roleId])->all()
        );

        return $this->userWithRole($roleId, ['is_all_warehouses' => 1, 'record_view' => 1]);
    }

    /** User whose role has only the given permissions (e.g. a branch cashier). */
    protected function userWith(array $permissions, array $attributes = []): User
    {
        if (! DB::table('permissions')->exists()) {
            $this->seed(PermissionsSeeder::class);
        }
        $roleId = DB::table('roles')->insertGetId(['name' => 'Role '.uniqid(), 'label' => 'Role', 'status' => 1]);
        foreach ($permissions as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name]);
            DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => DB::table('permissions')->where('name', $name)->value('id')]);
        }

        return $this->userWithRole($roleId, $attributes + ['is_all_warehouses' => 0, 'record_view' => 0]);
    }

    private function userWithRole(int $roleId, array $attributes): User
    {
        $id = DB::table('users')->insertGetId($attributes + [
            'firstname' => 'Test', 'lastname' => 'User', 'username' => 'user'.uniqid(),
            'email' => uniqid('u').'@example.test', 'password' => bcrypt('x'),
            'role_id' => $roleId, 'statut' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('role_user')->insert(['user_id' => $id, 'role_id' => $roleId]);

        return User::findOrFail($id);
    }

    /** Sign in through the API guard the SPA uses. */
    protected function signIn(User $user): User
    {
        Passport::actingAs($user, [], 'api');

        return $user;
    }

    /** Minimal retail setup: settings, currency, unit, warehouse(s), customer, cash/card methods. */
    protected function retailBasics(): array
    {
        $currency = DB::table('currencies')->insertGetId(['code' => 'EGP', 'name' => 'Egyptian Pound', 'symbol' => 'ج.م']);
        $warehouse = DB::table('warehouses')->insertGetId(['name' => 'فرع الزرقا']);
        $other = DB::table('warehouses')->insertGetId(['name' => 'المخزن الرئيسي']);
        DB::table('settings')->insert(['currency_id' => $currency, 'CompanyName' => 'Test', 'email' => 'shop@example.test', 'warehouse_id' => $warehouse, 'sale_prefix' => 'SL']);
        DB::table('pos_settings')->insert(['note_customer' => 'Thanks', 'allow_overselling' => 0]);
        $unit = DB::table('units')->insertGetId(['name' => 'قطعة', 'ShortName' => 'قطعة', 'operator' => '*', 'operator_value' => 1]);
        $category = DB::table('categories')->insertGetId(['name' => 'تيشيرتات', 'code' => 'TS']);
        $client = DB::table('clients')->insertGetId(['name' => 'عميل الفرع', 'code' => 1, 'email' => 'walkin@example.test', 'phone' => '0']);
        $cash = DB::table('payment_methods')->insertGetId(['name' => 'نقدي', 'is_cash' => 1]);
        $card = DB::table('payment_methods')->insertGetId(['name' => 'بطاقة', 'is_cash' => 0]);

        return compact('currency', 'warehouse', 'other', 'unit', 'category', 'client', 'cash', 'card');
    }

    /** A product with one variant stocked in a warehouse. Returns ids. */
    protected function stockedVariant(int $warehouseId, int $unitId, float $qty, float $price = 349.0, array $productAttrs = []): array
    {
        $productAttrs += ['category_id' => DB::table('categories')->value('id') ?? DB::table('categories')->insertGetId(['name' => 'عام', 'code' => 'GEN'])];
        $product = DB::table('products')->insertGetId($productAttrs + [
            'type' => 'is_variant', 'code' => uniqid('P'), 'name' => 'تيشيرت قطن', 'Type_barcode' => 'CODE128',
            'cost' => 150, 'price' => $price, 'unit_id' => $unitId, 'unit_sale_id' => $unitId, 'unit_purchase_id' => $unitId,
            'TaxNet' => 0, 'tax_method' => '1', 'is_variant' => 1, 'is_active' => 1,
        ]);
        $variant = DB::table('product_variants')->insertGetId([
            'product_id' => $product, 'name' => 'أسود / M', 'code' => uniqid('V'), 'cost' => 150, 'price' => $price, 'color' => 'أسود', 'size' => 'M',
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $product, 'warehouse_id' => $warehouseId, 'product_variant_id' => $variant, 'qte' => $qty, 'manage_stock' => 1,
        ]);

        return compact('product', 'variant');
    }

    protected function stockOf(int $productId, ?int $variantId, int $warehouseId): float
    {
        return (float) DB::table('product_warehouse')
            ->where(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'product_variant_id' => $variantId])
            ->whereNull('deleted_at')->value('qte');
    }
}
