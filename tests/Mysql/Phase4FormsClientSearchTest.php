<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * The sale/quotation customer picker searches on the server (search_clients)
 * instead of receiving every customer in sales/create & co. Those bootstrap
 * endpoints send only the default + the document's own customer when the new
 * forms ask for it (clients=selected); without the flag they are unchanged.
 */
class Phase4FormsClientSearchTest extends MysqlTestCase
{
    use SalesPosHelpers;

    private function client(string $name, string $phone = '01000000000', $code = null, array $extra = []): int
    {
        static $n = 100;
        $n++;

        return DB::table('clients')->insertGetId($extra + [
            'name' => $name, 'phone' => $phone, 'code' => $code ?? $n, 'email' => "c{$n}@example.test",
        ]);
    }

    public function test_search_by_name_phone_and_code(): void
    {
        $b = $this->retailBasics();
        $ahmed = $this->client('أحمد سمير', '01012345678', 5001);
        $this->client('محمود علي', '01198765432', 5002);
        $this->signIn($this->owner());

        $byName = $this->getJson('/api/search_clients?search='.urlencode('سمير'))->assertOk()->json('clients');
        $this->assertSame([$ahmed], array_column($byName, 'id'));

        $byPhone = $this->getJson('/api/search_clients?search=0101234')->assertOk()->json('clients');
        $this->assertSame([$ahmed], array_column($byPhone, 'id'));
        $this->assertSame('01012345678', $byPhone[0]['phone']);

        $byCode = $this->getJson('/api/search_clients?search=5001')->assertOk()->json('clients');
        $this->assertSame($ahmed, $byCode[0]['id']);
    }

    public function test_exact_phone_or_code_comes_first_and_limit_applies(): void
    {
        $this->retailBasics();
        for ($i = 0; $i < 40; $i++) {
            $this->client("عميل {$i}", '0155500'.str_pad((string) $i, 4, '0', STR_PAD_LEFT));
        }
        $exact = $this->client('ي آخر عميل', '01555');
        $this->signIn($this->owner());

        $rows = $this->getJson('/api/search_clients?search=01555')->assertOk()->json('clients');
        $this->assertCount(30, $rows);
        $this->assertSame($exact, $rows[0]['id']);

        $this->getJson('/api/search_clients?search=01555&limit=5')->assertOk()->assertJsonCount(5, 'clients');
        $this->getJson('/api/search_clients?search=01555&limit=999')->assertOk()->assertJsonCount(41, 'clients');
    }

    public function test_deleted_customers_are_hidden_and_wildcards_are_literal(): void
    {
        $this->retailBasics();
        $this->client('عميل محذوف', '0122', null, ['deleted_at' => now()]);
        $this->client('خصم 50%', '0133');
        $this->client('خصم 500', '0144');
        $this->signIn($this->owner());

        $this->getJson('/api/search_clients?search='.urlencode('محذوف'))->assertOk()->assertJsonCount(0, 'clients');
        $this->getJson('/api/search_clients?search='.urlencode('50%'))->assertOk()->assertJsonCount(1, 'clients');
    }

    public function test_cashier_with_sales_add_only_can_search_but_others_cannot(): void
    {
        $this->retailBasics();
        $this->client('أحمد سمير');

        $this->signIn($this->userWith(['Sales_add']));
        $this->getJson('/api/search_clients?search='.urlencode('أحمد'))->assertOk()->assertJsonCount(1, 'clients');

        $this->signIn($this->userWith(['Quotations_add']));
        $this->getJson('/api/search_clients?search='.urlencode('أحمد'))->assertOk();

        $this->signIn($this->userWith(['Customers_view']));
        $this->getJson('/api/search_clients?search='.urlencode('أحمد'))->assertOk();

        $this->signIn($this->userWith(['products_view']));
        $this->getJson('/api/search_clients?search='.urlencode('أحمد'))->assertForbidden();
    }

    public function test_sale_create_sends_only_the_default_customer_when_asked(): void
    {
        $b = $this->retailBasics();
        DB::table('settings')->update(['client_id' => $b['client']]);
        $this->client('أحمد سمير');
        $this->client('محمود علي');
        $this->signIn($this->owner());

        // Old contract: every customer.
        $this->getJson('/api/sales/create')->assertOk()->assertJsonCount(3, 'clients');

        $clients = $this->getJson('/api/sales/create?clients=selected')->assertOk()->json('clients');
        $this->assertCount(1, $clients);
        $this->assertSame($b['client'], $clients[0]['id']);
        $this->assertTrue($clients[0]['is_default']);

        $clients = $this->getJson('/api/quotations/create?clients=selected')->assertOk()->json('clients');
        $this->assertSame([$b['client']], array_column($clients, 'id'));
    }

    public function test_edit_and_convert_include_the_documents_own_customer(): void
    {
        $b = $this->retailBasics();
        DB::table('settings')->update(['client_id' => $b['client']]);
        $ahmed = $this->client('أحمد سمير');
        $this->client('محمود علي');
        $item = $this->stockedVariant($b['warehouse'], $b['unit'], 10);
        $this->signIn($this->owner());

        $this->postJson('/api/sales', $this->salePayload(array_merge($b, ['client' => $ahmed]), [$this->line($item, $b['unit'], 1)], 349))->assertOk();
        $saleId = $this->lastSaleId();

        $clients = $this->getJson("/api/sales/{$saleId}/edit?clients=selected")->assertOk()->json('clients');
        $this->assertEqualsCanonicalizing([$b['client'], $ahmed], array_column($clients, 'id'));
        $this->getJson("/api/sales/{$saleId}/edit")->assertOk()->assertJsonCount(3, 'clients');

        $quotation = DB::table('quotations')->insertGetId([
            'user_id' => auth()->id(), 'date' => now()->toDateString(), 'Ref' => 'QT_0001', 'client_id' => $ahmed,
            'warehouse_id' => $b['warehouse'], 'GrandTotal' => 349, 'statut' => 'sent',
        ]);
        $clients = $this->getJson("/api/convert_to_sale_data/{$quotation}?clients=selected")->assertOk()->json('clients');
        $this->assertEqualsCanonicalizing([$b['client'], $ahmed], array_column($clients, 'id'));

        $clients = $this->getJson("/api/quotations/{$quotation}/edit?clients=selected")->assertOk()->json('clients');
        $this->assertEqualsCanonicalizing([$b['client'], $ahmed], array_column($clients, 'id'));
    }
}
