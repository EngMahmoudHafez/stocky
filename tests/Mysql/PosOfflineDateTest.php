<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Task 14: a synced offline POS sale keeps the date it was rung up (last 7 days only). */
class PosOfflineDateTest extends MysqlTestCase
{
    use SalesPosHelpers;

    public function test_offline_created_at_sets_the_sale_date_within_seven_days(): void
    {
        $b = $this->retailBasics();
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 10);
        $this->signIn($this->owner());
        $sell = function (?string $at) use ($b, $item) {
            $this->postJson('/api/pos/create_pos', $this->posPayload($b, [$this->line($item, $b['unit'], 1)], 349,
                [$this->cardPayment($b, 349)], $at ? ['offline_created_at' => $at] : []))->assertOk();

            return (string) DB::table('sales')->where('id', $this->lastSaleId())->value('date');
        };

        $twoDaysAgo = now()->subDays(2);
        $this->assertSame($twoDaysAgo->toDateString(), $sell($twoDaysAgo->toIso8601String()));
        $this->assertSame(now()->toDateString(), $sell(now()->subDays(10)->toIso8601String()));
        $this->assertSame(now()->toDateString(), $sell(now()->addDays(3)->toIso8601String()));
        $this->assertSame(now()->toDateString(), $sell('not a date'));
        $this->assertSame(now()->toDateString(), $sell(null));
    }
}
