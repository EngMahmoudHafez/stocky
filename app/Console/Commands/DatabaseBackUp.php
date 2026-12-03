<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Dump the MySQL database to the private backup folder (config/backup.php).
 *
 * - Private folder: older versions wrote to storage/app/public/backup, which
 *   is web-served after `storage:link` — anyone could download the dump by
 *   guessing the date in its name. Existing dumps there are moved once.
 * - Retention: keeps the newest `backup.keep` dumps, and only prunes after a
 *   dump succeeded (the old code deleted every backup BEFORE dumping, so a
 *   failed run left none).
 * - Credentials: read through config() (env() is null after config:cache)
 *   and handed to mysqldump in a 0600 option file, never on the command line.
 */
class DatabaseBackUp extends Command
{
    protected $signature = 'database:backup';

    protected $description = 'Dump the database to the private backup folder and keep the newest copies';

    public function handle(): int
    {
        $dir = config('backup.path');
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            $this->line('ERROR_DETAILS: cannot create backup directory '.$dir);

            return 1;
        }
        $this->protectDirectory($dir);
        $this->moveLegacyPublicBackups($dir);

        $connection = config('database.connections.'.config('database.default'));
        $outputPath = $dir.DIRECTORY_SEPARATOR.'backup-'.Carbon::now()->format('Y-m-d-His').'.sql';

        $optionFile = $this->writeOptionFile($connection);
        $command = escapeshellarg((string) config('backup.dump_path'))
            .' --defaults-extra-file='.escapeshellarg($optionFile)
            .' --single-transaction --no-tablespaces '
            .escapeshellarg((string) ($connection['database'] ?? ''))
            .' > '.escapeshellarg($outputPath);

        $output = [];
        $exitCode = 1;
        try {
            \exec($command.' 2>&1', $output, $exitCode);
        } finally {
            @unlink($optionFile);
        }

        if ($exitCode !== 0 || ! is_file($outputPath) || filesize($outputPath) === 0) {
            $error = 'Exit code: '.$exitCode;
            if (! empty($output)) {
                $error .= "\n".implode("\n", $output);
            }
            @unlink($outputPath);
            $this->line('ERROR_DETAILS: '.$error);

            return $exitCode ?: 1;
        }

        @chmod($outputPath, 0640);
        $this->pruneOldBackups($dir, max(1, (int) config('backup.keep', 14)));
        $this->line('Backup written: '.basename($outputPath));

        return 0;
    }

    /** mysqldump [client] option file, readable only by this user. */
    private function writeOptionFile(array $connection): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dump');
        @chmod($path, 0600);
        $quote = fn ($value) => '"'.addcslashes((string) $value, "\\\"").'"';
        $lines = ['[client]', 'user='.$quote($connection['username'] ?? ''), 'password='.$quote($connection['password'] ?? '')];
        if (! empty($connection['unix_socket'])) {
            $lines[] = 'socket='.$quote($connection['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($connection['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($connection['port'] ?? 3306);
        }
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /** Deny web access in case the folder is ever placed under a public root. */
    private function protectDirectory(string $dir): void
    {
        $htaccess = $dir.DIRECTORY_SEPARATOR.'.htaccess';
        if (! is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
    }

    /** One-time move of dumps left in the old web-served folder. */
    private function moveLegacyPublicBackups(string $dir): void
    {
        $legacy = config('backup.legacy_public_path');
        if (! $legacy || ! is_dir($legacy) || realpath($legacy) === realpath($dir)) {
            return;
        }
        foreach (glob($legacy.DIRECTORY_SEPARATOR.'*.sql') ?: [] as $file) {
            $target = $dir.DIRECTORY_SEPARATOR.basename($file);
            if (! file_exists($target)) {
                @rename($file, $target);
            } else {
                @unlink($file);
            }
        }
    }

    private function pruneOldBackups(string $dir, int $keep): void
    {
        $files = glob($dir.DIRECTORY_SEPARATOR.'*.sql') ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
