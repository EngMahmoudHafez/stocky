<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * Row-level fixtures for finance / HR / report tests: documents are inserted
 * directly so each test controls exact totals, dates and warehouses.
 */
abstract class FinanceTestCase extends MysqlTestCase
{
    /** A sale with one line per [product, variant, qty, price] entry. */
    protected function sale(array $b, array $lines, array $attrs = []): int
    {
        $userId = $attrs['user_id'] ?? DB::table('users')->value('id');
        $subtotal = array_sum(array_map(fn ($l) => $l[2] * $l[3], $lines));
        $tax = (float) ($attrs['TaxNet'] ?? 0);
        $shipping = (float) ($attrs['shipping'] ?? 0);
        $date = $attrs['date'] ?? now()->toDateString();
        $id = DB::table('sales')->insertGetId(array_merge([
            'user_id' => $userId, 'date' => $date, 'Ref' => uniqid('SL'), 'client_id' => $b['client'],
            'warehouse_id' => $b['warehouse'], 'statut' => 'completed', 'payment_statut' => 'unpaid',
            'GrandTotal' => $subtotal + $tax + $shipping, 'TaxNet' => $tax, 'shipping' => $shipping,
            'discount' => 0, 'paid_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ], $attrs, ['user_id' => $userId, 'date' => $date]));
        foreach ($lines as [$product, $variant, $qty, $price]) {
            DB::table('sale_details')->insert([
                'date' => $date, 'sale_id' => $id, 'product_id' => $product, 'product_variant_id' => $variant,
                'price' => $price, 'total' => $qty * $price, 'quantity' => $qty, 'sale_unit_id' => $b['unit'],
                'TaxNet' => 0, 'discount' => 0,
            ]);
        }

        return $id;
    }

    protected function saleReturn(array $b, ?int $saleId, array $lines, array $attrs = []): int
    {
        $userId = $attrs['user_id'] ?? DB::table('users')->value('id');
        $subtotal = array_sum(array_map(fn ($l) => $l[2] * $l[3], $lines));
        $id = DB::table('sale_returns')->insertGetId(array_merge([
            'user_id' => $userId, 'date' => now()->toDateString(), 'Ref' => uniqid('RT'), 'client_id' => $b['client'],
            'sale_id' => $saleId, 'warehouse_id' => $b['warehouse'], 'GrandTotal' => $subtotal, 'TaxNet' => 0,
            'shipping' => 0, 'discount' => 0, 'paid_amount' => 0, 'payment_statut' => 'unpaid', 'statut' => 'received',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
        foreach ($lines as [$product, $variant, $qty, $price]) {
            DB::table('sale_return_details')->insert([
                'sale_return_id' => $id, 'product_id' => $product, 'product_variant_id' => $variant,
                'price' => $price, 'total' => $qty * $price, 'quantity' => $qty, 'sale_unit_id' => $b['unit'],
            ]);
        }

        return $id;
    }

    protected function salePayment(int $saleId, float $amount, int $methodId, array $attrs = []): int
    {
        return DB::table('payment_sales')->insertGetId(array_merge([
            'user_id' => DB::table('users')->value('id'), 'date' => now()->toDateString(), 'Ref' => uniqid('PS'),
            'sale_id' => $saleId, 'montant' => $amount, 'change' => 0, 'payment_method_id' => $methodId,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    protected function expenseCategory(string $name = 'إيجار'): int
    {
        return DB::table('expense_categories')->insertGetId([
            'user_id' => DB::table('users')->value('id'), 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function expense(int $warehouseId, float $amount, array $attrs = []): int
    {
        return DB::table('expenses')->insertGetId(array_merge([
            'date' => now()->toDateString(), 'Ref' => uniqid('EXP'), 'user_id' => DB::table('users')->value('id'),
            'expense_category_id' => $attrs['expense_category_id'] ?? $this->expenseCategory(), 'warehouse_id' => $warehouseId,
            'details' => 'test', 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    protected function account(float $balance = 0, array $attrs = []): int
    {
        return DB::table('accounts')->insertGetId(array_merge([
            'account_num' => uniqid('A'), 'account_name' => 'خزنة', 'initial_balance' => $balance, 'balance' => $balance,
            'account_type' => 'general', 'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
    }

    protected function assignWarehouses(int $userId, array $warehouseIds): void
    {
        foreach ($warehouseIds as $id) {
            DB::table('user_warehouse')->insert(['user_id' => $userId, 'warehouse_id' => $id]);
        }
    }

    /** An employee on a shift; $shift maps day => [in, out] (e.g. ['monday' => ['11:00', '19:00']]). */
    protected function employee(array $shift = [], array $attrs = []): array
    {
        $company = DB::table('companies')->insertGetId(['name' => 'ELERAKY']);
        $department = DB::table('departments')->insertGetId(['department' => 'المبيعات', 'company_id' => $company]);
        $designation = DB::table('designations')->insertGetId(['designation' => 'بائع', 'company_id' => $company, 'department_id' => $department]);
        $row = ['company_id' => $company, 'name' => 'وردية'];
        foreach ($shift as $day => [$in, $out]) {
            $row[$day.'_in'] = $in;
            $row[$day.'_out'] = $out;
        }
        $officeShift = DB::table('office_shifts')->insertGetId($row);
        $employee = DB::table('employees')->insertGetId(array_merge([
            'firstname' => 'أحمد', 'lastname' => 'علي', 'username' => uniqid('emp'), 'gender' => 'male',
            'company_id' => $company, 'department_id' => $department, 'designation_id' => $designation,
            'office_shift_id' => $officeShift, 'remaining_leave' => 21, 'total_leave' => 21,
        ], $attrs));

        return compact('company', 'department', 'designation', 'officeShift', 'employee');
    }

    protected function balanceOf(int $accountId): float
    {
        return round((float) DB::table('accounts')->where('id', $accountId)->value('balance'), 2);
    }
}
