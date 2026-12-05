<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cache-busting version strings for public assets (storefront CSS/JS, icons).
 *
 * The version is a content hash, so it changes whenever the file content
 * changes, even when a deployment preserves modification times. Hashing every
 * file on every request is wasted work though, so the hash is cached under a
 * key built from the file's stat data: size, mtime, inode and ctime. ctime is
 * set by the filesystem on any write or rename and cannot be carried over by
 * deploy tools (rsync -t, tar, unzip, cp -p only restore mtime), so a new file
 * always gets a new key and is hashed once. The result is also kept in memory
 * for the rest of the process (cheap repeat lookups in one request / worker).
 */
final class StoreAssetVersion
{
    /** @var array<string, string> stat key => version */
    private static array $memo = [];

    /** Version for a file under public/ (e.g. "js/storefront.css"). */
    public static function of(string $publicPath): string
    {
        $path = public_path(ltrim($publicPath, '/'));

        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            return '0';
        }

        $key = implode(':', [$publicPath, $stat['size'], $stat['mtime'], $stat['ino'], $stat['ctime']]);

        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }

        try {
            $version = Cache::rememberForever('store-asset-v:' . sha1($key), fn () => self::hash($path));
        } catch (\Throwable $e) {
            // Cache store unavailable: fall back to hashing (the old behaviour).
            $version = self::hash($path);
        }

        return self::$memo[$key] = $version;
    }

    /** URL with ?v= for a file under public/, via asset() unless $rootRelative. */
    public static function url(string $publicPath, bool $rootRelative = false): string
    {
        $base = $rootRelative ? '/' . ltrim($publicPath, '/') : asset($publicPath);

        return $base . '?v=' . self::of($publicPath);
    }

    private static function hash(string $path): string
    {
        $h = @hash_file('sha256', $path);

        return $h === false ? '0' : substr($h, 0, 20);
    }
}
