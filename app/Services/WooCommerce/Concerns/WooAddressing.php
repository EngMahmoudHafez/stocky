<?php

namespace App\Services\WooCommerce\Concerns;

use App\Models\Brand as PosBrand;
use App\Models\Category as PosCategory;
use App\Models\Client as PosClient;
use App\Models\Product;
use App\Models\product_warehouse;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\PaymentSale;
use App\Models\PaymentMethod;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WooCommerceLog;
use App\Models\WooCommerceSetting;
use App\Services\WooCommerce\Concerns\WooSyncCore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;
use App\Services\WooCommerce\Client;

/**
 * Address, country / state and email normalisation shared by the order and
 * customer sync. Moved verbatim from SyncService.
 */
trait WooAddressing
{
    /**
     * Split Stocky single-line address into Woo address_1/address_2.
     * Best-effort: supports newline-separated values if present.
     *
     * @return array{0:string,1:string}
     */
    private function splitAddressLines(string $address): array
    {
        $address = trim((string) $address);
        if ($address === '') {
            return ['', ''];
        }

        // If user stored newlines, map first line to address_1 and the rest to address_2.
        $normalized = str_replace(["\r\n", "\r"], "\n", $address);
        if (str_contains($normalized, "\n")) {
            $parts = array_values(array_filter(array_map('trim', explode("\n", $normalized)), fn ($v) => $v !== ''));
            if (empty($parts)) {
                return ['', ''];
            }
            $a1 = (string) array_shift($parts);
            $a2 = trim(implode(' ', $parts));
            return [$a1, $a2];
        }

        return [$address, ''];
    }

    /**
     * Join Woo address lines into a Stocky single-line address.
     */
    private function joinAddressLines(string $address1, string $address2): string
    {
        $a1 = trim((string) $address1);
        $a2 = trim((string) $address2);
        if ($a1 === '') {
            return $a2;
        }
        if ($a2 === '') {
            return $a1;
        }
        return trim($a1.' '.$a2);
    }

    private function normKey(string $s): string
    {
        $s = mb_strtolower(trim((string) $s));
        $s = preg_replace('/\s+/u', ' ', $s);
        // Keep letters/numbers/spaces only (works across locales)
        $s = preg_replace('/[^\p{L}\p{N} ]/u', '', $s);
        return trim((string) $s);
    }

    /**
     * Build country/state indexes from WooCommerce `/data/countries`.
     *
     * Returns:
     * - countriesByCode: [ 'MA' => 'Morocco', ... ]
     * - countryCodeByName: [ 'morocco' => 'MA', ... ] (normalized)
     * - statesByCountryCode: [ 'US' => [ 'CA' => 'California', ... ], ... ]
     * - stateCodeByName: [ 'US' => [ 'california' => 'CA', ... ], ... ] (normalized)
     */
    private function wooCountriesIndex(): array
    {
        static $idx = null;
        if (is_array($idx)) {
            return $idx;
        }

        $idx = [
            'countriesByCode' => [],
            'countryCodeByName' => [],
            'statesByCountryCode' => [],
            'stateCodeByName' => [],
        ];

        try {
            $res = $this->client->getNoRetry('data/countries', [], 20, 5);
            if (!$res->successful()) {
                return $idx;
            }

            $rows = $res->json();
            if (!is_array($rows)) {
                return $idx;
            }

            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $code = strtoupper(trim((string) ($row['code'] ?? '')));
                $name = trim((string) ($row['name'] ?? ''));
                if ($code === '') continue;
                if ($name !== '') {
                    $idx['countriesByCode'][$code] = $name;
                    $idx['countryCodeByName'][$this->normKey($name)] = $code;
                }

                $states = $row['states'] ?? null;
                if (is_array($states) && !empty($states)) {
                    foreach ($states as $st) {
                        if (!is_array($st)) continue;
                        $sc = strtoupper(trim((string) ($st['code'] ?? '')));
                        $sn = trim((string) ($st['name'] ?? ''));
                        if ($sc === '' || $sn === '') continue;
                        if (!isset($idx['statesByCountryCode'][$code])) {
                            $idx['statesByCountryCode'][$code] = [];
                        }
                        if (!isset($idx['stateCodeByName'][$code])) {
                            $idx['stateCodeByName'][$code] = [];
                        }
                        $idx['statesByCountryCode'][$code][$sc] = $sn;
                        $idx['stateCodeByName'][$code][$this->normKey($sn)] = $sc;
                    }
                }
            }
        } catch (\Throwable $e) {
            // ignore: fallback to raw values (codes)
        }

        return $idx;
    }

    private function resolveWooCountryName(string $countryCodeOrName): string
    {
        $raw = trim((string) $countryCodeOrName);
        if ($raw === '') return '';

        $idx = $this->wooCountriesIndex();
        $upper = strtoupper($raw);
        if (strlen($upper) === 2 && isset($idx['countriesByCode'][$upper])) {
            return (string) $idx['countriesByCode'][$upper];
        }

        $code = $idx['countryCodeByName'][$this->normKey($raw)] ?? null;
        if (is_string($code) && $code !== '' && isset($idx['countriesByCode'][$code])) {
            return (string) $idx['countriesByCode'][$code];
        }

        // Unknown: keep original
        return $raw;
    }

    private function resolveWooCountryCode(string $countryNameOrCode): string
    {
        $raw = trim((string) $countryNameOrCode);
        if ($raw === '') return '';

        $idx = $this->wooCountriesIndex();
        $upper = strtoupper($raw);
        if (strlen($upper) === 2 && isset($idx['countriesByCode'][$upper])) {
            return $upper;
        }

        $code = $idx['countryCodeByName'][$this->normKey($raw)] ?? null;
        if (is_string($code) && $code !== '') {
            return $code;
        }

        // Unknown: do NOT guess. Returning '' prevents overwriting Woo with invalid values.
        return '';
    }

    private function resolveWooStateName(string $stateCodeOrName, string $countryCodeOrName): string
    {
        $rawState = trim((string) $stateCodeOrName);
        if ($rawState === '') return '';

        $countryCode = $this->resolveWooCountryCode($countryCodeOrName);
        if ($countryCode === '') return $rawState;

        $idx = $this->wooCountriesIndex();
        $stateUpper = strtoupper($rawState);
        $byCode = $idx['statesByCountryCode'][$countryCode] ?? null;
        if (is_array($byCode) && isset($byCode[$stateUpper])) {
            return (string) $byCode[$stateUpper];
        }

        // If already a name, keep it
        return $rawState;
    }

    private function resolveWooStateCode(string $stateNameOrCode, string $countryCodeOrName): string
    {
        $rawState = trim((string) $stateNameOrCode);
        if ($rawState === '') return '';

        $countryCode = $this->resolveWooCountryCode($countryCodeOrName);
        if ($countryCode === '') return '';

        $idx = $this->wooCountriesIndex();
        $stateUpper = strtoupper($rawState);
        $byCode = $idx['statesByCountryCode'][$countryCode] ?? null;
        if (is_array($byCode) && !empty($byCode) && isset($byCode[$stateUpper])) {
            return $stateUpper;
        }

        // If Woo doesn't define states for this country, accept free text (Woo stores it as-is).
        if (!is_array($byCode) || empty($byCode)) {
            return $rawState;
        }

        $byName = $idx['stateCodeByName'][$countryCode] ?? null;
        if (is_array($byName)) {
            $code = $byName[$this->normKey($rawState)] ?? null;
            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        // Country has a known state list but we couldn't resolve -> don't overwrite.
        return '';
    }

    /**
     * Normalize email for matching: trim + lowercase
     */
    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
