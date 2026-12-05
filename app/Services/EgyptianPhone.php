<?php

namespace App\Services;

/**
 * Egyptian mobile numbers (W2-C): one canonical form for guest checkout,
 * order lookup, the per-phone daily cap, matching an existing client and
 * WhatsApp links.
 *
 *   canonical  01XXXXXXXXX   (11 digits, 010 / 011 / 012 / 015)
 *   whatsapp   201XXXXXXXXX  (country code, no plus, no leading zero)
 *
 * Accepts spaces, dashes, dots, brackets, Arabic-Indic / Persian digits and
 * the +20 / 0020 / 20 prefixes.
 */
class EgyptianPhone
{
    /** Canonical 01XXXXXXXXX, or null when it is not a valid Egyptian mobile. */
    public static function normalize(?string $raw): ?string
    {
        $digits = self::digits($raw);
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0020')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && $digits[0] === '1') {
            $digits = '0'.$digits;
        }

        return preg_match('/^01[0125]\d{8}$/', $digits) ? $digits : null;
    }

    /** 201XXXXXXXXX for wa.me, or null. */
    public static function whatsapp(?string $raw): ?string
    {
        $n = self::normalize($raw);

        return $n ? '20'.substr($n, 1) : null;
    }

    /**
     * wa.me digits for any number: an Egyptian mobile (201XXXXXXXXX), else an
     * international number written with + or 00 (8–15 digits). Null otherwise.
     */
    public static function whatsappAny(?string $raw): ?string
    {
        if ($eg = self::whatsapp($raw)) {
            return $eg;
        }
        $digits = self::digits($raw);
        if (! str_starts_with($digits, '00')) {
            return null;
        }
        $digits = substr($digits, 2);

        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? $digits : null;
    }

    /**
     * The ways the same number may already be stored on a client row
     * (for an exact-match lookup that can use the phone index).
     *
     * @return string[]
     */
    public static function storedForms(string $canonical): array
    {
        $rest = substr($canonical, 1); // 1XXXXXXXXX

        return [$canonical, '+20'.$rest, '20'.$rest, '0020'.$rest, '+20 '.$rest, $rest];
    }

    private static function digits(?string $raw): string
    {
        $s = strtr((string) $raw, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $s = trim($s);
        $plus = str_starts_with($s, '+');
        $digits = preg_replace('/\D+/', '', $s) ?? '';

        return $plus ? '00'.$digits : $digits;
    }
}
