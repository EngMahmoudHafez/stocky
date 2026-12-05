<?php

/*
|--------------------------------------------------------------------------
| Database backups
|--------------------------------------------------------------------------
|
| Dumps are written to a PRIVATE folder (never under storage/app/public, which
| `storage:link` serves to anyone who guesses the file name). They are listed,
| downloaded and deleted only through the authenticated Backup screen.
|
*/

return [

    // Private directory for .sql dumps.
    'path' => storage_path('app/backups'),

    // How many dumps to keep; older ones are removed after a successful dump.
    'keep' => (int) env('BACKUP_KEEP', 14),

    // mysqldump binary (full path on hosts where it is not on PATH).
    'dump_path' => env('DUMP_PATH', 'mysqldump'),

    // Folder used by older versions; its dumps are moved into `path` once.
    'legacy_public_path' => storage_path('app/public/backup'),
];
