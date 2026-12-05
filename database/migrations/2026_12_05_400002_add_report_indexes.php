<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for date-range reports, the dashboard and customer/product lookup.
 * Each one is created only when no existing index already starts with the
 * same columns (several installs already have some of them).
 */
return new class extends Migration
{
    private const INDEXES = [
        ['sales', ['date'], 'sales_date_index'],
        ['sales', ['warehouse_id', 'statut', 'date'], 'sales_warehouse_statut_date_index'],
        ['sales', ['client_id'], 'sales_client_id_index'],
        ['payment_sales', ['date'], 'payment_sales_date_index'],
        ['purchases', ['date'], 'purchases_date_index'],
        ['expenses', ['date'], 'expenses_date_index'],
        ['sale_details', ['sale_id'], 'sale_details_sale_id_index'],
        ['products', ['code'], 'products_code_index'],
        ['product_variants', ['code'], 'product_variants_code_index'],
        ['clients', ['name'], 'clients_name_index'],
        ['clients', ['phone'], 'clients_phone_index'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns, $name]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns) || $this->covered($table, $columns)) {
                continue;
            }
            Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, , $name]) {
            if (Schema::hasTable($table) && collect(Schema::getIndexes($table))->contains(fn ($i) => $i['name'] === $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }

    /** An existing index whose leading columns are exactly $columns already serves these queries. */
    private function covered(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            fn ($index) => array_slice(array_map('strtolower', $index['columns']), 0, count($columns)) === array_map('strtolower', $columns)
        );
    }
};
