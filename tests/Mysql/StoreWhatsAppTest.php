<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\OnlineOrder;
use Illuminate\Support\Facades\DB;

/** W2-C: WhatsApp click-to-chat (store button + admin "confirm on WhatsApp"). */
class StoreWhatsAppTest extends MysqlTestCase
{
    use StoreTestHelpers;

    private array $b;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 5, 200.0);
        $this->storeSettings([$this->b['warehouse']], ['currency_code' => 'ج.م']);
    }

    private function decodedText(string $url): string
    {
        $this->assertMatchesRegularExpression('#^https://wa\.me/\d+\?text=[^\s]+$#', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q['text'];
    }

    public function test_settings_save_normalises_the_whatsapp_number(): void
    {
        $this->signIn($this->owner());

        $this->postJson('/api/admin/store/settings', ['whatsapp_number' => '0100 123 4567'])->assertOk();
        $this->assertSame('201001234567', DB::table('store_settings')->value('whatsapp_number'));

        $this->postJson('/api/admin/store/settings', ['whatsapp_number' => '+966 50 123 4567'])->assertOk();
        $this->assertSame('966501234567', DB::table('store_settings')->value('whatsapp_number'));

        // Re-saving the stored digits (the settings page shows them back) keeps them.
        $this->postJson('/api/admin/store/settings', ['whatsapp_number' => '966501234567'])->assertOk();
        $this->assertSame('966501234567', DB::table('store_settings')->value('whatsapp_number'));

        $this->postJson('/api/admin/store/settings', ['whatsapp_number' => '12345'])->assertStatus(422)->assertJsonValidationErrors('whatsapp_number');
        $this->assertSame('966501234567', DB::table('store_settings')->value('whatsapp_number'));

        $this->postJson('/api/admin/store/settings', ['whatsapp_number' => ''])->assertOk();
        $this->assertNull(DB::table('store_settings')->value('whatsapp_number'));
    }

    public function test_floating_button_only_shows_when_a_number_is_set(): void
    {
        $this->assertStringNotContainsString('id="store-wa-float"', $this->get('/online_store')->assertOk()->getContent());

        DB::table('store_settings')->update(['whatsapp_number' => '201001234567']);
        $html = $this->get('/online_store')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="store-wa-float"#', $html);
        $this->assertMatchesRegularExpression('#href="https://wa\.me/201001234567\?text=[^"\s]+"#', $html);
    }

    public function test_product_page_message_names_the_product(): void
    {
        DB::table('products')->where('id', $this->item['product'])->update(['name' => 'قميص كتان & شورت']);
        DB::table('store_settings')->update(['whatsapp_number' => '201001234567']);

        $html = $this->followingRedirects()->get("/online_store/product/{$this->item['product']}")->assertOk()->getContent();
        preg_match('#href="(https://wa\.me/201001234567\?text=[^"]+)"#', $html, $m);
        $this->assertNotEmpty($m, 'wa.me link missing');

        $text = $this->decodedText(html_entity_decode($m[1]));
        $this->assertStringContainsString('قميص كتان & شورت', $text);
        $this->assertStringContainsString('/online_store/product/'.$this->item['product'], $text);
    }

    public function test_admin_order_has_an_arabic_confirmation_link_for_the_customer(): void
    {
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 2, 'price' => 200],
        ], ['ref' => 'SO-4321', 'customer_name' => 'منى', 'customer_phone' => '+20 100 123 4567', 'total' => 450,
            'shipping_address' => '12 شارع الثورة #3 & الدور 2', 'shipping_city' => 'المنصورة']);
        $this->signIn($this->userWith(['Store_settings_view']));

        $url = $this->getJson("/api/store/orders/{$order->id}")->assertOk()->json('whatsapp_confirm_url');

        $this->assertStringStartsWith('https://wa.me/201001234567?text=', $url);
        $text = $this->decodedText($url);
        foreach (['منى', 'SO-4321', '450', 'ج.م', 'عدد القطع: 2', '12 شارع الثورة #3 & الدور 2، المنصورة', 'الدفع عند الاستلام'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringContainsString("\n", $text);
    }

    public function test_no_confirmation_link_without_a_mobile_number(): void
    {
        $order = $this->pendingOrder($this->b['client'], $this->b['warehouse'], [
            ['product_id' => $this->item['product'], 'product_variant_id' => $this->item['variant'], 'qty' => 1, 'price' => 200],
        ], ['ref' => 'SO-1', 'customer_phone' => '123']);
        $this->signIn($this->userWith(['Store_settings_view']));

        $this->getJson("/api/store/orders/{$order->id}")->assertOk()->assertJsonPath('whatsapp_confirm_url', null);
        $this->assertInstanceOf(OnlineOrder::class, $order);
    }
}
