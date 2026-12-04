<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * products/import/color-size: rows sharing a product code (or name) with
 * colour / size columns become ONE variant product with one variant per row.
 * The existing single/variant/service importers are untouched.
 */
class Phase4FormsColorSizeImportTest extends MysqlTestCase
{
    private const HEADINGS = ['product_name', 'product_code', 'category', 'unit', 'brand', 'color', 'size', 'variant_code', 'cost', 'price', 'variant_cost', 'variant_price', 'variant_min_price'];

    private function xlsx(array $rows, array $headings = self::HEADINGS): UploadedFile
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([$headings, ...$rows], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($sheet->getParent()))->save($path);

        return new UploadedFile($path, 'products.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function import(UploadedFile $file)
    {
        return $this->post('/api/products/import/color-size', ['products' => $file], ['Accept' => 'application/json']);
    }

    public function test_rows_sharing_a_code_become_one_product_with_variants(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());

        $file = $this->xlsx([
            ['تيشيرت بولو', 'POLO-1', 'تيشيرتات', 'قطعة', 'العراقي', 'أسود', 'M', 'POLO-1-BM', 150, 349, null, null, 300],
            ['تيشيرت بولو', 'POLO-1', 'تيشيرتات', 'قطعة', 'العراقي', 'أسود', 'L', '', 150, 349, null, null, null],
            // later rows may leave the product columns blank
            ['', 'POLO-1', '', '', '', 'أبيض', 'XL', '', null, null, 160, 379, null],
            ['بنطلون جينز', 'JN-1', 'بناطيل', 'قطعة', '', 'أزرق', '32', '', 200, 499, null, null, null],
        ]);

        $this->import($file)->assertOk()->assertJson(['status' => true, 'products' => 2, 'variants' => 4]);

        $polo = DB::table('products')->where('code', 'POLO-1')->first();
        $this->assertSame('is_variant', $polo->type);
        $this->assertSame(1, (int) $polo->is_variant);
        $variants = DB::table('product_variants')->where('product_id', $polo->id)->orderBy('id')->get();
        $this->assertCount(3, $variants);
        $this->assertSame(['أسود / M', 'أسود / L', 'أبيض / XL'], $variants->pluck('name')->all());
        $this->assertSame(['أسود', 'أسود', 'أبيض'], $variants->pluck('color')->all());
        $this->assertSame(['M', 'L', 'XL'], $variants->pluck('size')->all());
        $this->assertSame('POLO-1-BM', $variants[0]->code);
        $this->assertNotEmpty($variants[1]->code); // generated
        $this->assertSame(300.0, (float) $variants[0]->min_price);
        $this->assertSame(379.0, (float) $variants[2]->price); // variant_price wins over price
        $this->assertSame(160.0, (float) $variants[2]->cost);
        $this->assertSame(349.0, (float) $variants[1]->price); // falls back to price

        // Every variant has a zero stock row in every warehouse.
        $this->assertSame(3 * 2, DB::table('product_warehouse')->where('product_id', $polo->id)->whereNull('deleted_at')->count());
        $this->assertSame(0.0, (float) DB::table('product_warehouse')->where('product_id', $polo->id)->sum('qte'));
        $this->assertNotNull(DB::table('brands')->where('name', 'العراقي')->value('id'));
        $this->assertNotNull(DB::table('categories')->where('name', 'بناطيل')->value('id'));
    }

