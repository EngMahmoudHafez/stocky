<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Payload builders and cash-drawer setup shared by the Sales/Pos/Returns tests. */
trait SalesPosHelpers
{
    /** A general (non-drawer) account for card payments. */
    protected function bankAccount(float $balance = 0): int
    {
        return DB::table('accounts')->insertGetId([
            'account_num' => uniqid('B'), 'account_name' => 'بنك', 'initial_balance' => $balance,
            'balance' => $balance, 'account_type' => 'general',
        ]);
    }

    /** Opens a cash shift for the user: a cashier drawer account + an open register. */
    protected function openRegister(User $user, int $warehouseId, float $cash = 0): array
    {
        $account = DB::table('accounts')->insertGetId([
            'account_num' => uniqid('D'), 'account_name' => 'درج', 'initial_balance' => $cash,
            'balance' => $cash, 'account_type' => 'cashier', 'cashier_id' => $user->id,
        ]);
        $register = DB::table('cash_registers')->insertGetId([
            'user_id' => $user->id, 'warehouse_id' => $warehouseId, 'opening_balance' => $cash,
            'opened_at' => now()->subMinute(), 'status' => 'open', 'account_id' => $account,
        ]);

        return compact('account', 'register');
    }

    protected function line(array $item, int $unit, float $qty, float $price = 349, array $extra = []): array
    {
        return $extra + [
            'product_id' => $item['product'], 'product_variant_id' => $item['variant'], 'product_type' => 'is_variant',
            'quantity' => $qty, 'sale_unit_id' => $unit, 'Unit_price' => $price, 'Net_price' => $price,
            'discount' => 0, 'discount_Method' => '2', 'DiscountNet' => 0, 'taxe' => 0, 'tax_percent' => 0,
            'tax_method' => '1', 'subtotal' => round($qty * $price, 2), 'serial_numbers' => [], 'batches' => [],
        ];
    }

    /** POS payload paid by card (no drawer needed). */
    protected function posPayload(array $b, array $lines, float $grandTotal, array $payments, array $extra = []): array
    {
        return $extra + [
            'client_id' => $b['client'], 'warehouse_id' => $b['warehouse'], 'tax_rate' => 0, 'TaxNet' => 0,
            'discount' => 0, 'discount_Method' => '2', 'shipping' => 0, 'notes' => '',
            'details' => $lines, 'GrandTotal' => $grandTotal, 'payments' => $payments,
            'payment_note' => '', 'discount_from_points' => 0, 'used_points' => 0,
        ];
    }

    protected function salePayload(array $b, array $lines, float $grandTotal, array $extra = []): array
    {
        return $extra + [
            'date' => now()->toDateString(), 'client_id' => $b['client'], 'warehouse_id' => $b['warehouse'],
            'statut' => 'completed', 'notes' => '', 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0,
            'discount_Method' => '2', 'shipping' => 0, 'GrandTotal' => $grandTotal,
            'details' => $lines, 'payment' => ['status' => 'pending'], 'payments' => [], 'amount' => 0, 'change' => 0,
        ];
    }

    protected function cardPayment(array $b, float $amount, ?int $account = null): array
    {
        return ['amount' => $amount, 'payment_method_id' => $b['card'], 'account_id' => $account ?? $this->bankAccount()];
    }

    protected function lastSaleId(): int
    {
        return (int) DB::table('sales')->max('id');
    }
}
