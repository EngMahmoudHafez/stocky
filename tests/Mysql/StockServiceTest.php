<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\Unit;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockServiceTest extends MysqlTestCase
{
    private StockService $stock;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stock = app(StockService::class);
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->signIn($this->owner());
    }

    public function test_deducts_and_writes_a_ledger_row(): void
    {
        $after = DB::transaction(fn () => $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -2, 'sale', 77));

        $this->assertSame(3.0, $after);
        $this->assertSame(3.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $this->item['variant'], 'quantity' => -2, 'quantity_after' => 3,
            'document_type' => 'sale', 'document_id' => 77, 'user_id' => auth()->id(),
        ]);
    }

    public function test_refuses_to_sell_more_than_available(): void
    {
        try {
            DB::transaction(fn () => $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -6, 'sale', 1));
            $this->fail('expected a stock error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
        }
        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_overselling_setting_or_explicit_option_allows_negative(): void
    {
        DB::transaction(fn () => $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -6, 'sale_return_reversal', 1, ['allow_negative' => true]));
        $this->assertSame(-1.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));

        DB::table('pos_settings')->update(['allow_overselling' => 1]);
        DB::transaction(fn () => $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -1, 'sale', 2));
        $this->assertSame(-2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
    }

    public function test_adding_to_a_warehouse_without_a_row_creates_it(): void
    {
        DB::transaction(fn () => $this->stock->move($this->b['other'], $this->item['product'], $this->item['variant'], 4, 'purchase', 9));

        $this->assertSame(4.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['other']));
    }

    public function test_services_never_touch_stock(): void
    {
        DB::table('products')->where('id', $this->item['product'])->update(['type' => 'is_service']);

        DB::transaction(fn () => $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -50, 'sale', 3));

        $this->assertSame(5.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_unit_conversion(): void
    {
        $box = new Unit(['operator' => '*', 'operator_value' => 12]);
        $gram = new Unit(['operator' => '/', 'operator_value' => 1000]);

        $this->assertSame(24.0, $this->stock->toBaseUnits(2, $box));
        $this->assertSame(0.5, $this->stock->toBaseUnits(500, $gram));
        $this->assertSame(36.0, $this->stock->toBaseUnits(3, $box->forceFill(['operator' => '*', 'operator_value' => 1]), 12));
    }

    public function test_must_run_inside_a_transaction(): void
    {
        // RefreshDatabase wraps the test in one transaction; leave it to check the guard.
        DB::rollBack();
        try {
            $this->expectException(\LogicException::class);
            $this->stock->move($this->b['warehouse'], $this->item['product'], $this->item['variant'], -1, 'sale', 1);
        } finally {
            DB::beginTransaction();
        }
    }
}
