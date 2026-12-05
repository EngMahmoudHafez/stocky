<?php

namespace App\Services\WooCommerce;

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
use App\Services\WooCommerce\Concerns\WooAddressing;
use App\Services\WooCommerce\Concerns\WooProductImages;
use App\Services\WooCommerce\Concerns\WooBrandImages;

/**
 * Customer sync: push / pull all or one customer, Woo customer lookup by email
 * or phone, and the sync-issue flags kept on the clients table.
 *
 * Moved verbatim from SyncService, which builds this class with its Client and
 * delegates to it, so every caller keeps using SyncService.
 */
class CustomerSync
{
    use WooSyncCore;
    use WooAddressing;

    // ---------------------------------------------------------------------
    // Customer sync issue tracking (stored on clients table)
    // ---------------------------------------------------------------------
    private function setClientSyncIssue(PosClient $client, string $type, string $message, string $source): void
    {
        try {
            $client->sync_issue_type = $type;
            $client->sync_issue_message = $message;
            $client->sync_issue_source = $source;
            $client->sync_issue_at = now();
            $client->save();
        } catch (\Throwable $e) {
            // Best-effort: do not break sync for issue tracking
        }
    }

    private function clearClientSyncIssue(PosClient $client): void
    {
        try {
            if ($client->sync_issue_type === null
                && $client->sync_issue_message === null
                && $client->sync_issue_source === null
                && $client->sync_issue_at === null) {
                return;
            }
            $client->sync_issue_type = null;
            $client->sync_issue_message = null;
            $client->sync_issue_source = null;
            $client->sync_issue_at = null;
            $client->save();
        } catch (\Throwable $e) {
            // Best-effort
        }
    }

