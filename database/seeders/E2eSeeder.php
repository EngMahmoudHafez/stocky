<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\User;
use App\Services\CashRegisterService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Data for the Playwright smoke tests (tests/e2e). Runs on top of the Iraqi
 * demo seed: gives the demo cashier and manager known test passwords, and the
 * cashier a cash drawer with an open shift, so a cash sale can go through from the POS,
 * and turns on multi-pack selling with one scannable pack of three.
 *
 * Refuses to run unless the database name ends in "_e2e", so it can never
 * touch a real or development database.
 */
class E2eSeeder extends Seeder
{
    public const CASHIER_EMAIL = 'cashier@iraqi.example';

    public const MANAGER_EMAIL = 'manager@iraqi.example';

    // Test-only passwords for the throwaway e2e database.
    public const CASHIER_PASSWORD = 'e2e-cashier-only';

    public const MANAGER_PASSWORD = 'e2e-manager-only';

    public const PACK_VARIANT = 'IQ-TEE-CRM-L';

    public const PACK_BARCODE = 'IQ-TEE-CRM-L-PK3';

    /** A wholesale customer and the piece's own wholesale price (tests/e2e/price-levels.spec.js). */
    public const LEVEL_CLIENT = 'سلمى ياسر';

    public const LEVEL_PRICE = 280;

    /** A branch whose walk-in customers buy at «VIP» (retail − 5 %). */
    public const LEVEL_BRANCH = 'فرع المنصورة';

    public function run(): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_e2e')) {
            throw new RuntimeException("E2eSeeder only runs on a *_e2e database, not [{$database}].");
        }

        // Reference data the hosting install imports from SQL before the demo seed.
        $this->call([CurrencySeeder::class, PermissionsSeeder::class, PaymentMethodsSeeder::class, TranslationSeeder::class]);
        $this->call(IraqiDemoSeeder::class);

        $cashier = User::where('email', self::CASHIER_EMAIL)->firstOrFail();
        $cashier->forceFill(['password' => Hash::make(self::CASHIER_PASSWORD)])->save();
        User::where('email', self::MANAGER_EMAIL)->firstOrFail()
            ->forceFill(['password' => Hash::make(self::MANAGER_PASSWORD)])->save();

        $warehouseId = (int) DB::table('user_warehouse')->where('user_id', $cashier->id)->value('warehouse_id');

        // Multi-pack selling with a scannable pack (tests/e2e/packs.spec.js).
        DB::table('settings')->update(['enable_multi_pack_selling' => 1]);
        $variant = DB::table('product_variants')->where('code', self::PACK_VARIANT)->whereNull('deleted_at')->first(['id', 'product_id', 'price']);
        $now = now();
        DB::table('product_packs')->insert([
            ['product_id' => $variant->product_id, 'product_variant_id' => $variant->id, 'name' => 'قطعة', 'barcode' => null, 'multiplier' => 1, 'price' => $variant->price, 'is_active' => 1, 'is_default' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['product_id' => $variant->product_id, 'product_variant_id' => $variant->id, 'name' => 'باكت 3', 'barcode' => self::PACK_BARCODE, 'multiplier' => 3, 'price' => 990, 'is_active' => 1, 'is_default' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Price levels: a «جملة» customer and the piece's own «جملة» price.
        $wholesale = (int) DB::table('customer_tiers')->whereNull('deleted_at')->where('name', 'جملة')->value('id');
        DB::table('clients')->where('name', self::LEVEL_CLIENT)->update(['customer_tier_id' => $wholesale]);
        DB::table('product_tier_prices')->insert([
            'customer_tier_id' => $wholesale, 'product_id' => $variant->product_id, 'product_variant_id' => $variant->id,
            'price' => self::LEVEL_PRICE, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $vip = (int) DB::table('customer_tiers')->whereNull('deleted_at')->where('name', 'VIP')->value('id');
        DB::table('warehouses')->where('name', self::LEVEL_BRANCH)->update(['customer_tier_id' => $vip]);

        $drawer = Account::create([
            'account_num' => 'E2E-DRAWER', 'account_name' => 'درج الكاشير (اختبار)',
            'initial_balance' => 0, 'balance' => 0, 'note' => 'e2e',
            'account_type' => 'cashier', 'cashier_id' => $cashier->id,
        ]);

        app(CashRegisterService::class)->open($cashier, [
            'warehouse_id' => $warehouseId, 'account_id' => $drawer->id, 'opening_balance' => 0,
        ]);
    }
}
