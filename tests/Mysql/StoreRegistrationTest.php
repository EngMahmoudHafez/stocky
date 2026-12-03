<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** A branch customer (clients row, no store account) can open a store account with the same email. */
class StoreRegistrationTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private int $clientId;

    protected function setUp(): void
    {
        parent::setUp();
        $b = $this->retailBasics();
        $this->storeSettings([$b['warehouse']], ['require_email_verification' => 1]);
        $this->clientId = DB::table('clients')->insertGetId(['name' => 'عميل الفرع', 'code' => 77, 'email' => 'branch@example.test', 'phone' => '0100']);
    }

    private function register(string $email = 'branch@example.test')
    {
        return $this->post('/online_store/register', [
            'name' => 'منى', 'email' => $email, 'phone' => '01001234567', 'address' => 'المنصورة',
            'password' => 'Secret#2026', 'password_confirmation' => 'Secret#2026', 'terms' => '1',
        ]);
    }

    public function test_existing_branch_customer_is_linked_and_must_verify_the_email(): void
    {
        $this->register()->assertRedirect()->assertSessionHasNoErrors();

        $account = DB::table('ecommerce_clients')->where('email', 'branch@example.test')->first();
        $this->assertNotNull($account);
        $this->assertSame($this->clientId, (int) $account->client_id);
        $this->assertNull($account->email_verified_at);
        $this->assertSame(1, DB::table('clients')->where('email', 'branch@example.test')->count());
    }

    public function test_no_linking_when_email_verification_is_off(): void
    {
        DB::table('store_settings')->update(['require_email_verification' => 0]);

        $this->register()->assertSessionHasErrors('email');

        $this->assertSame(0, DB::table('ecommerce_clients')->count());
    }

    public function test_client_that_already_has_a_store_account_is_not_linked_again(): void
    {
        DB::table('ecommerce_clients')->insert(['client_id' => $this->clientId, 'username' => 'old', 'email' => 'old-login@example.test', 'password' => 'x', 'status' => 1]);

        $this->register()->assertSessionHasErrors('email');

        $this->assertSame(1, DB::table('ecommerce_clients')->count());
    }
}