    /**
     * Push POS clients (customers) to WooCommerce.
     *
     * Loop Stocky customers:
     *   - If woocommerce_id exists → UPDATE
     *   - Else:
     *       - Search Woo by email (best & safest)
     *       - If found → save ID → UPDATE
     *       - If not found, search by phone (optional fallback)
     *       - If found → save ID → UPDATE
     *       - If not found → CREATE → save ID
     *
     * Priority matching: Email first, then Phone (optional fallback).
     * Skips clients without email (WooCommerce requires it).
     */
    public function pushCustomers(bool $onlyUnsynced = false, ?callable $progress = null): array
    {
        $created = 0;
        $updated = 0;
        $errors = 0;
        $processed = 0;
        $skipped = 0;
        $linkedByEmail = 0;
        $linkedByPhone = 0;

        // Warm country/state index once (used to convert Stocky names -> Woo codes)
        $this->wooCountriesIndex();

        $query = PosClient::whereNull('deleted_at');
        if ($onlyUnsynced) {
            $query->whereNull('woocommerce_id');
        }

        $query->orderBy('id')->chunk(100, function ($clients) use (&$created, &$updated, &$errors, &$processed, &$skipped, &$linkedByEmail, &$linkedByPhone, $progress) {
            foreach ($clients as $client) {
                try {
                    $email = trim((string) ($client->email ?? ''));
                    $normalizedEmail = $this->normalizeEmail($email);

                    $name = trim((string) ($client->name ?? ''));
                    $firstName = trim((string) ($client->firstname ?? ''));
                    $lastName = trim((string) ($client->lastname ?? ''));
                    if ($firstName === '' && $lastName === '' && $name !== '') {
                        if (preg_match('/^(.+?)\s+(.+)$/u', $name, $m)) {
                            $firstName = $m[1];
                            $lastName = $m[2];
                        } else {
                            $firstName = $name;
                        }
                    }

                    $wooCountry = $this->resolveWooCountryCode((string) ($client->country ?? ''));
                    $wooState = $this->resolveWooStateCode((string) ($client->state ?? ''), $wooCountry);

                    $billing = [
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'company' => '',
                        'address_1' => $this->splitAddressLines((string) ($client->adresse ?? ''))[0],
                        'address_2' => $this->splitAddressLines((string) ($client->adresse ?? ''))[1],
                        'city' => (string) ($client->city ?? ''),
                        'state' => $wooState,
                        'postcode' => (string) ($client->zip ?? ''),
                        'phone' => (string) ($client->phone ?? ''),
                    ];
                    if ($wooCountry !== '') {
                        $billing['country'] = $wooCountry;
                    } else {
                        $this->setClientSyncIssue($client, 'country_unmapped', 'Could not map Stocky country to a valid WooCommerce country code. Use a supported country name (Woo language) or ISO code.', 'push');
                    }
                    if ($wooState === '' && trim((string) ($client->state ?? '')) !== '') {
                        $this->setClientSyncIssue($client, 'state_unmapped', 'Could not map Stocky state to a valid WooCommerce state code for the selected country.', 'push');
                    }
                    if ($email !== '') {
                        $billing['email'] = $email;
                    }
                    $shipping = [
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'company' => '',
                        'address_1' => $this->splitAddressLines((string) ($client->adresse ?? ''))[0],
                        'address_2' => $this->splitAddressLines((string) ($client->adresse ?? ''))[1],
                        'city' => (string) ($client->city ?? ''),
                        'state' => $wooState,
                        'postcode' => (string) ($client->zip ?? ''),
                    ];
                    if ($wooCountry !== '') {
                        $shipping['country'] = $wooCountry;
                    }

                    $payload = [
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        // WooCommerce REST v3 uses `billing`/`shipping`.
                        // Keep legacy keys too (some older integrations used *_address).
                        'billing' => $billing,
                        'shipping' => $shipping,
                        'billing_address' => $billing,
                        'shipping_address' => $shipping,
                    ];
                    if ($email !== '') {
                        $payload['email'] = $email;
                    }
                    if ($name !== '' && empty($client->woocommerce_id)) {
                        $payload['username'] = $name;
                    }
                    // Map extra fields to Woo meta (best-effort; doesn't require plugins)
                    $meta = [];
                    if ($name !== '') {
                        $meta[] = ['key' => 'nickname', 'value' => (string) $name];
                    }
                    // If tax_number is explicitly set (even empty), propagate to Woo.
                    // This allows clearing the value in Woo when user clears it in Stocky.
                    if ($client->tax_number !== null) {
                        $meta[] = ['key' => 'tax_number', 'value' => (string) $client->tax_number];
                        $meta[] = ['key' => 'vat_number', 'value' => (string) $client->tax_number];
                    }
                    if (!empty($meta)) {
                        $payload['meta_data'] = $meta;
                    }

                    $wooId = ! empty($client->woocommerce_id) ? (int) $client->woocommerce_id : null;
                    $wasUpdate = false;
                    $hadIssue = false;

                    // If email is empty and we don't have a Woo ID → can't match/create (manual link required)
                    if ($email === '' && $wooId === null) {
                        $skipped++;
                        $this->log('customers.push', 'info', 'Skipped client without email (requires manual link)', ['client_id' => $client->id]);
                        $this->setClientSyncIssue($client, 'missing_email', 'Stocky customer has no email. Add an email or manually link to a Woo customer.', 'push');
                        $processed++;
                        continue;
                    }

                    if ($wooId !== null) {
                        // ── If woocommerce_id exists → USE AS PRIMARY KEY → UPDATE ────────
                        // Email overwrite rules:
                        // - If Stocky email is empty: do NOT overwrite Woo email
                        // - If Stocky email is non-empty: only overwrite if unique in Woo (or belongs to same Woo customer)
                        if ($email !== '') {
                            $emailOwnerId = $this->findWooCustomerIdByEmail($normalizedEmail);
                            if ($emailOwnerId === -1 || ($emailOwnerId > 0 && $emailOwnerId !== $wooId)) {
                                unset($payload['email']);
                                if (isset($payload['billing']) && is_array($payload['billing'])) unset($payload['billing']['email']);
                                if (isset($payload['billing_address']) && is_array($payload['billing_address'])) unset($payload['billing_address']['email']);
                                $this->log('customers.push', 'warning', 'Skipped email overwrite due to Woo email uniqueness conflict (woocommerce_id match)', [
                                    'client_id' => $client->id,
                                    'woocommerce_id' => $wooId,
                                    'email' => $email,
                                    'email_owner_id' => $emailOwnerId,
                                ]);
                                $hadIssue = true;
                                if ($emailOwnerId === -1) {
                                    $this->setClientSyncIssue($client, 'ambiguous_email', 'Multiple WooCommerce customers match this email. Manual link required.', 'push');
                                } else {
                                    $this->setClientSyncIssue($client, 'id_email_mismatch', 'Woo email belongs to a different Woo customer than the linked woocommerce_id. Manual review required.', 'push');
                                }
                            }
                        } else {
                            unset($payload['email']);
                            if (isset($payload['billing']) && is_array($payload['billing'])) unset($payload['billing']['email']);
                            if (isset($payload['billing_address']) && is_array($payload['billing_address'])) unset($payload['billing_address']['email']);
                        }

                        $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                        $wasUpdate = true;
                        if ($res->status() === 404) {
                            // WooCommerce customer not found, clear the ID and try email matching
                            $client->woocommerce_id = null;
                            $client->save();
                            $wooId = null;
                            $hadIssue = true;
                            $this->setClientSyncIssue($client, 'woo_not_found', 'Linked WooCommerce customer was not found (404). Please re-link or sync again.', 'push');
                        }
                    }

                    if ($wooId === null) {
                        // ── If woocommerce_id IS null → Match by email ────────────────────
                        if ($email === '') {
                            $skipped++;
                            $this->log('customers.push', 'info', 'Skipped client without email after Woo ID cleared (requires manual link)', ['client_id' => $client->id]);
                            $this->setClientSyncIssue($client, 'missing_email', 'Stocky customer has no email. Add an email or manually link to a Woo customer.', 'push');
                            $processed++;
                            continue;
                        }

                        $foundId = $this->findWooCustomerIdByEmail($normalizedEmail);
                        
                        if ($foundId === -1) {
                            // Multiple Woo customers share same email → ambiguous, require manual link
                            $skipped++;
                            $this->log('customers.push', 'warning', 'Ambiguous email match: multiple WooCommerce customers found', [
                                'client_id' => $client->id,
                                'email' => $email,
                            ]);
                            $hadIssue = true;
                            $this->setClientSyncIssue($client, 'ambiguous_email', 'Multiple WooCommerce customers match this email. Manual link required.', 'push');
                            $processed++;
                            continue;
                        } elseif ($foundId > 0) {
                            // If a Woo customer with that email exists → link it by saving woocommerce_id locally
                            $client->woocommerce_id = $foundId;
                            $client->save();
                            $linkedByEmail++;
                            $this->log('customers.push', 'info', 'Linked existing Woo customer by email', [
                                'client_id' => $client->id,
                                'email' => $email,
                                'woocommerce_id' => $foundId,
                            ]);
                            $wooId = $foundId;
                            $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                            $wasUpdate = true;
                        } else {
                            // $foundId === 0 means no match found, create new customer
                            // If not found → CREATE → save returned woocommerce_id
                            $res = $this->client->postNoRetry('customers', $payload, 20, 5);
                            $wasUpdate = false;
                        }
                    }

                    if (! $res->successful()) {
                        $status = $res->status();
                        $body = $res->body();
                        
                        // Check if error is due to duplicate email (enforce email uniqueness)
                        if ($status === 400 || $status === 422) {
                            $errorData = json_decode($body, true);
                            $errorMessage = is_array($errorData) ? ($errorData['message'] ?? $errorData['error'] ?? $body) : $body;
                            
                            if (stripos($errorMessage, 'email') !== false && (stripos($errorMessage, 'already') !== false || stripos($errorMessage, 'exists') !== false || stripos($errorMessage, 'duplicate') !== false)) {
                                // Email already exists in WooCommerce, try to find and update
                                $foundId = $this->findWooCustomerIdByEmail($normalizedEmail);
                                if ($foundId === -1) {
                                    // Ambiguous - multiple matches
                                    $skipped++;
                                    $this->log('customers.push', 'warning', 'Ambiguous email match during error recovery', [
                                        'client_id' => $client->id,
                                        'email' => $email,
                                    ]);
                                    $processed++;
                                    continue;
                                } elseif ($foundId > 0) {
                                    $client->woocommerce_id = $foundId;
                                    $client->save();
                                    $linkedByEmail++;
                                    $wooId = $foundId;
                                    $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                                    $wasUpdate = true;
                                    
                                    if ($res->successful()) {
                                        $body = $res->json();
                                        $data = is_array($body) ? ($body['customer'] ?? $body) : [];
                                        $remoteId = is_array($data) ? (int) ($data['id'] ?? 0) : 0;
                                        if ($remoteId > 0) {
                                            if ($client->woocommerce_id !== $remoteId) {
                                                $client->woocommerce_id = $remoteId;
                                                $client->save();
                                            }
                                            $wasUpdate ? $updated++ : $created++;
                                        }
                                        $processed++;
                                        continue;
                                    }
                                }
                                // $foundId === 0 means no match found, continue to error handling
                            }
                        }
                        
                        $errors++;
                        $this->log('customers.push', 'error', 'Woo request failed', [
                            'status' => $status,
                            'body' => $body,
                            'client_id' => $client->id,
                            'email' => $email,
                        ]);
                        $hadIssue = true;
                        $this->setClientSyncIssue($client, 'woo_request_failed', 'WooCommerce request failed. Check logs / credentials and retry sync.', 'push');
                        $processed++;
                        continue;
                    }

                    $body = $res->json();
                    $data = is_array($body) ? ($body['customer'] ?? $body) : [];
                    $remoteId = is_array($data) ? (int) ($data['id'] ?? 0) : 0;

                    if ($remoteId > 0) {
                        if ($client->woocommerce_id !== $remoteId) {
                            $client->woocommerce_id = $remoteId;
                            $client->save();
                        }
                        $wasUpdate ? $updated++ : $created++;
                        if (!$hadIssue) {
                            $this->clearClientSyncIssue($client);
                        }
                    } else {
                        $errors++;
                        $this->log('customers.push', 'error', 'Missing id in Woo response', [
                            'body' => $body,
                            'client_id' => $client->id,
                        ]);
                        $hadIssue = true;
                        $this->setClientSyncIssue($client, 'woo_request_failed', 'WooCommerce response missing customer id. Retry sync.', 'push');
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log('customers.push', 'error', $e->getMessage(), ['client_id' => $client->id]);
                    $this->setClientSyncIssue($client, 'woo_request_failed', 'Unexpected error during sync. Retry sync.', 'push');
                } finally {
                    $processed++;
                }
            }

            if ($progress) {
                $progress(['processed' => $processed, 'created' => $created, 'updated' => $updated, 'errors' => $errors, 'skipped' => $skipped, 'linked_by_email' => $linkedByEmail, 'linked_by_phone' => $linkedByPhone]);
            }
        });

        $this->log('customers.push', 'info', 'Customers push completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'skipped' => $skipped,
            'linked_by_email' => $linkedByEmail,
            'linked_by_phone' => $linkedByPhone,
        ]);

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors, 'skipped' => $skipped, 'linked_by_email' => $linkedByEmail, 'linked_by_phone' => $linkedByPhone];
    }

    /**
     * Push a single Stocky customer to WooCommerce
     */
    public function pushSingleCustomer(int $customerId): array
    {
        $client = PosClient::whereNull('deleted_at')->find($customerId);
        if (!$client) {
            return ['ok' => false, 'error' => 'Customer not found'];
        }

        $email = trim((string) ($client->email ?? ''));
        $normalizedEmail = $this->normalizeEmail($email);

        try {
            // Warm country/state index once (used to convert Stocky names -> Woo codes)
            $this->wooCountriesIndex();

            $name = trim((string) ($client->name ?? ''));
            $firstName = trim((string) ($client->firstname ?? ''));
            $lastName = trim((string) ($client->lastname ?? ''));
            if ($firstName === '' && $lastName === '' && $name !== '') {
                if (preg_match('/^(.+?)\s+(.+)$/u', $name, $m)) {
                    $firstName = $m[1];
                    $lastName = $m[2];
                } else {
                    $firstName = $name;
                }
            }

            $wooCountry = $this->resolveWooCountryCode((string) ($client->country ?? ''));
            $wooState = $this->resolveWooStateCode((string) ($client->state ?? ''), $wooCountry);

            $billing = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company' => '',
                'address_1' => $this->splitAddressLines((string) ($client->adresse ?? ''))[0],
                'address_2' => $this->splitAddressLines((string) ($client->adresse ?? ''))[1],
                'city' => (string) ($client->city ?? ''),
                'state' => $wooState,
                'postcode' => (string) ($client->zip ?? ''),
                'phone' => (string) ($client->phone ?? ''),
            ];
            if ($wooCountry !== '') {
                $billing['country'] = $wooCountry;
            } else {
                $this->setClientSyncIssue($client, 'country_unmapped', 'Could not map Stocky country to a valid WooCommerce country code. Use a supported country name (Woo language) or ISO code.', 'push');
            }
            if ($wooState === '' && trim((string) ($client->state ?? '')) !== '') {
                $this->setClientSyncIssue($client, 'state_unmapped', 'Could not map Stocky state to a valid WooCommerce state code for the selected country.', 'push');
            }
            if ($email !== '') {
                $billing['email'] = $email;
            }
            $shipping = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company' => '',
                'address_1' => $this->splitAddressLines((string) ($client->adresse ?? ''))[0],
                'address_2' => $this->splitAddressLines((string) ($client->adresse ?? ''))[1],
                'city' => (string) ($client->city ?? ''),
                'state' => $wooState,
                'postcode' => (string) ($client->zip ?? ''),
            ];
            if ($wooCountry !== '') {
                $shipping['country'] = $wooCountry;
            }

            $payload = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                // WooCommerce REST v3 uses `billing`/`shipping`.
                // Keep legacy keys too (some older integrations used *_address).
                'billing' => $billing,
                'shipping' => $shipping,
                'billing_address' => $billing,
                'shipping_address' => $shipping,
            ];
            if ($email !== '') {
                $payload['email'] = $email;
            }
            if ($name !== '' && empty($client->woocommerce_id)) {
                $payload['username'] = $name;
            }
            // Map extra fields to Woo meta (best-effort; doesn't require plugins)
            $meta = [];
            if ($name !== '') {
                $meta[] = ['key' => 'nickname', 'value' => (string) $name];
            }
            // If tax_number is explicitly set (even empty), propagate to Woo.
            // This allows clearing the value in Woo when user clears it in Stocky.
            if ($client->tax_number !== null) {
                $meta[] = ['key' => 'tax_number', 'value' => (string) $client->tax_number];
                $meta[] = ['key' => 'vat_number', 'value' => (string) $client->tax_number];
            }
            if (!empty($meta)) {
                $payload['meta_data'] = $meta;
            }

            $wooId = !empty($client->woocommerce_id) ? (int) $client->woocommerce_id : null;
            $wasUpdate = false;
            $hadIssue = false;

            // If email is empty and we don't have a Woo ID → can't match/create (manual link required)
            if ($email === '' && $wooId === null) {
                $this->setClientSyncIssue($client, 'missing_email', 'Stocky customer has no email. Add an email or manually link to a Woo customer.', 'push');
                return ['ok' => false, 'error' => 'Customer must have an email to sync (requires manual link)'];
            }

            if ($wooId !== null) {
                // If woocommerce_id exists → USE AS PRIMARY KEY → UPDATE
                // Email overwrite rules:
                // - If Stocky email is empty: do NOT overwrite Woo email
                // - If Stocky email is non-empty: only overwrite if unique in Woo (or belongs to same Woo customer)
                if ($email !== '') {
                    $emailOwnerId = $this->findWooCustomerIdByEmail($normalizedEmail);
                    if ($emailOwnerId === -1 || ($emailOwnerId > 0 && $emailOwnerId !== $wooId)) {
                        unset($payload['email']);
                        if (isset($payload['billing']) && is_array($payload['billing'])) unset($payload['billing']['email']);
                        if (isset($payload['billing_address']) && is_array($payload['billing_address'])) unset($payload['billing_address']['email']);
                        $this->log('customers.push', 'warning', 'Skipped email overwrite due to Woo email uniqueness conflict (woocommerce_id match)', [
                            'client_id' => $client->id,
                            'woocommerce_id' => $wooId,
                            'email' => $email,
                            'email_owner_id' => $emailOwnerId,
                        ]);
                        $hadIssue = true;
                        if ($emailOwnerId === -1) {
                            $this->setClientSyncIssue($client, 'ambiguous_email', 'Multiple WooCommerce customers match this email. Manual link required.', 'push');
                        } else {
                            $this->setClientSyncIssue($client, 'id_email_mismatch', 'Woo email belongs to a different Woo customer than the linked woocommerce_id. Manual review required.', 'push');
                        }
                    }
                } else {
                    unset($payload['email']);
                    if (isset($payload['billing']) && is_array($payload['billing'])) unset($payload['billing']['email']);
                    if (isset($payload['billing_address']) && is_array($payload['billing_address'])) unset($payload['billing_address']['email']);
                }

                $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                $wasUpdate = true;
                if ($res->status() === 404) {
                    // WooCommerce customer not found, clear the ID and try email matching
                    $client->woocommerce_id = null;
                    $client->save();
                    $wooId = null;
                    $hadIssue = true;
                    $this->setClientSyncIssue($client, 'woo_not_found', 'Linked WooCommerce customer was not found (404). Please re-link or sync again.', 'push');
                }
            }

            if ($wooId === null) {
                // If woocommerce_id IS null → Match by email (normalize: trim + lowercase)
                if ($email === '') {
                    $this->setClientSyncIssue($client, 'missing_email', 'Stocky customer has no email. Add an email or manually link to a Woo customer.', 'push');
                    return ['ok' => false, 'error' => 'Customer must have an email to sync (requires manual link)'];
                }

                $foundId = $this->findWooCustomerIdByEmail($normalizedEmail);
                
                if ($foundId === -1) {
                    // Multiple Woo customers share same email → ambiguous, require manual link
                    $this->setClientSyncIssue($client, 'ambiguous_email', 'Multiple WooCommerce customers match this email. Manual link required.', 'push');
                    return ['ok' => false, 'error' => 'Ambiguous email match: multiple WooCommerce customers found with this email. Please link manually.'];
                } elseif ($foundId > 0) {
                    // If a Woo customer with that email exists → link it by saving woocommerce_id locally
                    $client->woocommerce_id = $foundId;
                    $client->save();
                    $wooId = $foundId;
                    $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                    $wasUpdate = true;
                } else {
                    // If not found → CREATE → save returned woocommerce_id
                    $res = $this->client->postNoRetry('customers', $payload, 20, 5);
                    $wasUpdate = false;
                }
            }

            if (!$res->successful()) {
                $status = $res->status();
                $body = $res->body();
                
                // Check if error is due to duplicate email
                if ($status === 400 || $status === 422) {
                    $errorData = json_decode($body, true);
                    $errorMessage = is_array($errorData) ? ($errorData['message'] ?? $errorData['error'] ?? $body) : $body;
                    
                    if (stripos($errorMessage, 'email') !== false && (stripos($errorMessage, 'already') !== false || stripos($errorMessage, 'exists') !== false || stripos($errorMessage, 'duplicate') !== false)) {
                        // Email already exists, try to find and update
                        $foundId = $this->findWooCustomerIdByEmail($normalizedEmail);
                        if ($foundId === -1) {
                            return ['ok' => false, 'error' => 'Ambiguous email match: multiple WooCommerce customers found with this email. Please link manually.'];
                        } elseif ($foundId > 0) {
                            $client->woocommerce_id = $foundId;
                            $client->save();
                            $wooId = $foundId;
                            $res = $this->client->putNoRetry('customers/'.$wooId, $payload, 20, 5);
                            $wasUpdate = true;
                            
                            if ($res->successful()) {
                                $body = $res->json();
                                $data = is_array($body) ? ($body['customer'] ?? $body) : [];
                                $remoteId = is_array($data) ? (int) ($data['id'] ?? 0) : 0;
                                if ($remoteId > 0) {
                                    if ($client->woocommerce_id !== $remoteId) {
                                        $client->woocommerce_id = $remoteId;
                                        $client->save();
                                    }
                                    return ['ok' => true, 'created' => $wasUpdate ? 0 : 1, 'updated' => $wasUpdate ? 1 : 0];
                                }
                            }
                        }
                        // $foundId === 0 means no match found
                        return ['ok' => false, 'error' => 'Email already exists in WooCommerce but could not be updated'];
                    }
                }
                
                return ['ok' => false, 'error' => 'WooCommerce request failed', 'status' => $status, 'body' => $body];
            }

            $body = $res->json();
            $data = is_array($body) ? ($body['customer'] ?? $body) : [];
            $remoteId = is_array($data) ? (int) ($data['id'] ?? 0) : 0;

            if ($remoteId > 0) {
                if ($client->woocommerce_id !== $remoteId) {
                    $client->woocommerce_id = $remoteId;
                    $client->save();
                }
                if (!$hadIssue) {
                    $this->clearClientSyncIssue($client);
                }
                return ['ok' => true, 'created' => $wasUpdate ? 0 : 1, 'updated' => $wasUpdate ? 1 : 0];
            }

            $this->setClientSyncIssue($client, 'woo_request_failed', 'WooCommerce response missing customer id. Retry sync.', 'push');
            return ['ok' => false, 'error' => 'Missing id in WooCommerce response'];
        } catch (Throwable $e) {
            $this->setClientSyncIssue($client, 'woo_request_failed', 'Unexpected error during sync. Retry sync.', 'push');
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pull customers from WooCommerce → Stocky
     * Uses email as the unique identifier to match customers and prevent duplicates
     */
    public function pullCustomers(?callable $progress = null): array
    {
        $created = 0;
        $updated = 0;
        $errors = 0;
        $processed = 0;
        $skipped = 0;
        $linkedByEmail = 0;

        try {
            // Warm country/state index once (used to convert Woo codes -> Stocky names)
            $this->wooCountriesIndex();

            $page = 1;
            $perPage = 100;

            while (true) {
                if ($progress) {
                    $progress(['stage' => 'fetching', 'page' => $page, 'processed' => $processed]);
                }

                $res = $this->client->getNoRetry('customers', [
                    'page' => $page,
                    'per_page' => $perPage,
                    'orderby' => 'id',
                    'order' => 'asc',
                ], 20, 5);

                if (!$res->successful()) {
                    $this->log('customers.pull', 'error', 'Failed to fetch WooCommerce customers', [
                        'status' => $res->status(),
                        'body' => $res->body(),
                        'page' => $page,
                    ]);
                    break;
                }

                $body = $res->json();
                $customers = is_array($body) ? ($body['customers'] ?? $body) : [];

                if (!is_array($customers) || empty($customers)) {
                    break;
                }

                foreach ($customers as $wooCustomer) {
                    try {
                        $processed++;

                        $wooId = (int) ($wooCustomer['id'] ?? 0);
                        if ($wooId <= 0) {
                            $skipped++;
                            continue;
                        }

                        // Email is optional for woocommerce_id-based updates.
                        // If no local match exists by woocommerce_id, we require email to match/create.
                        $email = trim((string) ($wooCustomer['email'] ?? ''));
                        $normalizedEmail = $this->normalizeEmail($email);

                        // Extract customer data from WooCommerce
                        // firstname/lastname map directly; name (username) prefers Woo username
                        $firstName = trim((string) ($wooCustomer['first_name'] ?? ''));
                        $lastName = trim((string) ($wooCustomer['last_name'] ?? ''));
                        $username = trim((string) ($wooCustomer['username'] ?? ''));
                        $wooName = trim((string) ($wooCustomer['name'] ?? ''));
                        $name = $username !== '' ? $username : ($wooName !== '' ? $wooName : trim($firstName . ' ' . $lastName));
                        if ($name === '') {
                            $name = $email;
                        }

                        $billing = $wooCustomer['billing'] ?? $wooCustomer['billing_address'] ?? [];
                        $shipping = $wooCustomer['shipping'] ?? $wooCustomer['shipping_address'] ?? [];

                        // Use billing address as primary, fallback to shipping
                        $address1 = is_array($billing) ? (string) ($billing['address_1'] ?? '') : '';
                        $address2 = is_array($billing) ? (string) ($billing['address_2'] ?? '') : '';
                        $address = $this->joinAddressLines($address1, $address2);
                        $city = is_array($billing) ? ($billing['city'] ?? '') : '';
                        $stateRaw = is_array($billing) ? ($billing['state'] ?? '') : '';
                        $zip = is_array($billing) ? ($billing['postcode'] ?? '') : '';
                        $countryRaw = is_array($billing) ? ($billing['country'] ?? '') : '';
                        $phone = is_array($billing) ? ($billing['phone'] ?? '') : '';
                        $taxInfo = $this->extractWooCustomerTaxNumber($wooCustomer, $billing);
                        $taxNumber = (string) ($taxInfo['value'] ?? '');
                        $taxPresent = (bool) ($taxInfo['present'] ?? false);
                        $country = $this->resolveWooCountryName((string) $countryRaw);
                        $state = $this->resolveWooStateName((string) $stateRaw, (string) $countryRaw);

                        // If billing is empty, try shipping
                        if ($address === '' && is_array($shipping)) {
                            $s1 = (string) ($shipping['address_1'] ?? '');
                            $s2 = (string) ($shipping['address_2'] ?? '');
                            $address = $this->joinAddressLines($s1, $s2);
                            $city = $city === '' ? ($shipping['city'] ?? '') : $city;
                            $stateShipRaw = (string) ($shipping['state'] ?? '');
                            $zip = $zip === '' ? ($shipping['postcode'] ?? '') : $zip;
                            $countryShipRaw = (string) ($shipping['country'] ?? '');
                            // Only fill if missing
                            if (trim((string) $countryRaw) === '' && $countryShipRaw !== '') {
                                $countryRaw = $countryShipRaw;
                                $country = $this->resolveWooCountryName($countryShipRaw);
                            }
                            if (trim((string) $stateRaw) === '' && $stateShipRaw !== '') {
                                $stateRaw = $stateShipRaw;
                                $state = $this->resolveWooStateName($stateShipRaw, (string) $countryRaw);
                            }
                            $country = $country === '' ? $this->resolveWooCountryName($countryShipRaw) : $country;
                            if ($phone === '' && isset($shipping['phone'])) {
                                $phone = (string) ($shipping['phone'] ?? '');
                            }
                        }

                        // Find existing customer by email (normalize: trim + lowercase)
                        // Enforce email uniqueness: unique('clients', 'email')->whereNull('deleted_at')
                        // First check if a Stocky customer already has this woocommerce_id
                        $client = PosClient::where('woocommerce_id', $wooId)
                            ->whereNull('deleted_at')
                            ->first();
                        
                        if (!$client) {
                            // If email is empty → don't auto-match by email; require manual link
                            if ($email === '') {
                                $skipped++;
                                $this->log('customers.pull', 'info', 'Skipped WooCommerce customer without email (requires manual link)', [
                                    'woocommerce_id' => $wooCustomer['id'] ?? null,
                                ]);
                                continue;
                            }

                            // If woocommerce_id not found, match by normalized email
                            $client = PosClient::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                                ->whereNull('deleted_at')
                                ->first();
                        }

                        $wasUpdate = false;
                        $hadIssue = false;
                        if ($client) {
                            if ($client->woocommerce_id === $wooId) {
                                // If woocommerce_id exists → USE AS PRIMARY KEY → UPDATE
                                $client->name = $name;
                                $client->firstname = $firstName !== '' ? $firstName : null;
                                $client->lastname = $lastName !== '' ? $lastName : null;
                                $client->adresse = $address;
                                $client->city = $city;
                                $client->state = (string) $state;
                                $client->zip = (string) $zip;
                                $client->country = $country;
                                $client->phone = $phone;
                                if ($taxPresent) {
                                    $client->tax_number = $taxNumber !== '' ? $taxNumber : null;
                                }
                                // Email update rules:
                                // - If Woo email is empty: do NOT overwrite Stocky email
                                // - If Woo email is non-empty: only overwrite if unique in clients (exclude soft-deleted, exclude this client)
                                if ($normalizedEmail !== '') {
                                    $emailConflict = PosClient::whereNull('deleted_at')
                                        ->where('id', '!=', $client->id)
                                        ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                                        ->exists();

                                    if (!$emailConflict) {
                                        $client->email = $email;
                                    } else {
                                        $this->log('customers.pull', 'warning', 'Skipped email overwrite due to uniqueness conflict (woocommerce_id match)', [
                                            'client_id' => $client->id,
                                            'woocommerce_id' => $wooId,
                                            'email' => $email,
                                        ]);
                                        $hadIssue = true;
                                        $this->setClientSyncIssue($client, 'email_conflict', 'Woo email conflicts with an existing Stocky client email. Manual review required.', 'pull');
                                    }
                                } else {
                                    $hadIssue = true;
                                    $this->setClientSyncIssue($client, 'missing_email', 'WooCommerce customer has no email. Email was not overwritten; other fields updated.', 'pull');
                                }
                            } else {
                                // Matched by email, link by saving woocommerce_id
                                $client->name = $name;
                                $client->firstname = $firstName !== '' ? $firstName : null;
                                $client->lastname = $lastName !== '' ? $lastName : null;
                                $client->adresse = $address;
                                $client->city = $city;
                                $client->state = (string) $state;
                                $client->zip = (string) $zip;
                                $client->country = $country;
                                $client->phone = $phone;
                                if ($taxPresent) {
                                    $client->tax_number = $taxNumber !== '' ? $taxNumber : null;
                                }
                                $client->woocommerce_id = $wooId;
                                $linkedByEmail++;
                            }
                            $client->save();
                            $updated++;
                            $wasUpdate = true;
                            if (!$hadIssue) {
                                $this->clearClientSyncIssue($client);
                            }
                        } else {
                            // Validate email uniqueness before creating
                            $validator = Validator::make(
                                ['email' => $email],
                                [
                                    'email' => [
                                        'required',
                                        'email',
                                        Rule::unique('clients', 'email')->whereNull('deleted_at'),
                                    ],
                                ]
                            );

                            if ($validator->fails()) {
                                $errors++;
                                $skipped++;
                                $this->log('customers.pull', 'warning', 'Skipped customer due to email uniqueness violation', [
                                    'woocommerce_id' => $wooId,
                                    'email' => $email,
                                    'error' => $validator->errors()->first('email'),
                                ]);
                                $processed++;
                                continue;
                            }

                            // Create new customer
                            // Generate a unique code for new customers
                            $maxCode = PosClient::max('code') ?? 0;
                            $newCode = $maxCode + 1;

                            try {
                                $client = PosClient::create([
                                    'name' => $name,
                                    'firstname' => $firstName !== '' ? $firstName : null,
                                    'lastname' => $lastName !== '' ? $lastName : null,
                                    'code' => $newCode,
                                    'email' => $email,
                                    'phone' => $phone,
                                    'adresse' => $address,
                                    'city' => $city,
                                    'state' => (string) $state,
                                    'zip' => (string) $zip,
                                    'country' => $country,
                                    'tax_number' => $taxPresent ? ($taxNumber !== '' ? $taxNumber : null) : null,
                                    'woocommerce_id' => $wooId,
                                ]);
                                $created++;
                                $this->clearClientSyncIssue($client);
                            } catch (\Illuminate\Database\QueryException $e) {
                                // Handle database constraint violations
                                if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                                    $errors++;
                                    $skipped++;
                                    $this->log('customers.pull', 'warning', 'Skipped customer due to database email uniqueness constraint', [
                                        'woocommerce_id' => $wooId,
                                        'email' => $email,
                                        'error' => $e->getMessage(),
                                    ]);
                                    $processed++;
                                    continue;
                                }
                                throw $e;
                            }
                        }

                        $this->log('customers.pull', 'info', ($wasUpdate ? 'Updated' : 'Created') . ' customer from WooCommerce', [
                            'client_id' => $client->id,
                            'woocommerce_id' => $wooId,
                            'email' => $email,
                        ]);

                    } catch (Throwable $e) {
                        $errors++;
                        $this->log('customers.pull', 'error', $e->getMessage(), [
                            'woocommerce_id' => $wooCustomer['id'] ?? null,
                            'email' => $email ?? null,
                        ]);
                    }
                }

                // If we got fewer than perPage, we're done
                if (count($customers) < $perPage) {
                    break;
                }

                $page++;
            }

        } catch (Throwable $e) {
            $this->log('customers.pull', 'error', 'Fatal error during customers pull: ' . $e->getMessage(), [
                'processed' => $processed,
            ]);
        }

        if ($progress) {
            $progress(['stage' => 'completed', 'processed' => $processed, 'created' => $created, 'updated' => $updated, 'errors' => $errors, 'skipped' => $skipped, 'linked_by_email' => $linkedByEmail]);
        }

        $this->log('customers.pull', 'info', 'Customers pull completed', [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'skipped' => $skipped,
            'linked_by_email' => $linkedByEmail,
        ]);

        return [
            'created' => $created,
            'updated' => $updated,
            'errors' => $errors,
            'skipped' => $skipped,
            'linked_by_email' => $linkedByEmail,
        ];
    }

    /**
     * Pull a single WooCommerce customer to Stocky
     */
    public function pullSingleCustomer(int $wooCustomerId): array
    {
        try {
            // Warm country/state index once (used to convert Woo codes -> Stocky names)
            $this->wooCountriesIndex();

            $res = $this->client->getNoRetry('customers/'.$wooCustomerId, [], 20, 5);

            if (!$res->successful()) {
                return ['ok' => false, 'error' => 'Failed to fetch WooCommerce customer', 'status' => $res->status()];
            }

            $wooCustomer = $res->json();
            if (!is_array($wooCustomer)) {
                return ['ok' => false, 'error' => 'Invalid response from WooCommerce'];
            }

            $email = trim((string) ($wooCustomer['email'] ?? ''));
            $normalizedEmail = $this->normalizeEmail($email);

            $wooId = (int) ($wooCustomer['id'] ?? 0);
            if ($wooId <= 0) {
                return ['ok' => false, 'error' => 'Invalid WooCommerce customer ID'];
            }

            // firstname/lastname map directly; name (username) prefers Woo username
            $firstName = trim((string) ($wooCustomer['first_name'] ?? ''));
            $lastName = trim((string) ($wooCustomer['last_name'] ?? ''));
            $username = trim((string) ($wooCustomer['username'] ?? ''));
            $wooName = trim((string) ($wooCustomer['name'] ?? ''));
            $name = $username !== '' ? $username : ($wooName !== '' ? $wooName : trim($firstName . ' ' . $lastName));
            if ($name === '') {
                $name = $email;
            }

            $billing = $wooCustomer['billing'] ?? $wooCustomer['billing_address'] ?? [];
            $shipping = $wooCustomer['shipping'] ?? $wooCustomer['shipping_address'] ?? [];

            $address1 = is_array($billing) ? (string) ($billing['address_1'] ?? '') : '';
            $address2 = is_array($billing) ? (string) ($billing['address_2'] ?? '') : '';
            $address = $this->joinAddressLines($address1, $address2);
            $city = is_array($billing) ? ($billing['city'] ?? '') : '';
            $stateRaw = is_array($billing) ? ($billing['state'] ?? '') : '';
            $zip = is_array($billing) ? ($billing['postcode'] ?? '') : '';
            $countryRaw = is_array($billing) ? ($billing['country'] ?? '') : '';
            $country = $this->resolveWooCountryName((string) $countryRaw);
            $state = $this->resolveWooStateName((string) $stateRaw, (string) $countryRaw);
            $phone = is_array($billing) ? ($billing['phone'] ?? '') : '';
            $taxInfo = $this->extractWooCustomerTaxNumber($wooCustomer, $billing);
            $taxNumber = (string) ($taxInfo['value'] ?? '');
            $taxPresent = (bool) ($taxInfo['present'] ?? false);

            if ($address === '' && is_array($shipping)) {
                $s1 = (string) ($shipping['address_1'] ?? '');
                $s2 = (string) ($shipping['address_2'] ?? '');
                $address = $this->joinAddressLines($s1, $s2);
                $city = $city === '' ? ($shipping['city'] ?? '') : $city;
                $stateShipRaw = (string) ($shipping['state'] ?? '');
                $zip = $zip === '' ? ($shipping['postcode'] ?? '') : $zip;
                $countryShipRaw = (string) ($shipping['country'] ?? '');
                if (trim((string) $countryRaw) === '' && $countryShipRaw !== '') {
                    $countryRaw = $countryShipRaw;
                    $country = $this->resolveWooCountryName($countryShipRaw);
                }
                if (trim((string) $stateRaw) === '' && $stateShipRaw !== '') {
                    $stateRaw = $stateShipRaw;
                    $state = $this->resolveWooStateName($stateShipRaw, (string) $countryRaw);
                }
                if ($phone === '' && isset($shipping['phone'])) {
                    $phone = (string) ($shipping['phone'] ?? '');
                }
            }

            // First check if a Stocky customer already has this woocommerce_id (primary key)
            $client = PosClient::where('woocommerce_id', $wooId)
                ->whereNull('deleted_at')
                ->first();
            
            if ($client) {
                // If woocommerce_id exists → USE AS PRIMARY KEY → UPDATE
                $hadIssue = false;
                $client->name = $name;
                $client->firstname = $firstName !== '' ? $firstName : null;
                $client->lastname = $lastName !== '' ? $lastName : null;
                $client->adresse = $address;
                $client->city = $city;
                $client->state = (string) $state;
                $client->zip = (string) $zip;
                $client->country = $country;
                $client->phone = $phone;
                if ($taxPresent) {
                    $client->tax_number = $taxNumber !== '' ? $taxNumber : null;
                }
                // Email update rules:
                // - If Woo email is empty: do NOT overwrite Stocky email
                // - If Woo email is non-empty: only overwrite if unique in clients (exclude soft-deleted, exclude this client)
                if ($normalizedEmail !== '') {
                    $emailConflict = PosClient::whereNull('deleted_at')
                        ->where('id', '!=', $client->id)
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                        ->exists();

                    if (!$emailConflict) {
                        $client->email = $email;
                    } else {
                        $this->log('customers.pull', 'warning', 'Skipped email overwrite due to uniqueness conflict (woocommerce_id match)', [
                            'client_id' => $client->id,
                            'woocommerce_id' => $wooId,
                            'email' => $email,
                        ]);
                        $hadIssue = true;
                        $this->setClientSyncIssue($client, 'email_conflict', 'Woo email conflicts with an existing Stocky client email. Manual review required.', 'pull');
                    }
                } else {
                    $hadIssue = true;
                    $this->setClientSyncIssue($client, 'missing_email', 'WooCommerce customer has no email. Email was not overwritten; other fields updated.', 'pull');
                }
                $client->save();
                if (!$hadIssue) {
                    $this->clearClientSyncIssue($client);
                }
                return ['ok' => true, 'created' => 0, 'updated' => 1];
            }
            
            // If email is empty and we didn't match by woocommerce_id → don't auto-match; require manual link
            if ($email === '') {
                return ['ok' => false, 'error' => 'WooCommerce customer has no email (requires manual link)'];
            }

            // If woocommerce_id not found, match by normalized email (trim + lowercase)
            // Enforce email uniqueness: unique('clients', 'email')->whereNull('deleted_at')
            $client = PosClient::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                ->whereNull('deleted_at')
                ->first();

            if ($client) {
                // If a Stocky customer with that email exists → link it by saving woocommerce_id
                $client->name = $name;
                $client->firstname = $firstName !== '' ? $firstName : null;
                $client->lastname = $lastName !== '' ? $lastName : null;
                $client->adresse = $address;
                $client->city = $city;
                $client->state = (string) $state;
                $client->zip = (string) $zip;
                $client->country = $country;
                $client->phone = $phone;
                if ($taxPresent) {
                    $client->tax_number = $taxNumber !== '' ? $taxNumber : null;
                }
                $client->woocommerce_id = $wooId;
                $client->save();
                return ['ok' => true, 'created' => 0, 'updated' => 1];
            } else {
                // If not found → CREATE → store that Woo ID in the new row
                // Validate email uniqueness before creating
                $validator = Validator::make(
                    ['email' => $email],
                    [
                        'email' => [
                            'required',
                            'email',
                            Rule::unique('clients', 'email')->whereNull('deleted_at'),
                        ],
                    ]
                );

                if ($validator->fails()) {
                    return ['ok' => false, 'error' => 'Email already exists: ' . $validator->errors()->first('email')];
                }

                $maxCode = PosClient::max('code') ?? 0;
                $newCode = $maxCode + 1;

                try {
                    PosClient::create([
                        'name' => $name,
                        'firstname' => $firstName !== '' ? $firstName : null,
                        'lastname' => $lastName !== '' ? $lastName : null,
                        'code' => $newCode,
                        'email' => $email,
                        'phone' => $phone,
                        'adresse' => $address,
                        'city' => $city,
                        'state' => (string) $state,
                        'zip' => (string) $zip,
                        'country' => $country,
                        'tax_number' => $taxPresent ? ($taxNumber !== '' ? $taxNumber : null) : null,
                        'woocommerce_id' => $wooId,
                    ]);
                    return ['ok' => true, 'created' => 1, 'updated' => 0];
                } catch (\Illuminate\Database\QueryException $e) {
                    // Handle database constraint violations
                    if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint')) {
                        return ['ok' => false, 'error' => 'Email already exists in database'];
                    }
                    throw $e;
                }
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Extract tax/VAT number from Woo customer payload (billing + meta_data).
     * Stores/plugins vary widely, so we try common keys.
     */
    private function extractWooCustomerTaxNumber(array $wooCustomer, $billing = null): array
    {
        $present = false;

        // 1) Billing-level fields (rare, plugin-dependent)
        if (is_array($billing)) {
            foreach (['tax_number', 'vat_number', 'vat', 'company_vat', 'billing_vat', '_billing_vat'] as $k) {
                if (array_key_exists($k, $billing)) {
                    $present = true;
                }
                $v = trim((string) ($billing[$k] ?? ''));
                if ($v !== '') {
                    return ['present' => true, 'value' => $v];
                }
            }
        }

        // 2) Meta data array: [{id,key,value}, ...]
        $meta = $wooCustomer['meta_data'] ?? null;
        if (is_array($meta)) {
            $keys = [
                'tax_number',
                'vat_number',
                'vat',
                '_vat_number',
                '_billing_vat',
                'billing_vat',
                'eu_vat_number',
                'wcpdf_billing_vat_number',
            ];
            $wanted = array_fill_keys($keys, true);

            foreach ($meta as $m) {
                if (!is_array($m)) continue;
                $key = trim((string) ($m['key'] ?? ''));
                if ($key === '') continue;
                $keyLower = mb_strtolower($key);
                if (!isset($wanted[$keyLower])) continue;
                $present = true;
                $val = trim((string) ($m['value'] ?? ''));
                if ($val !== '') {
                    return ['present' => true, 'value' => $val];
                }
            }
        }

        return ['present' => $present, 'value' => ''];
    }

    /**
     * Search WooCommerce customers by email with optimized early-exit pagination.
     * Returns:
     *   - WooCommerce customer ID (int > 0) if exactly one match found
     *   - -1 if multiple customers found (ambiguous case)
     *   - 0 if no match found
     * Uses normalized email (trim + lowercase) for matching.
     * Stops immediately once ambiguity is detected to avoid heavy queries.
     */
    private function findWooCustomerIdByEmail(string $email): int
    {
        try {
            $normalizedEmail = $this->normalizeEmail($email);
            if ($normalizedEmail === '') {
                return 0;
            }

            $page = 1;
            $perPage = 100;
            $matches = [];
            $totalPages = null;

            while (true) {
                // Request customers by normalized email (trim + lowercase)
                $findRes = $this->client->getNoRetry('customers', [
                    'search' => $email, // WooCommerce search will match email
                    'per_page' => $perPage,
                    'page' => $page,
                ], 20, 5);

                if (! $findRes->successful()) {
                    // If first page fails, return 0 (no match)
                    // If later page fails, return what we have so far
                    break;
                }

                $list = $findRes->json();
                if (! is_array($list)) {
                    break;
                }

                $items = $list['customers'] ?? $list;
                if (! is_array($items) || empty($items)) {
                    // No more items, stop pagination
                    break;
                }

                // Get total pages info if available (first page only)
                if ($page === 1) {
                    $totalPages = (int) ($list['total_pages'] ?? 1);
                }

                // Check each customer in this page
                foreach ($items as $remote) {
                    $remoteEmail = $this->normalizeEmail((string) ($remote['email'] ?? ''));
                    if ($remoteEmail === $normalizedEmail && ! empty($remote['id'])) {
                        $matches[] = (int) $remote['id'];
                        
                        // Early exit: if more than one match found, return -1 immediately (ambiguous)
                        if (count($matches) > 1) {
                            return -1;
                        }
                    }
                }

                // Early exit: if we already found one match and this is the last page, return it
                if (count($matches) === 1) {
                    // Check if there are more pages that might contain additional matches
                    // If total_pages is known and we're on the last page, we're safe
                    if ($totalPages !== null && $page >= $totalPages) {
                        return $matches[0];
                    }
                    // If we don't know total pages, continue to next page to check for ambiguity
                    // But if current page has fewer items than per_page, we're on the last page
                    if (count($items) < $perPage) {
                        return $matches[0];
                    }
                }

                // If no matches found yet and we're on the last page, exit
                if (count($matches) === 0) {
                    if ($totalPages !== null && $page >= $totalPages) {
                        break;
                    }
                    if (count($items) < $perPage) {
                        break;
                    }
                }

                $page++;

                // Safety limit: don't paginate forever
                if ($page > 100) {
                    break;
                }
            }

            // Return results based on match count
            if (count($matches) > 1) {
                return -1; // Ambiguous
            } elseif (count($matches) === 1) {
                return $matches[0]; // Single match
            } else {
                return 0; // No match
            }
        } catch (\Throwable $e) {
            $this->log('customers.find_by_email', 'error', 'Error finding WooCommerce customer by email: ' . $e->getMessage(), [
                'email' => $email,
            ]);
        }

        return 0;
    }

    /**
     * Search WooCommerce customers by phone (optional fallback).
     * Compares normalized digits-only to handle format differences.
     * Returns Woo customer ID or null.
     */
    private function findWooCustomerIdByPhone(string $phone): ?int
    {
        $phoneNorm = $this->normalizePhoneForMatching($phone);
        if ($phoneNorm === '') {
            return null;
        }

        try {
            $findRes = $this->client->getNoRetry('customers', [
                'search' => $phone,
                'per_page' => 50,
            ], 20, 5);

            if (! $findRes->successful()) {
                return null;
            }

            $list = $findRes->json();
            if (! is_array($list)) {
                return null;
            }

            $items = $list['customers'] ?? $list;
            if (! is_array($items)) {
                return null;
            }

            foreach ($items as $remote) {
                if (empty($remote['id'])) {
                    continue;
                }
                $billing = $remote['billing_address'] ?? $remote['billing'] ?? [];
                $remotePhone = trim((string) (is_array($billing) ? ($billing['phone'] ?? '') : ''));
                if ($remotePhone === '') {
                    continue;
                }
                if ($this->normalizePhoneForMatching($remotePhone) === $phoneNorm) {
                    return (int) $remote['id'];
                }
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    /**
     * Normalize phone for matching: digits only (ignore spaces, dashes, +, etc.).
     */
    private function normalizePhoneForMatching(string $phone): string
    {
        $s = preg_replace('/\D/', '', $phone);

        return $s === '' ? '' : $s;
    }
}
