<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Stock-count sheets (Products → Count Stock) live in storage/app/count_stock,
 * outside the web root, and are only served by the authenticated download
 * endpoint. Sheets made before phase 4 sit in public/images/count_stock;
 * moveLegacy() / moveAllLegacy() bring them over (first download, or the
 * count-stock:move-private command).
 */
final class CountStockFiles
{
    public static function directory(): string
    {
        return storage_path('app/count_stock');
    }

    public static function legacyDirectory(): string
    {
        return public_path('images/count_stock');
    }

    /** Unguessable name for a new sheet. */
    public static function newName(): string
    {
        return 'count_'.now()->format('Ymd').'_'.Str::random(32).'.xlsx';
    }

    /** basename() keeps a stored name from pointing outside the folder. */
    public static function privatePath(string $name): string
    {
        return self::directory().DIRECTORY_SEPARATOR.basename($name);
    }

    public static function write(string $name, string $contents): void
    {
        File::ensureDirectoryExists(self::directory(), 0750);
        File::put(self::privatePath($name), $contents);
    }

    /** Private path of a stored sheet, moving an old public copy first; null if missing. */
    public static function resolve(string $name): ?string
    {
        $path = self::privatePath($name);
        if (! is_file($path)) {
            self::moveLegacy($name);
        }

        return is_file($path) ? $path : null;
    }

    public static function moveLegacy(string $name): bool
    {
        $legacy = self::legacyDirectory().DIRECTORY_SEPARATOR.basename($name);
        if (basename($name) === '' || ! is_file($legacy)) {
            return false;
        }
        File::ensureDirectoryExists(self::directory(), 0750);
        $target = self::privatePath($name);
        if (is_file($target)) {
            return File::delete($legacy);
        }

        return File::move($legacy, $target);
    }

    /** @return int number of files moved out of public/ */
    public static function moveAllLegacy(): int
    {
        if (! is_dir(self::legacyDirectory())) {
            return 0;
        }
        $moved = 0;
        foreach (File::files(self::legacyDirectory()) as $file) {
            if (strtolower($file->getExtension()) === 'xlsx' && self::moveLegacy($file->getFilename())) {
                $moved++;
            }
        }

        return $moved;
    }
}
