<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser hardening headers on every response (web, api, files, errors).
 * A header a route already set is left alone, so a page that needs a
 * different policy can still send its own.
 *
 * HSTS is opt-in (SECURITY_HSTS=true) and only sent over HTTPS: once a
 * browser sees it, it refuses plain http for a year, which must not happen
 * on a local http install or before the certificate is confirmed working.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (! $response instanceof Response) {
            return $response;
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // camera: barcode scanning; geolocation: GPS attendance (own pages only).
            'Permissions-Policy' => 'camera=(self), microphone=(self), geolocation=(self)',
        ];

        if (config('security.hsts') && $request->isSecure()) {
            $hsts = 'max-age='.(int) config('security.hsts_max_age', 31536000);
            if (config('security.hsts_include_subdomains')) {
                $hsts .= '; includeSubDomains';
            }
            $headers['Strict-Transport-Security'] = $hsts;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
