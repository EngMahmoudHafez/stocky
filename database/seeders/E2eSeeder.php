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
 * cashier a cash drawer with an open shift, so a cash sale can go through from the POS.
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
