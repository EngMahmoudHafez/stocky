<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * get_Products_by_warehouse/{id} gained an optional server search
 * (search + limit) so invoice forms stop downloading every row of a branch.
 * Without either param the response must stay the full list (Barcode.vue and
 * any older screen rely on it).
 */
class Phase4FormsProductSearchTest extends MysqlTestCase
{
    use InventoryHelpers;

    private function variantRow(int $warehouse, int $unit, string $name, string $productCode, string $variantCode, string $variantName = 'أسود / M', float $qty = 5): array
    {
        $ids = $this->stockedVariant($warehouse, $unit, $qty, 349.0, ['name' => $name, 'code' => $productCode]);
        DB::table('product_variants')->where('id', $ids['variant'])->update(['code' => $variantCode, 'name' => $variantName]);

        return $ids;
    }

    private function url(int $warehouse, array $params = []): string
    {
        return "/api/get_Products_by_warehouse/{$warehouse}?".http_build_query($params + ['stock' => 1, 'product_service' => 0]);
    }

    public function test_without_search_or_limit_the_full_list_is_returned(): void
    {
        $b = $this->retailBasics();
        for ($i = 1; $i <= 35; $i++) {
            $this->variantRow($b['warehouse'], $b['unit'], "تيشيرت {$i}", "P{$i}", "V{$i}");
        }
        $this->signIn($this->owner());

        $this->getJson($this->url($b['warehouse']))->assertOk()->assertJsonCount(35);
        // Empty params behave like absent ones.
        $this->getJson($this->url($b['warehouse'], ['limit' => '']))->assertOk()->assertJsonCount(35);
        $this->getJson($this->url($b['warehouse'], ['search' => '']))->assertOk()->assertJsonCount(35);
    }

    public function test_search_by_product_name_respects_limit(): void
    {
        $b = $this->retailBasics();
        for ($i = 1; $i <= 12; $i++) {
            $this->variantRow($b['warehouse'], $b['unit'], "بنطلون جينز {$i}", "J{$i}", "JV{$i}");
        }
        $this->variantRow($b['warehouse'], $b['unit'], 'قميص كتان', 'SH1', 'SHV1');
        $this->signIn($this->owner());

        $rows = $this->getJson($this->url($b['warehouse'], ['search' => 'جينز', 'limit' => 5]))->assertOk()->json();
        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertStringContainsString('جينز', $row['name']);
        }