    public function test_existing_variant_product_gets_only_its_missing_combinations(): void
    {
        $b = $this->retailBasics();
        $this->signIn($this->owner());
        $this->import($this->xlsx([
            ['تيشيرت بولو', 'POLO-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', '', 150, 349, null, null, null],
        ]))->assertOk();
        $product = (int) DB::table('products')->where('code', 'POLO-1')->value('id');

        $this->import($this->xlsx([
            ['تيشيرت بولو', 'POLO-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', '', 150, 349, null, null, null],
            ['تيشيرت بولو', 'POLO-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'XXL', '', 150, 349, null, null, null],
        ]))->assertOk()->assertJson(['status' => true, 'products' => 0, 'extended' => 1, 'variants' => 1, 'skipped' => 1]);

        $this->assertSame(1, DB::table('products')->where('code', 'POLO-1')->count());
        $this->assertSame(['M', 'XXL'], DB::table('product_variants')->where('product_id', $product)->orderBy('id')->pluck('size')->all());
    }

    public function test_errors_are_reported_per_row_and_nothing_is_saved(): void
    {
        $b = $this->retailBasics();
        DB::table('products')->insert([
            'type' => 'is_single', 'code' => 'SINGLE-1', 'name' => 'شراب', 'Type_barcode' => 'CODE128', 'cost' => 1, 'price' => 2,
            'wholesale_price' => 0, 'min_price' => 0, 'category_id' => $b['category'], 'unit_id' => $b['unit'],
        ]);
        $this->signIn($this->owner());

        $res = $this->import($this->xlsx([
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', '', 150, 349, null, null, null],
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', '', 150, 349, null, null, null],     // duplicate combo
            ['شراب', 'SINGLE-1', 'تيشيرتات', 'قطعة', '', 'أبيض', 'L', '', 10, 20, null, null, null],  // existing single product
            ['جاكيت', 'J-1', 'تيشيرتات', 'كرتونة', '', 'أسود', 'M', '', 150, 349, null, null, null],  // unknown unit
            ['جاكيت 2', 'J-2', 'تيشيرتات', 'قطعة', '', '', '', '', 150, 349, null, null, null],        // no colour/size
            ['جاكيت 3', 'J-3', 'تيشيرتات', 'قطعة', '', 'أحمر', 'S', '', 150, 'abc', null, null, null], // bad price
        ]))->assertStatus(422);

        $errors = implode("\n", $res->json('errors.file'));
        foreach ([3, 4, 5, 6, 7] as $row) {
            $this->assertMatchesRegularExpression("/(Row|سطر) {$row}:/u", $errors);
        }
        $this->assertDoesNotMatchRegularExpression('/(Row|سطر) 2:/u', $errors);
        $this->assertSame(0, DB::table('products')->whereIn('code', ['T-1', 'J-1', 'J-2', 'J-3'])->count());
    }

    /** The upload XHR sends no X-Locale header, so the form carries the UI language. */
    public function test_row_errors_follow_the_language_sent_with_the_upload(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $rows = [['جاكيت', 'J-1', 'تيشيرتات', 'كرتونة', '', 'أسود', 'M', '', 150, 349, null, null, null]];

        $ar = $this->post('/api/products/import/color-size', ['products' => $this->xlsx($rows), 'locale' => 'ar'], ['Accept' => 'application/json', 'Accept-Language' => 'en-US'])
            ->assertStatus(422);
        $this->assertMatchesRegularExpression('/^سطر 2:/u', $ar->json('errors.file.0'));

        $en = $this->post('/api/products/import/color-size', ['products' => $this->xlsx($rows), 'locale' => 'en'], ['Accept' => 'application/json', 'Accept-Language' => 'ar'])
            ->assertStatus(422);
        $this->assertMatchesRegularExpression('/^Row 2:/', $en->json('errors.file.0'));
    }

    public function test_variant_code_must_be_unique_in_file_and_database(): void
    {
        $b = $this->retailBasics();
        DB::table('products')->insert([
            'type' => 'is_single', 'code' => 'TAKEN', 'name' => 'x', 'Type_barcode' => 'CODE128', 'cost' => 1, 'price' => 2,
            'wholesale_price' => 0, 'min_price' => 0, 'category_id' => $b['category'], 'unit_id' => $b['unit'],
        ]);
        $this->signIn($this->owner());

        $res = $this->import($this->xlsx([
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', 'TAKEN', 150, 349, null, null, null],
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'L', 'DUP', 150, 349, null, null, null],
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'XL', 'DUP', 150, 349, null, null, null],
        ]))->assertStatus(422);
        $this->assertCount(2, $res->json('errors.file'));
    }

    public function test_product_import_permission_is_required(): void
    {
        $this->retailBasics();
        $this->signIn($this->userWith(['products_add']));
        $this->import($this->xlsx([
            ['تيشيرت', 'T-1', 'تيشيرتات', 'قطعة', '', 'أسود', 'M', '', 150, 349, null, null, null],
        ]))->assertForbidden();
    }

    public function test_the_shipped_sample_template_imports(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $path = public_path('import/exemples/color_size_products.xlsx');
        $this->assertFileExists($path);
        $file = new UploadedFile($path, 'color_size_products.xlsx', null, null, true);

        $this->import($file)->assertOk()->assertJson(['status' => true, 'products' => 2, 'variants' => 6]);
        $this->assertSame('POLO-100-WXL', DB::table('product_variants')->where('size', 'XL')->value('code'));
    }

    public function test_old_variant_importer_still_works(): void
    {
        $this->retailBasics();
        $this->signIn($this->owner());
        $file = $this->xlsx(
            [['T-Shirt', 'TS-100', 'Apparel', 'قطعة', 'Small', 'TS-100-S', 7.5, 14.9]],
            ['product_name', 'product_code', 'category', 'unit', 'variant_name', 'variant_code', 'variant_cost', 'variant_price']
        );
        $this->post('/api/products/import/variants', ['products' => $file], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['status' => true]);
        $this->assertSame(1, DB::table('product_variants')->where('code', 'TS-100-S')->count());
    }
}
