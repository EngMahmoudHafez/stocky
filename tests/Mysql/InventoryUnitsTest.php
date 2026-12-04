<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

class InventoryUnitsTest extends MysqlTestCase
{
    use InventoryHelpers;

    public function test_conversion_of_a_unit_in_use_cannot_change_but_its_name_can(): void
    {
        $b = $this->retailBasics();
        $box = $this->boxUnit($b['unit'], 12);
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 24);
        DB::table('products')->where('id', $item['product'])->update(['unit_purchase_id' => $box]);
        $this->signIn($this->owner());

        $payload = ['name' => 'كرتونة', 'ShortName' => 'ك', 'base_unit' => $b['unit'], 'operator' => '*', 'operator_value' => 6];
        $this->putJson("/api/units/{$box}", $payload)->assertStatus(422);
        $this->putJson("/api/units/{$box}", ['base_unit' => ''] + $payload)->assertStatus(422);
        $this->assertSame(12.0, (float) DB::table('units')->where('id', $box)->value('operator_value'));

        $this->putJson("/api/units/{$box}", ['operator_value' => 12, 'name' => 'كرتونة 12'] + $payload)->assertOk();
        $this->assertSame('كرتونة 12', DB::table('units')->where('id', $box)->value('name'));

        $unused = $this->boxUnit($b['unit'], 3);
        $this->putJson("/api/units/{$unused}", ['operator_value' => 4] + $payload)->assertOk();
        $this->assertSame(4.0, (float) DB::table('units')->where('id', $unused)->value('operator_value'));
    }

    public function test_unit_used_only_by_an_old_document_is_also_locked(): void
    {
        $b = $this->retailBasics();
        $box = $this->boxUnit($b['unit'], 12);
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 0);
        $this->signIn($this->owner());
        $purchase = DB::table('purchases')->insertGetId([
            'user_id' => auth()->id(), 'Ref' => 'PR1', 'date' => now()->toDateString(), 'provider_id' => $this->supplier(),
            'warehouse_id' => $b['warehouse'], 'GrandTotal' => 0, 'statut' => 'received', 'payment_statut' => 'unpaid',
        ]);
        DB::table('purchase_details')->insert(['purchase_id' => $purchase, 'product_id' => $item['product'], 'product_variant_id' => $item['variant'],
            'purchase_unit_id' => $box, 'quantity' => 1, 'cost' => 0, 'total' => 0]);

        $this->putJson("/api/units/{$box}", ['name' => 'كرتونة', 'ShortName' => 'ك', 'base_unit' => $b['unit'], 'operator' => '/', 'operator_value' => 12])
            ->assertStatus(422);
    }
}
