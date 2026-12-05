<?php

namespace App\Console\Commands;

use Database\Seeders\TranslationSeeder;
use Illuminate\Console\Command;

/**
 * Re-applies the shipped UI strings (base files, reviewed wording and
 * seeders/translations/overrides) without touching texts the client edited.
 * Safe to run on every deploy.
 */
class SyncTranslations extends Command
{
    protected $signature = 'translations:sync';

    protected $description = 'Apply shipped UI translations, keeping client-edited texts';

    public function handle(): int
    {
        $this->call('db:seed', ['--class' => TranslationSeeder::class, '--force' => true]);

        return self::SUCCESS;
    }
}
