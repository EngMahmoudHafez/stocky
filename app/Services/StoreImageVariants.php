<?php

namespace App\Services;

/**
 * W2-C: smaller WebP copies of product photos for the storefront (srcset).
 *
 * Copies live next to the originals in public/images/products/variants/
 * as {name}-{width}.webp and are made by `php artisan store:image-variants`
 * (scheduled; plain GD, which shared hosting has). Views only list the
 * copies that already exist, so a missing copy never blocks a page: the
 * browser simply loads the original.
 */
class StoreImageVariants
{
    public const WIDTHS = [400, 800, 1200];

    /** Skip images too big to decode safely within a shared-hosting memory limit (~5 bytes/pixel in GD). */
    private const MAX_PIXELS = 12_000_000;

    public function __construct(private ?string $dir = null)
    {
        $this->dir ??= public_path('images/products');
    }

    public static function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromstring') && function_exists('imagescale');
    }

    /** File name of a copy, relative to images/products/. */
    public static function variantName(string $filename, int $width): string
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $sub = trim(str_replace('\\', '/', pathinfo($filename, PATHINFO_DIRNAME)), './');

        return 'variants/'.($sub !== '' ? $sub.'/' : '').$base.'-'.$width.'.webp';
    }

    /**
     * "copy 400w, copy 800w, original 1000w" for the copies on disk, or null
     * (use the original only). The original is listed with its real width so
     * large / high-density screens can still pick it (with width descriptors
     * the plain src is not a candidate).
     */
    public function srcset(?string $filename): ?string
    {
        if (! self::eligible($filename)) {
            return null;
        }
        $parts = [];
        foreach (self::WIDTHS as $w) {
            $name = self::variantName($filename, $w);
            if (is_file($this->dir.'/'.$name)) {
                $parts[] = asset('images/products/'.$name).' '.$w.'w';
            }
        }
        if (! $parts) {
            return null;
        }
        $size = @getimagesize($this->dir.'/'.$filename);
        if (! $size || (int) $size[0] < 1) {
            return null;
        }
        $parts[] = asset('images/products/'.$filename).' '.(int) $size[0].'w';

        return implode(', ', $parts);
    }

    /**
     * Make the missing copies of one photo. Returns how many were written.
     * Widths at or above the original's width are skipped (no upscaling).
     */
    public function generate(string $filename): int
    {
        if (! self::supported() || ! self::eligible($filename)) {
            return 0;
        }
        $src = $this->dir.'/'.$filename;
        if (! is_file($src)) {
            return 0;
        }
        $info = @getimagesize($src);
        if (! $info || ! in_array($info[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return 0;
        }
        [$w0, $h0] = $info;
        if ($w0 < 1 || $h0 < 1 || $w0 * $h0 > self::MAX_PIXELS || ! self::fitsInMemory($w0 * $h0)) {
            return 0;
        }
        $todo = [];
        foreach (self::WIDTHS as $w) {
            $out = $this->dir.'/'.self::variantName($filename, $w);
            if ($w < $w0 && (! is_file($out) || filemtime($out) < filemtime($src))) {
                $todo[$w] = $out;
            }
        }
        if (! $todo) {
            return 0;
        }

        $img = @imagecreatefromstring((string) file_get_contents($src));
        if (! $img) {
            return 0;
        }
        imagepalettetotruecolor($img);
        imagealphablending($img, true);
        imagesavealpha($img, true);

        $made = 0;
        foreach ($todo as $w => $out) {
            $h = max(1, (int) round($h0 * $w / $w0));
            $scaled = imagescale($img, $w, $h, IMG_BICUBIC);
            if (! $scaled) {
                continue;
            }
            imagesavealpha($scaled, true);
            if (! is_dir(dirname($out))) {
                @mkdir(dirname($out), 0755, true);
            }
            // Write to a temp file first so a half-written copy is never served.
            $tmp = $out.'.tmp';
            if (@imagewebp($scaled, $tmp, 80) && @rename($tmp, $out)) {
                $made++;
            } else {
                @unlink($tmp);
            }
            imagedestroy($scaled);
        }
        imagedestroy($img);

        return $made;
    }

    /** Decoding needs roughly 5 bytes per pixel (+ the scaled copy); keep a margin under memory_limit. */
    private static function fitsInMemory(int $pixels): bool
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return true;
        }
        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= ['g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10][$unit] ?? 1;

        return memory_get_usage(true) + $pixels * 7 < $bytes * 0.8;
    }

    private static function eligible(?string $filename): bool
    {
        return is_string($filename) && $filename !== '' && $filename !== 'no-image.png'
            && ! str_contains($filename, '..') && ! preg_match('#^(https?:)?//#i', $filename)
            && preg_match('/\.(jpe?g|png|webp|gif)$/i', $filename) === 1;
    }
}
