<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Behind a CDN / reverse proxy (e.g. Hostinger CDN, Cloudflare) the app sees
 * plain http from the proxy, so request()->isSecure() is false: HSTS is never
 * sent and https URLs come out as http. TRUSTED_PROXIES in .env fixes that:
 * "*" trusts the X-Forwarded-* headers from any proxy, or list the proxy IPs
 * comma-separated. Empty (default) trusts nobody, which is the old behaviour
 * and right for a server that terminates https itself.
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        $value = trim((string) config('security.trusted_proxies', ''));
        if ($value === '') {
            return null;
        }

        return $value === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
