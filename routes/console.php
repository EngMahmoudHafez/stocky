<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->describe('Display an inspiring quote');

// Phase 4 – W2-C (storefront): runs from the existing every-minute
// `php artisan schedule:run` cron; no queue worker needed.
\Illuminate\Support\Facades\Schedule::command('store:notify-back-in-stock --limit=100')->hourly()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('store:image-variants --limit=150')->everyThirtyMinutes()->withoutOverlapping();
