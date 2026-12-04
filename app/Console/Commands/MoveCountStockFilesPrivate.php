<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\CountStockFiles;
use Illuminate\Console\Command;

/**
 * One-off after deploying phase 4: moves old stock-count sheets out of the
 * public folder. Safe to run again; sheets not moved here are also moved on
 * their first download.
 */
class MoveCountStockFilesPrivate extends Command
{
    protected $signature = 'count-stock:move-private';

    protected $description = 'Move stock-count sheets from public/images/count_stock to private storage';

    public function handle(): int
    {
        $moved = CountStockFiles::moveAllLegacy();
        $this->info("Moved {$moved} stock-count file(s) to ".CountStockFiles::directory());

        return self::SUCCESS;
    }
}
