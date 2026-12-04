<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Mail\StoreBackInStock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** W2-C: "notify me when available" requests + the hourly back-in-stock email. */
class StoreStockNotifyTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);
        $this->storeSettings([$this->b['warehouse']]);
    }

    private function ask(string $email = 'Sara@Example.test', ?int $variant = null)
    {
        return $this->postJson('/online_store/stock-notify', [
            'product_id' => $this->item['product'],
            'product_variant_id' => $variant ?? $this->item['variant'],
            'email' => $email,
        ]);
    }

    public function test_a_request_is_stored_once_per_email_and_variant(): void
    {
        $this->ask()->assertCreated();
        $this->ask('sara@example.test')->assertOk();

        $this->assertSame(1, DB::table('stock_notify_requests')->count());
        $row = DB::table('stock_notify_requests')->first();
        $this->assertSame('sara@example.test', $row->email);
        $this->assertSame((int) $this->item['variant'], (int) $row->variant_key);
        $this->assertNull($row->notified_at);
    }

    public function test_variant_products_need_a_variant_of_that_product(): void
    {
        $other = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 0);

        $this->postJson('/online_store/stock-notify', ['product_id' => $this->item['product'], 'email' => 'a@example.test'])->assertStatus(422);
        $this->ask('a@example.test', $other['variant'])->assertStatus(422);
        $this->assertSame(0, DB::table('stock_notify_requests')->count());
    }

    public function test_a_variant_that_is_available_now_is_refused(): void
    {
        DB::table('product_warehouse')->update(['qte' => 3]);

        $this->ask()->assertStatus(422);
        $this->assertSame(0, DB::table('stock_notify_requests')->count());
    }

    public function test_requests_are_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->ask("u{$i}@example.test");
        }
        $this->ask('late@example.test')->assertStatus(429);
    }

    public function test_the_command_emails_once_when_available_stock_returns(): void
    {
        Mail::fake();
        $this->withSession(['locale' => 'ar'])->ask('ar@example.test')->assertCreated();
        $this->withSession(['locale' => 'en'])->ask('en@example.test')->assertCreated();

        // Still out of stock: nothing is sent.
        Artisan::call('store:notify-back-in-stock');
        Mail::assertNothingSent();

        DB::table('product_warehouse')->update(['qte' => 2]);
        Artisan::call('store:notify-back-in-stock');

        Mail::assertSent(StoreBackInStock::class, 2);
        Mail::assertSent(StoreBackInStock::class, fn ($m) => $m->hasTo('en@example.test') && $m->locale === 'en'
            && str_contains($m->productUrl, '/online_store/product/'.$this->item['product']));
        Mail::assertSent(StoreBackInStock::class, fn ($m) => $m->hasTo('ar@example.test') && $m->locale === 'ar');
        $this->assertSame(0, DB::table('stock_notify_requests')->whereNull('notified_at')->count());

        // Once only.
        Artisan::call('store:notify-back-in-stock');
        Mail::assertSent(StoreBackInStock::class, 2);
    }

    public function test_stock_held_by_pending_orders_does_not_count(): void
    {
        Mail::fake();
        $this->ask()->assertCreated();
        DB::table('product_warehouse')->update(['qte' => 1]);
        $customer = $this->storeCustomer();
        $this->placeOrder($customer, [['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1]])->assertCreated();

        Artisan::call('store:notify-back-in-stock');

        Mail::assertNotSent(StoreBackInStock::class);
    }

    public function test_the_batch_limit_caps_one_run(): void
    {
        Mail::fake();
        foreach (['a', 'b', 'c'] as $u) {
            $this->ask("{$u}@example.test")->assertCreated();
        }
        DB::table('product_warehouse')->update(['qte' => 5]);

        Artisan::call('store:notify-back-in-stock', ['--limit' => 2]);
        Mail::assertSent(StoreBackInStock::class, 2);

        Artisan::call('store:notify-back-in-stock', ['--limit' => 2]);
        Mail::assertSent(StoreBackInStock::class, 3);
    }

    public function test_asking_again_after_the_email_re_arms_the_request(): void
    {
        $this->ask()->assertCreated();
        DB::table('stock_notify_requests')->update(['notified_at' => now()]);

        $this->ask()->assertOk();

        $this->assertSame(1, DB::table('stock_notify_requests')->count());
        $this->assertNull(DB::table('stock_notify_requests')->value('notified_at'));
    }

    public function test_admin_sees_counts_per_product(): void
    {
        $this->ask('a@example.test')->assertCreated();
        $this->ask('b@example.test')->assertCreated();
        DB::table('stock_notify_requests')->where('email', 'b@example.test')->update(['notified_at' => now()]);

        $this->signIn($this->userWith([]));
        $this->getJson('/api/store/stock-notify-requests')->assertForbidden();

        $this->signIn($this->owner());
        $this->getJson('/api/store/stock-notify-requests')->assertOk()
            ->assertJsonPath('data.0.product_id', (int) $this->item['product'])
            ->assertJsonPath('data.0.waiting', 1)
            ->assertJsonPath('data.0.notified', 1);
    }
}
