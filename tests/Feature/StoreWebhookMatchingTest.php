<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Api\Store\WebhookController;
use App\Models\OnlineOrder;
use App\Models\StoreSetting;
use App\Services\PaystackService;
use Tests\TestCase;

/**
 * A validly signed gateway event used to mark ANY order paid (looked up by
 * the metadata id), with no check of method, reference or amount; and an
 * unset Paystack secret made the HMAC key '' so anyone could sign one.
 */
class StoreWebhookMatchingTest extends TestCase
{
    private function mismatch(string $gateway, OnlineOrder $order, array $result): ?string
    {
        $method = new \ReflectionMethod(WebhookController::class, 'paymentMismatch');
        $method->setAccessible(true);

        return $method->invoke(new WebhookController(), $gateway, $order, $result);
    }

    private function order(array $attrs): OnlineOrder
    {
        return (new OnlineOrder())->forceFill($attrs + ['id' => 7, 'total' => 1250.00]);
    }

    private function paidEvent(array $over = []): array
    {
        return $over + [
            'valid' => true, 'status' => 'paid', 'online_order_id' => 7,
            'gateway_payment_id' => 'ref-ABC', 'transaction_id' => '99',
            'amount' => 1250.00, 'currency' => 'EGP',
        ];
    }

    public function test_matching_payment_is_accepted(): void
    {
        $order = $this->order(['payment_method' => 'paystack', 'paystack_reference' => 'ref-ABC']);

        $this->assertNull($this->mismatch('paystack', $order, $this->paidEvent()));
    }

    public function test_cash_on_delivery_order_cannot_be_marked_paid_by_a_gateway(): void
    {
        $order = $this->order(['payment_method' => 'cod', 'paystack_reference' => 'ref-ABC']);

        $this->assertNotNull($this->mismatch('paystack', $order, $this->paidEvent()));
    }

    public function test_a_small_payment_carrying_the_order_id_is_ignored(): void
    {
        $order = $this->order(['payment_method' => 'paystack', 'paystack_reference' => 'ref-ABC']);

        $this->assertNotNull($this->mismatch('paystack', $order, $this->paidEvent(['amount' => 1.00])));
        $this->assertNotNull($this->mismatch('paystack', $order, $this->paidEvent(['amount' => null])));
    }

    public function test_someone_elses_transaction_reference_is_ignored(): void
    {
        $order = $this->order(['payment_method' => 'paystack', 'paystack_reference' => 'ref-ABC']);

        $this->assertNotNull($this->mismatch('paystack', $order, $this->paidEvent(['gateway_payment_id' => 'attacker-ref', 'transaction_id' => '1'])));
        $noRef = $this->order(['payment_method' => 'paystack', 'paystack_reference' => null]);
        $this->assertNotNull($this->mismatch('paystack', $noRef, $this->paidEvent()));
    }

    public function test_other_currency_is_ignored(): void
    {
        $order = $this->order(['payment_method' => 'paystack', 'paystack_reference' => 'ref-ABC']);

        $this->assertNotNull($this->mismatch('paystack', $order, $this->paidEvent(['currency' => 'USD'])));
    }

    public function test_paypal_capture_matches_its_checkout_order_id(): void
    {
        $order = $this->order(['payment_method' => 'paypal', 'paypal_order_id' => 'PP-ORDER-1']);

        $this->assertNull($this->mismatch('paypal', $order, $this->paidEvent([
            'gateway_payment_id' => 'CAPTURE-9', 'transaction_id' => 'CAPTURE-9', 'related_order_id' => 'PP-ORDER-1',
        ])));
        $this->assertNotNull($this->mismatch('paypal', $order, $this->paidEvent([
            'gateway_payment_id' => 'CAPTURE-9', 'transaction_id' => 'CAPTURE-9', 'related_order_id' => 'PP-OTHER',
        ])));
    }

    public function test_failed_event_needs_the_same_gateway_and_reference_but_no_amount(): void
    {
        $order = $this->order(['payment_method' => 'paystack', 'paystack_reference' => 'ref-ABC']);
        $method = new \ReflectionMethod(WebhookController::class, 'paymentMismatch');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(new WebhookController(), 'paystack', $order, $this->paidEvent(['amount' => null]), false));
        $this->assertNotNull($method->invoke(new WebhookController(), 'paystack', $order, $this->paidEvent(['gateway_payment_id' => 'other', 'transaction_id' => '1']), false));
    }

    public function test_paystack_rejects_events_when_no_secret_is_configured(): void
    {
        $service = new PaystackService();
        $prop = new \ReflectionProperty(PaystackService::class, 'settings');
        $prop->setAccessible(true);
        $prop->setValue($service, (new StoreSetting())->forceFill(['paystack_secret_key' => '']));

        $payload = json_encode(['event' => 'charge.success', 'data' => ['reference' => 'x', 'amount' => 100, 'metadata' => ['online_order_id' => 1]]]);
        $forged = hash_hmac('sha512', $payload, '');

        $this->assertFalse($service->verifyWebhook($payload, $forged)['valid']);
    }
}
