<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\Route;

/** Browser hardening headers on every response (web, api, downloads). */
class Phase4SecurityHeadersTest extends MysqlTestCase
{
    private function assertHardened($response): void
    {
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        // geolocation stays allowed for our own pages (GPS attendance).
        $response->assertHeader('Permissions-Policy', 'camera=(self), microphone=(self), geolocation=(self)');
    }

    public function test_web_and_api_responses_carry_the_headers(): void
    {
        $this->assertHardened($this->get('/login'));
        $this->assertHardened($this->getJson('/api/ping'));
        $this->assertHardened($this->getJson('/api/products'));   // 401 still hardened
    }

    public function test_file_downloads_carry_the_headers(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'dl');
        file_put_contents($file, 'x');
        Route::get('/api/_phase4_download', fn () => response()->download($file, 'a.txt'))->middleware('api');

        $this->assertHardened($this->get('/api/_phase4_download')->assertOk()->assertDownload('a.txt'));
    }

    public function test_hsts_only_on_https_when_enabled(): void
    {
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

        config(['security.hsts' => true]);
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');   // plain http
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        config(['security.hsts' => false]);
        $this->get('https://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_https_behind_a_trusted_proxy_counts_as_https(): void
    {
        config(['security.hsts' => true]);
        $forwarded = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'];

        try {
            // Default: proxy headers are not trusted, so no HSTS on a forwarded request.
            $this->get('/login', $forwarded)->assertHeaderMissing('Strict-Transport-Security');

            config(['security.trusted_proxies' => '*']);
            $this->get('/login', $forwarded)->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        } finally {
            \Illuminate\Http\Request::setTrustedProxies([], \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        }
    }

    public function test_a_route_can_still_set_its_own_frame_policy(): void
    {
        Route::get('/api/_phase4_frame', fn () => response('ok')->header('X-Frame-Options', 'DENY'))->middleware('api');

        $this->get('/api/_phase4_frame')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    }
}
