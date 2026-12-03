<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use Illuminate\Support\Facades\DB;

/** Points on a sale: never spent beyond the balance, given back on delete, revoked on return. */
class FinanceLoyaltyTest extends FinanceTestCase
{
    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 20, 300, ['points' => 5]);
        $this->owner();
        DB::table('clients')->where('id', $this->b['client'])->update(['points' => 30, 'is_royalty_eligible' => 1]);
    }

    private function points(): float
    {
        return (float) DB::table('clients')->where('id', $this->b['client'])->value('points');
    }

    private function agentSale(): Sale
    {
        return Sale::findOrFail($this->sale($this->b, [[$this->item['product'], $this->item['variant'], 2, 300]]));
    }

    private function loyalty(): LoyaltyService
    {
        return app(LoyaltyService::class);
    }

    public function test_spending_more_points_than_the_balance_is_refused_and_nothing_moves(): void
    {
        $sale = $this->agentSale();

        try {
            $this->loyalty()->applyToSale($sale, 50, 10);
            $this->fail('Points beyond the balance were accepted.');
        } catch (LoyaltyException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertEquals(30, $this->points());
        $this->assertSame(0, DB::table('loyalty_point_transactions')->count());
    }

    public function test_a_sale_spends_and_earns_with_a_ledger_and_a_delete_gives_it_back(): void
    {
        $sale = $this->agentSale();

        $applied = $this->loyalty()->applyToSale($sale, 20, 10);
        $this->assertSame(['used' => 20.0, 'earned' => 10.0], $applied);
        $this->assertEquals(20, $this->points());
        $this->assertEquals(20, DB::table('sales')->where('id', $sale->id)->value('used_points'));

        $this->loyalty()->reverseForSale($sale->fresh());
        $this->loyalty()->reverseForSale($sale->fresh()); // repeated delete is harmless

        $this->assertEquals(30, $this->points());
        $this->assertEquals(0, DB::table('loyalty_point_transactions')->where('reference_id', $sale->id)->sum('points'));
    }

    public function test_a_return_revokes_the_points_earned_on_the_returned_items(): void
    {
        $sale = $this->agentSale();
        $this->loyalty()->applyToSale($sale, 0, 10); // 2 items × 5 points
        $returnId = $this->saleReturn($this->b, $sale->id, [[$this->item['product'], $this->item['variant'], 1, 300]]);

        $revoked = $this->loyalty()->revokeForReturn(SaleReturn::findOrFail($returnId));

        $this->assertEquals(5, $revoked);
        $this->assertEquals(35, $this->points());
    }
}
