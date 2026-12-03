<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class InventoryOpeningStockTest extends MysqlTestCase
{
    use InventoryHelpers;

    private array $b;

    private array $item;

    private array $single;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
        $this->single = $this->stockedSingle($this->b['warehouse'], $this->b['unit'], 4);
    }

    private function xlsx(array $rows): UploadedFile
    {
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'os').'.xlsx';
        (new Xlsx($sheet))->save($path);

        return new UploadedFile($path, 'opening.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function singleCode(): string
    {
        return (string) DB::table('products')->where('id', $this->single['product'])->value('code');
    }

    public function test_reimporting_sets_the_balance_instead_of_adding(): void
    {
        $this->signIn($this->owner());
        $file = fn () => $this->xlsx([['product_code', 'qty'], [$this->singleCode(), 10]]);

        $this->post('/api/opening-stock/import/single', ['warehouse_id' => $this->b['warehouse'], 'products' => $file()])
            ->assertOk()->assertJson(['status' => true]);
        $this->assertSame(10.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));

        $this->post('/api/opening-stock/import/single', ['warehouse_id' => $this->b['warehouse'], 'products' => $file()])
            ->assertOk()->assertJson(['status' => true]);
        $this->assertSame(10.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));

        // the auto adjustment records the change (4 -> 10 = add 6), the ledger too
        $this->assertDatabaseHas('adjustment_details', ['product_id' => $this->single['product'], 'quantity' => 6, 'type' => 'add']);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->single['product'], 'quantity' => 6, 'quantity_after' => 10]);
    }

    public function test_variant_import_sets_the_balance_and_can_lower_it(): void
    {
        $this->signIn($this->owner());
        $pcode = DB::table('products')->where('id', $this->item['product'])->value('code');
        $vcode = DB::table('product_variants')->where('id', $this->item['variant'])->value('code');

        $this->post('/api/opening-stock/import/variants', ['warehouse_id' => $this->b['warehouse'],
            'products' => $this->xlsx([['product_code', 'variant_code', 'qty'], [$pcode, $vcode, 2]])])
            ->assertOk()->assertJson(['status' => true]);

        $this->assertSame(2.0, $this->stockOf($this->item['product'], $this->item['variant'], $this->b['warehouse']));
        $this->assertDatabaseHas('adjustment_details', ['product_variant_id' => $this->item['variant'], 'quantity' => 3, 'type' => 'sub']);
    }

    public function test_negative_quantities_are_rejected(): void
    {
        $this->signIn($this->owner());

        $this->post('/api/opening-stock/import/single', ['warehouse_id' => $this->b['warehouse'],
            'products' => $this->xlsx([['product_code', 'qty'], [$this->singleCode(), -3]])])
            ->assertJson(['status' => false]);

        $this->assertSame(4.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));
    }

    public function test_branch_user_cannot_import_into_another_branch(): void
    {
        $this->signIn($this->branchUser(['opening_stock_import'], [$this->b['other']]));

        $this->post('/api/opening-stock/import/single', ['warehouse_id' => $this->b['warehouse'],
            'products' => $this->xlsx([['product_code', 'qty'], [$this->singleCode(), 50]])], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(4.0, $this->stockOf($this->single['product'], null, $this->b['warehouse']));
    }
}
