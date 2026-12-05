<?php

return [

    /*
    |--------------------------------------------------------------------------
    | HTTP Strict Transport Security
    |--------------------------------------------------------------------------
    |
    | Sent by App\Http\Middleware\SecurityHeaders only when the request is
    | HTTPS and SECURITY_HSTS=true. Turn it on only after the site works over
    | https; browsers then refuse plain http for hsts_max_age seconds.
    |
    | The session cookie "secure" flag is separate: SESSION_SECURE_COOKIE in
    | .env (true on the live https site, false on local http).
    |
    */

    'hsts' => (bool) env('SECURITY_HSTS', false),

    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),

    'hsts_include_subdomains' => (bool) env('SECURITY_HSTS_SUBDOMAINS', false),

    /*
    | Reverse proxy / CDN in front of the site: "*" or comma-separated proxy
    | IPs whose X-Forwarded-* headers are trusted (App\Http\Middleware\TrustProxies).
    | Leave empty when the server itself serves https.
    */

    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

];
