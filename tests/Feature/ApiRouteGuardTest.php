<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every API route needs a login, except a short, reviewed list. A new route
 * added outside the auth groups (like the old anonymous products_clean_names
 * or the print/PDF routes) fails this test until it is either protected or
 * consciously added here.
 */
class ApiRouteGuardTest extends TestCase
{
    /** Public on purpose: sign-in, signed webhooks, display data, translations. */
    private const PUBLIC = [
        'api/get-logo-setting', 'api/getAccessToken', 'api/languages', 'api/ping',
        'api/password/create', 'api/password/reset',
        'api/portal/login', 'api/portal/set-password', 'api/portal/validate-invite',
        'api/pos/customer-display/last-cart', 'api/translations/{locale}',
        'api/shopify/webhook', 'api/webhooks/incoming/{source}',
        'api/store/webhooks/flutterwave', 'api/store/webhooks/paypal',
        'api/store/webhooks/paystack', 'api/store/webhooks/razorpay',
    ];

    /** Public routes that take a password or token must be rate-limited. */
    private const MUST_THROTTLE = [
        'api/getAccessToken', 'api/password/create', 'api/password/reset',
        'api/portal/login', 'api/portal/set-password',
    ];

    private function apiRoutes()
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/'));
    }

    public function test_every_api_route_requires_login_unless_reviewed_public(): void
    {
        $unprotected = $this->apiRoutes()
            ->reject(fn ($r) => in_array($r->uri(), self::PUBLIC, true))
            ->reject(fn ($r) => collect($r->gatherMiddleware())->contains(
                fn ($m) => is_string($m) && (str_starts_with($m, 'auth') || str_contains($m, 'Authenticate'))
            ))
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $unprotected, "API routes without login:\n".implode("\n", $unprotected));
    }

    public function test_public_credential_routes_are_rate_limited(): void
    {
        foreach (self::MUST_THROTTLE as $uri) {
            $route = $this->apiRoutes()->first(fn ($r) => $r->uri() === $uri);
            $this->assertNotNull($route, "$uri missing");
            $this->assertTrue(
                collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle')),
                "$uri must be throttled"
            );
        }
    }

    public function test_store_pages_need_store_permission_and_render_safely(): void
    {
        $this->postJson('/api/store/pages', ['title' => 'x', 'content' => '<script>x</script>'])->assertStatus(401);

        $clean = \App\Support\SafeHtml::clean('<p>مرحبا</p><script>alert(1)</script><img src="x.png" onerror="alert(1)"><a href="javascript:alert(1)">x</a>');
        $this->assertStringContainsString('<p>مرحبا</p>', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
    }
}