        $this->getJson($this->url($b['warehouse'], ['search' => 'جينز', 'limit' => 500]))->assertOk()->assertJsonCount(12);
        $this->getJson($this->url($b['warehouse'], ['limit' => 3]))->assertOk()->assertJsonCount(3);
    }

    public function test_limit_defaults_to_30_and_caps_at_100(): void
    {
        $b = $this->retailBasics();
        for ($i = 1; $i <= 105; $i++) {
            $this->variantRow($b['warehouse'], $b['unit'], "صنف {$i}", "C{$i}", "CV{$i}");
        }
        $this->signIn($this->owner());

        $this->getJson($this->url($b['warehouse'], ['search' => 'صنف']))->assertOk()->assertJsonCount(30);
        $this->getJson($this->url($b['warehouse'], ['search' => 'صنف', 'limit' => 1000]))->assertOk()->assertJsonCount(100);
    }

    public function test_variant_code_matches_only_its_own_variant_row(): void
    {
        $b = $this->retailBasics();
        $ids = $this->variantRow($b['warehouse'], $b['unit'], 'تيشيرت بولو', 'POLO', 'POLO-BLK-M');
        // Second variant of the same product.
        $red = DB::table('product_variants')->insertGetId([
            'product_id' => $ids['product'], 'name' => 'أحمر / L', 'code' => 'POLO-RED-L', 'cost' => 150, 'price' => 349, 'color' => 'أحمر', 'size' => 'L',
        ]);
        DB::table('product_warehouse')->insert([
            'product_id' => $ids['product'], 'warehouse_id' => $b['warehouse'], 'product_variant_id' => $red, 'qte' => 2, 'manage_stock' => 1,
        ]);
        $this->signIn($this->owner());

        $rows = $this->getJson($this->url($b['warehouse'], ['search' => 'POLO-RED', 'limit' => 30]))->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertSame($red, $rows[0]['product_variant_id']);
        $this->assertSame('POLO-RED-L', $rows[0]['code']);

        // The parent code still finds every variant of the product.
        $this->getJson($this->url($b['warehouse'], ['search' => 'POLO', 'limit' => 30]))->assertOk()->assertJsonCount(2);
        // Variant name (colour / size) is searchable too.
        $this->getJson($this->url($b['warehouse'], ['search' => 'أحمر', 'limit' => 30]))->assertOk()->assertJsonCount(1);
    }

    public function test_exact_code_or_barcode_comes_first_even_when_inserted_last(): void
    {
        $b = $this->retailBasics();
        // Rows whose names/codes merely CONTAIN the scanned code, inserted first
        // (so plain id/name order would put them ahead and the limit cut it).
        for ($i = 1; $i <= 6; $i++) {
            $this->variantRow($b['warehouse'], $b['unit'], "أ صنف 12345{$i}", "X12345{$i}", "12345{$i}");
        }
        $exact = $this->variantRow($b['warehouse'], $b['unit'], 'ي آخر صنف', 'ZZZ', '12345');
        $gtin = $this->variantRow($b['warehouse'], $b['unit'], 'ي صنف بباركود دولي', 'GG1', 'GG1-V');
        DB::table('product_variants')->where('id', $gtin['variant'])->update(['gtin' => '6221234567890']);
        $this->signIn($this->owner());

        $rows = $this->getJson($this->url($b['warehouse'], ['search' => '12345', 'limit' => 3]))->assertOk()->json();
        $this->assertCount(3, $rows);
        $this->assertSame($exact['variant'], $rows[0]['product_variant_id']);

        $rows = $this->getJson($this->url($b['warehouse'], ['search' => '6221234567890', 'limit' => 3]))->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertSame($gtin['variant'], $rows[0]['product_variant_id']);
    }

    public function test_like_wildcards_in_search_are_literal(): void
    {
        $b = $this->retailBasics();
        $this->variantRow($b['warehouse'], $b['unit'], 'خصم 50% صيفي', 'S50', 'S50-V');
        $this->variantRow($b['warehouse'], $b['unit'], 'خصم 500 شتوي', 'S500', 'S500-V');
        $this->signIn($this->owner());

        $rows = $this->getJson($this->url($b['warehouse'], ['search' => '50%', 'limit' => 30]))->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('50%', $rows[0]['name']);
    }

    public function test_only_in_stock_hides_empty_rows(): void
    {
        $b = $this->retailBasics();
        $this->variantRow($b['warehouse'], $b['unit'], 'جاكيت متاح', 'JK1', 'JK1-V', 'أسود / M', 3);
        $this->variantRow($b['warehouse'], $b['unit'], 'جاكيت خلصان', 'JK2', 'JK2-V', 'أسود / M', 0);
        $this->signIn($this->owner());

        $this->getJson($this->url($b['warehouse'], ['search' => 'جاكيت', 'limit' => 30]))->assertOk()->assertJsonCount(2);
        $rows = $this->getJson($this->url($b['warehouse'], ['search' => 'جاكيت', 'limit' => 30, 'only_in_stock' => 1]))->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertSame('JK1-V', $rows[0]['code']);
    }

    public function test_search_still_enforces_warehouse_access(): void
    {
        $b = $this->retailBasics();
        $this->variantRow($b['other'], $b['unit'], 'تيشيرت فرع تاني', 'OT1', 'OT1-V');
        $this->signIn($this->branchUser(['Sales_add'], [$b['warehouse']]));

        $this->getJson($this->url($b['other'], ['search' => 'تيشيرت', 'limit' => 30]))->assertForbidden();
        $this->getJson($this->url($b['warehouse'], ['search' => 'تيشيرت', 'limit' => 30]))->assertOk()->assertJsonCount(0);
    }
}
