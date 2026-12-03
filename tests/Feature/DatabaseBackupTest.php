<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Backups used to be written to a web-served folder, ran every minute once
 * cron existed, deleted every older copy first, and put the DB password on
 * the command line.
 */
class DatabaseBackupTest extends TestCase
{
    private string $dir;

    private string $legacy;

    protected function setUp(): void
    {
        parent::setUp();
        $base = sys_get_temp_dir().'/stocky-backup-test-'.uniqid();
        $this->dir = $base.'/backups';
        $this->legacy = $base.'/public-backup';
        config([
            'backup.path' => $this->dir,
            'backup.legacy_public_path' => $this->legacy,
            'backup.keep' => 3,
            // Stand-in for mysqldump: prints its arguments, exits 0.
            'backup.dump_path' => '/bin/echo',
            'database.default' => 'backup_test',
            'database.connections.backup_test' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'shop', 'username' => 'shop_user', 'password' => 'S3cret-Pass',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->dir));
        parent::tearDown();
    }

    public function test_dump_goes_to_the_private_folder_without_the_password_on_the_command_line(): void
    {
        $this->assertSame(0, Artisan::call('database:backup'));

        $dumps = glob($this->dir.'/*.sql');
        $this->assertCount(1, $dumps);
        $written = file_get_contents($dumps[0]);
        $this->assertStringContainsString('--defaults-extra-file=', $written);
        $this->assertStringNotContainsString('S3cret-Pass', $written);
        $this->assertFileExists($this->dir.'/.htaccess');
        $this->assertStringNotContainsString('/public/', $this->dir);
    }

    public function test_keeps_only_the_newest_copies_and_moves_legacy_public_dumps(): void
    {
        File::ensureDirectoryExists($this->dir);
        File::ensureDirectoryExists($this->legacy);
        foreach (['backup-2026-01-01.sql', 'backup-2026-01-02.sql', 'backup-2026-01-03.sql'] as $i => $name) {
            file_put_contents($this->dir.'/'.$name, 'old');
            touch($this->dir.'/'.$name, time() - 3600 * (10 - $i));
        }
        file_put_contents($this->legacy.'/backup-2025-12-31.sql', 'legacy');
        touch($this->legacy.'/backup-2025-12-31.sql', time() - 3600 * 20);

        $this->assertSame(0, Artisan::call('database:backup'));

        $kept = array_map('basename', glob($this->dir.'/*.sql'));
        $this->assertCount(3, $kept);
        $this->assertNotContains('backup-2025-12-31.sql', $kept, 'oldest (moved legacy) copy is pruned');
        $this->assertNotContains('backup-2026-01-01.sql', $kept);
        $this->assertFileDoesNotExist($this->legacy.'/backup-2025-12-31.sql', 'nothing left in the public folder');
    }

    public function test_a_failed_dump_keeps_the_existing_backups(): void
    {
        File::ensureDirectoryExists($this->dir);
        file_put_contents($this->dir.'/backup-2026-01-01.sql', 'good');
        config(['backup.dump_path' => '/bin/false']);

        $this->assertNotSame(0, Artisan::call('database:backup'));
        $this->assertSame(['backup-2026-01-01.sql'], array_map('basename', glob($this->dir.'/*.sql')));
    }

    public function test_backup_endpoints_require_login(): void
    {
        $this->getJson('/api/get_backup')->assertStatus(401);
        $this->getJson('/api/download_backup/backup-2026-01-01.sql')->assertStatus(401);
        $this->deleteJson('/api/delete_backup/backup-2026-01-01.sql')->assertStatus(401);
    }
}
