<?php

namespace App\Console\Commands;

use App\Services\StockReservationService;
use Illuminate\Console\Command;

/**
 * Frees stock held by unpaid online orders whose hold expired (customer
 * never finished paying on the gateway). Paid orders keep their hold.
 * Schedule hourly: $schedule->command('store:release-expired-reservations')->hourly();
 */
class ReleaseExpiredStockReservations extends Command
{
    protected $signature = 'store:release-expired-reservations';

    protected $description = 'Release stock reserved by unpaid online orders whose hold has expired';

    public function handle(StockReservationService $reservations): int
    {
        $released = $reservations->releaseExpired();
        $this->info("Released {$released} expired stock reservation(s).");

        return self::SUCCESS;
    }
}
