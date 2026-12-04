<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6 POS review:
 * - Held sales: open / update / delete follow the same rule as the held-sales
 *   list (own drafts unless record_view, assigned warehouses only). They used
 *   to accept any id.
 * - With overselling on, the POS product list includes rows at 0 stock, so
 *   the cashier can scan a piece the system shows as sold out (the POS
 *   already allowed selling it; the list just never had it).
 */
class PosImprovementsTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5);
    }

    private function cashier(array $warehouses, array $attributes = []): User
    {
        $user = $this->userWith(['Pos_view'], $attributes);
        foreach ($warehouses as $warehouseId) {
            DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $warehouseId]);
        }

        return $user;
    }

    private function draftOf(User $user, int $warehouseId): int
    {
        $id = DB::table('draft_sales')->insertGetId([
            'user_id' => $user->id, 'date' => now()->toDateString(), 'Ref' => uniqid('DR_'), 'client_id' => $this->b['client'],
            'warehouse_id' => $warehouseId, 'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'discount_Method' => '2',
            'shipping' => 0, 'GrandTotal' => 349,
        ]);
        DB::table('draft_sale_details')->insert([
            'date' => now()->toDateString(), 'draft_sale_id' => $id, 'product_id' => $this->item['product'],
            'product_variant_id' => $this->item['variant'], 'price' => 349, 'sale_unit_id' => $this->b['unit'],
            'TaxNet' => 0, 'tax_method' => '1', 'discount' => 0, 'discount_method' => '2', 'price_type' => 'retail',
            'total' => 349, 'quantity' => 1,
        ]);

        return $id;
    }

    private function draftUpdate(int $draftId): array
    {
        return [
            'draft_sale_id' => $draftId, 'client_id' => $this->b['client'], 'warehouse_id' => $this->b['warehouse'],
            'tax_rate' => 0, 'TaxNet' => 0, 'discount' => 0, 'discount_Method' => '2', 'shipping' => 0, 'notes' => '',
            'GrandTotal' => 698, 'details' => [$this->line($this->item, $this->b['unit'], 2) + ['imei_number' => null, 'price_type' => 'retail']],
        ];
    }

    private function isDeleted(int $draftId): bool
    {
        return DB::table('draft_sales')->where('id', $draftId)->whereNotNull('deleted_at')->exists();
    }

    public function test_cashier_cannot_open_change_or_delete_another_cashiers_held_sale(): void
    {
        $other = $this->cashier([$this->b['warehouse']]);
        $theirs = $this->draftOf($other, $this->b['warehouse']);
        $this->signIn($this->cashier([$this->b['warehouse']]));

        $this->getJson("/api/pos/data_draft_convert_sale/{$theirs}")->assertNotFound();
        $this->postJson('/api/pos/create_draft', $this->draftUpdate($theirs))->assertNotFound();
        $this->deleteJson("/api/remove_draft_sale/{$theirs}")->assertNotFound();

        $this->assertFalse($this->isDeleted($theirs));
        $this->assertSame(349.0, (float) DB::table('draft_sales')->where('id', $theirs)->value('GrandTotal'));
    }

    public function test_cashier_cannot_reach_a_held_sale_of_a_branch_they_are_not_assigned_to(): void
    {
        $manager = $this->cashier([], ['record_view' => 1, 'is_all_warehouses' => 0]);
        DB::table('user_warehouse')->insert(['user_id' => $manager->id, 'warehouse_id' => $this->b['warehouse']]);
        $otherBranch = $this->draftOf($this->owner(), $this->b['other']);
        $sameBranch = $this->draftOf($this->owner(), $this->b['warehouse']);
        $this->signIn($manager);

        $this->getJson("/api/pos/data_draft_convert_sale/{$otherBranch}")->assertNotFound();
        $this->deleteJson("/api/remove_draft_sale/{$otherBranch}")->assertNotFound();
        $this->assertFalse($this->isDeleted($otherBranch));

        // record_view: drafts of other users in their own branch stay reachable, as in the list.
        $this->getJson("/api/pos/data_draft_convert_sale/{$sameBranch}")->assertOk();
    }

    public function test_cashier_still_opens_updates_and_deletes_their_own_held_sale(): void
    {
        $me = $this->signIn($this->cashier([$this->b['warehouse']]));
        $mine = $this->draftOf($me, $this->b['warehouse']);

        $this->assertCount(1, $this->getJson('/api/get_draft_sales?page=1&limit=10')->assertOk()->json('draft_sales'));
        $this->assertCount(1, $this->getJson("/api/pos/data_draft_convert_sale/{$mine}")->assertOk()->json('details'));

        $this->postJson('/api/pos/create_draft', $this->draftUpdate($mine))->assertOk()->assertJson(['success' => true]);
        $this->assertSame(698.0, (float) DB::table('draft_sales')->where('id', $mine)->value('GrandTotal'));
        $this->assertSame(2.0, (float) DB::table('draft_sale_details')->where('draft_sale_id', $mine)->value('quantity'));

        $this->deleteJson("/api/remove_draft_sale/{$mine}")->assertOk();
        $this->assertTrue($this->isDeleted($mine));
    }

    public function test_paying_someone_elses_held_sale_id_does_not_delete_it(): void
    {
        $other = $this->cashier([$this->b['warehouse']]);
        $theirs = $this->draftOf($other, $this->b['warehouse']);
        $this->signIn($this->cashier([$this->b['warehouse']]));

        $this->postJson('/api/pos/create_pos', $this->posPayload($this->b, [$this->line($this->item, $this->b['unit'], 1)], 349, [$this->cardPayment($this->b, 349)], ['draft_sale_id' => $theirs]))
            ->assertOk();

        $this->assertFalse($this->isDeleted($theirs));
    }

    private function listed(int $variantId): bool
    {
        $products = $this->getJson('/api/pos/get_products_pos?'.http_build_query([
            'warehouse_id' => $this->b['warehouse'], 'stock' => '1', 'product_service' => '1', 'product_combo' => '1', 'category_id' => '', 'brand_id' => '',
        ]))->assertOk()->json('products');

        return collect($products)->contains(fn ($p) => (int) $p['product_variant_id'] === $variantId);
    }

    public function test_sold_out_pieces_are_listed_only_when_overselling_is_on(): void
    {
        $soldOut = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        $this->signIn($this->owner());

        $this->assertTrue($this->listed($this->item['variant']));
        $this->assertFalse($this->listed($soldOut['variant']), 'Overselling off: a piece at 0 stays hidden.');

        DB::table('pos_settings')->update(['allow_overselling' => 1]);

        $this->assertTrue($this->listed($soldOut['variant']), 'Overselling on: the piece at 0 can be scanned.');
        $this->assertTrue($this->listed($this->item['variant']));
    }
}
