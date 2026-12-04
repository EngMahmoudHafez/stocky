<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;

/** The default log rotates daily and keeps 14 days instead of one growing file. */
class Phase4SecurityLogsTest extends MysqlTestCase
{
    public function test_default_stack_writes_daily_files_kept_fourteen_days(): void
    {
        $this->assertSame(['daily'], config('logging.channels.stack.channels'));
        $this->assertSame(14, config('logging.channels.daily.days'));

        $handlers = Log::channel('stack')->getLogger()->getHandlers();
        $this->assertInstanceOf(RotatingFileHandler::class, $handlers[0]);
    }
}
