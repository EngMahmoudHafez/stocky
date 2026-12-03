<?php

/*
|--------------------------------------------------------------------------
| Hidden platform-master login (/super/{access_slug})
|--------------------------------------------------------------------------
|
| OFF by default. The vendor shipped this enabled with a fixed slug, email and
| password that are identical in every copy of the product — anyone who knew
| them could open the SaaS super-admin panel and download a database backup.
|
| It only works when MASTER_ENABLED=true AND a slug, email and password are
| all set in .env (never in this file). Leave it off on single-tenant installs.
|
*/

return [

    'enabled' => (bool) env('MASTER_ENABLED', false),

    'access_slug' => env('MASTER_ACCESS_SLUG'),

    'email' => env('MASTER_EMAIL'),

    'password' => env('MASTER_PASSWORD'),

    'name' => env('MASTER_NAME', 'Platform Master'),
];
