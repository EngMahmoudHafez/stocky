<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Mutating (and secret-returning) API routes that used to accept any signed-in
 * user. Each group: 403 without the permission the screen already uses, and
 * past the check with it. Endpoints with side effects outside the database
 * (SMS, printers, .env) are only checked up to the authorization step: the
 * permitted call is expected to stop at 404/422, never to send anything.
 */
class Phase4SecurityPermissionsTest extends MysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->retailBasics();
    }

    private function nobody(): void
    {
        $this->signIn($this->userWith(['Sales_view_dummy_none']));
    }

    public function test_custom_field_definitions_need_system_settings(): void
    {
        $payload = ['name' => 'Size', 'field_type' => 'text', 'entity_type' => 'client'];

        $this->nobody();
        $this->postJson('/api/custom-fields', $payload)->assertForbidden();

        $id = DB::table('custom_fields')->insertGetId($payload + ['created_at' => now(), 'updated_at' => now()]);
        $this->putJson("/api/custom-fields/{$id}", ['name' => 'Hacked'])->assertForbidden();
        $this->assertSame('Size', DB::table('custom_fields')->where('id', $id)->value('name'));

        $this->signIn($this->userWith(['setting_system']));
        $this->postJson('/api/custom-fields', $payload)->assertOk();
        $this->putJson("/api/custom-fields/{$id}", ['name' => 'Fit'])->assertOk();
    }

    public function test_custom_field_values_need_customer_or_supplier_write(): void
    {
        $field = DB::table('custom_fields')->insertGetId(['name' => 'Size', 'field_type' => 'text', 'entity_type' => 'client', 'created_at' => now(), 'updated_at' => now()]);
        $client = (int) DB::table('clients')->value('id');
        $payload = ['entity_type' => 'App\\Models\\Client', 'entity_id' => $client, 'values' => [$field => 'XL']];

        $this->nobody();
        $this->postJson('/api/custom-field-values', $payload)->assertForbidden();

        $this->signIn($this->userWith(['Suppliers_edit']));
        $this->postJson('/api/custom-field-values', $payload)->assertForbidden();
        $this->postJson('/api/custom-field-values', ['entity_type' => 'App\\Models\\User'] + $payload)->assertStatus(422);

        $this->signIn($this->userWith(['Customers_add']));
        $this->postJson('/api/custom-field-values', $payload)->assertOk();
        $this->assertSame('XL', DB::table('custom_field_values')->where('custom_field_id', $field)->value('value'));
    }

    public function test_whatsapp_share_needs_document_view_permission(): void
    {
        $this->nobody();
        $this->postJson('/api/sales_send_whatsapp', ['id' => 999999])->assertForbidden();
        $this->postJson('/api/quotation_send_whatsapp', ['id' => 999999])->assertForbidden();
        $this->postJson('/api/purchase_send_whatsapp', ['id' => 999999])->assertForbidden();

        $this->signIn($this->userWith(['Sales_view', 'Quotations_view', 'Purchases_view']));
        $this->postJson('/api/sales_send_whatsapp', ['id' => 999999])->assertNotFound();
        $this->postJson('/api/quotation_send_whatsapp', ['id' => 999999])->assertNotFound();
        $this->postJson('/api/purchase_send_whatsapp', ['id' => 999999])->assertNotFound();
    }

    public function test_return_payment_sms_needs_return_payment_view(): void
    {
        $this->nobody();
        $this->postJson('/api/payment/returns_sale/send/sms', ['id' => 999999])->assertForbidden();
        $this->postJson('/api/payment/returns_purchase/send/sms', ['id' => 999999])->assertForbidden();

        $this->signIn($this->userWith(['payment_returns_view']));
        $this->postJson('/api/payment/returns_sale/send/sms', ['id' => 999999])->assertNotFound();
        $this->postJson('/api/payment/returns_purchase/send/sms', ['id' => 999999])->assertNotFound();
    }

    public function test_pos_printer_and_customer_display_need_pos_access(): void
    {
        Event::fake();

        $this->nobody();
        $this->postJson('/api/direct_network_print/999999')->assertForbidden();
        $this->postJson('/api/pos/customer-display/broadcast', ['cart' => []])->assertForbidden();

        $this->signIn($this->userWith(['Pos_view']));
        // Printing is switched off in pos_settings, so the permitted call stops there.
        $this->postJson('/api/direct_network_print/999999')->assertStatus(422);
        $this->postJson('/api/pos/customer-display/broadcast', ['cart' => []])->assertOk();
    }

    public function test_quickbooks_needs_quickbooks_settings(): void
    {
        config(['services.quickbooks.client_secret' => 'qb-secret']);

        $this->nobody();
        $this->getJson('/api/quickbooks/settings')->assertForbidden();
        $this->getJson('/api/quickbooks/status')->assertForbidden();
        $this->getJson('/api/quickbooks/audits')->assertForbidden();
        $this->getJson('/api/quickbooks/clients-stats')->assertForbidden();
        $this->getJson('/api/quickbooks/clients-unsynced')->assertForbidden();
        $this->postJson('/api/quickbooks/disconnect')->assertForbidden();
        $this->postJson('/api/quickbooks/sync-clients')->assertForbidden();
        // Never call saveSettings with permission here: it rewrites .env.
        $this->postJson('/api/quickbooks/settings', [])->assertForbidden();

        $this->signIn($this->userWith(['quickbooks_settings']));
        $this->getJson('/api/quickbooks/settings')->assertOk()->assertJsonPath('client_secret', 'qb-secret');
        $this->postJson('/api/quickbooks/disconnect')->assertOk();
        $this->postJson('/api/quickbooks/settings', [])->assertStatus(422);
    }

    public function test_woocommerce_settings_and_sync_jobs_need_woocommerce_settings(): void
    {
        DB::table('woocommerce_settings')->insert(['store_url' => 'https://shop.test', 'consumer_key' => 'ck', 'consumer_secret' => 'cs-secret', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->userWith(['Sales_view']);
        $job = DB::table('sync_jobs')->insertGetId(['user_id' => $user->id, 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);

        $this->signIn($user);
        $this->getJson('/api/woocommerce/settings')->assertForbidden();
        $this->getJson("/api/sync/status/{$job}")->assertForbidden();
        $this->postJson("/api/sync/{$job}/cancel")->assertForbidden();
        $this->postJson("/api/woo-sync/{$job}/cancel")->assertForbidden();
        $this->assertSame('running', DB::table('sync_jobs')->where('id', $job)->value('status'));

        $this->signIn($this->userWith(['woocommerce_settings']));
        $this->getJson('/api/woocommerce/settings')->assertOk()->assertJsonPath('settings.consumer_secret', 'cs-secret');
        $this->postJson("/api/sync/{$job}/cancel")->assertOk();
        $this->assertSame('cancelled', DB::table('sync_jobs')->where('id', $job)->value('status'));
    }

    public function test_subscription_status_needs_subscription_permission(): void
    {
        $this->nobody();
        $this->putJson('/api/subscriptions/999999/status', ['status' => 'canceled'])->assertForbidden();

        $this->signIn($this->userWith(['subscription_product']));
        $this->putJson('/api/subscriptions/999999/status', ['status' => 'canceled'])->assertNotFound();
    }

    public function test_profile_update_is_only_for_the_signed_in_user(): void
    {
        $victim = $this->userWith([]);
        $me = $this->signIn($this->userWith([]));
        $form = ['firstname' => 'A', 'lastname' => 'B', 'username' => 'me'.uniqid(), 'phone' => '010'];

        // Using someone else's id must neither be allowed nor skip the unique-email rule.
        $this->putJson("/api/update_user_profile/{$victim->id}", $form + ['email' => $victim->email])->assertForbidden();
        $this->putJson("/api/update_user_profile/{$me->id}", $form + ['email' => $victim->email])->assertStatus(422);
        $this->assertSame(1, DB::table('users')->where('email', $victim->email)->count());

        $this->putJson("/api/update_user_profile/{$me->id}", $form + ['email' => $me->email])->assertOk();
    }

    public function test_clear_cache_needs_settings_permission(): void
    {
        $this->nobody();
        $this->getJson('/api/clear_cache')->assertForbidden();

        $this->signIn($this->userWith(['setting_system']));
        $this->getJson('/api/clear_cache')->assertOk();
    }

    public function test_store_account_details_need_customer_view(): void
    {
        $this->nobody();
        $this->getJson('/api/get_client_store_data/'.DB::table('clients')->value('id'))->assertForbidden();
    }

    public function test_backup_secret_key_only_for_system_settings(): void
    {
        DB::table('settings')->update(['backup_s3_secret_key' => 'aws-secret']);

        $this->nobody();
        $this->getJson('/api/get_Settings_data?include_secrets=1')->assertOk()->assertJsonMissingPath('settings.backup_s3_secret_key');

        $this->signIn($this->userWith(['setting_system']));
        $this->getJson('/api/get_Settings_data?include_secrets=1')->assertOk()->assertJsonPath('settings.backup_s3_secret_key', 'aws-secret');
    }
}
