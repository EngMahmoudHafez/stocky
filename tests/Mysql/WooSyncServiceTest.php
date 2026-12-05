<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Services\WooCommerce\Client;
use App\Services\WooCommerce\SyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * WooCommerce SyncService against a scripted in-memory client (no network):
 * each public sync entry point keeps its result shape, the API calls it makes
 * and the local rows it writes. Guards splitting SyncService into smaller
 * classes behind the same public API.
 */
class WooSyncServiceTest extends FinanceTestCase
{
    private array $b;

    private array $item;

    private object $client;

    private SyncService $sync;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->b = $this->retailBasics();
        $this->item = $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 7);
        $this->client = $this->fakeClient([
            '#^GET system_status$#' => [200, ['environment' => ['version' => '9']]],
            '#^GET products/categories$#' => fn ($q) => [200, ($q['page'] ?? 1) == 1 ? [['id' => 41, 'name' => 'أحذية'], ['id' => 42, 'name' => 'تيشيرتات']] : []],
            '#^GET products/brands$#' => fn ($q) => [200, ($q['page'] ?? 1) == 1 ? [['id' => 61, 'name' => 'بوما']] : []],
            '#^GET customers/77$#' => [200, ['id' => 77, 'email' => 'w77@example.test', 'first_name' => 'أحمد', 'last_name' => 'علي', 'billing' => ['phone' => '01000000077', 'address_1' => 'ش 1', 'city' => 'القاهرة', 'country' => 'EG']]],
            '#^GET customers$#' => fn ($q) => [200, ($q['page'] ?? 1) == 1 && ! isset($q['email']) ? [['id' => 78, 'email' => 'w78@example.test', 'first_name' => 'منى', 'last_name' => '', 'billing' => ['phone' => '01000000078']]] : []],
        ]);
        $this->sync = new SyncService($this->client);
    }

    /** A Client whose requests are answered from regex => [status, body] routes; unmatched GETs return [], writes echo an id. */
    private function fakeClient(array $routes): Client
    {
        return new class($routes) extends Client
        {
            public array $calls = [];

            private int $next = 500;

            public function __construct(private array $routes)
            {
                parent::__construct('https://woo.invalid', 'k', 's');
            }

            private function answer(string $method, string $endpoint, array $data)
            {
                $this->calls[] = $method.' '.$endpoint;
                foreach ($this->routes as $pattern => $resp) {
                    if (preg_match($pattern, $method.' '.$endpoint)) {
                        [$status, $body] = is_callable($resp) ? $resp($data) : $resp;

                        return $this->response($status, $body);
                    }
                }

                return $method === 'GET' ? $this->response(200, []) : $this->response(201, ['id' => $this->next++] + $data);
            }

            private function response(int $status, $body): object
            {
                return new class($status, $body)
                {
                    public function __construct(private int $status, private $body) {}

                    public function successful(): bool
                    {
                        return $this->status >= 200 && $this->status < 300;
                    }

                    public function failed(): bool
                    {
                        return ! $this->successful();
                    }

                    public function status(): int
                    {
                        return $this->status;
                    }

                    public function body(): string
                    {
                        return json_encode($this->body);
                    }

                    public function json()
                    {
                        return $this->body;
                    }

                    public function header(string $name): ?string
                    {
                        return match (strtolower($name)) {
                            'x-wp-totalpages' => '1',
                            'x-wp-total' => (string) (is_array($this->body) ? count($this->body) : 0),
                            default => null,
                        };
                    }

                    public function headers(): array
                    {
                        return [];
                    }

                    public function error(): ?string
                    {
                        return null;
                    }

                    public function errno(): int
                    {
                        return 0;
                    }

                    public function durationMs(): int
                    {
                        return 1;
                    }
                };
            }

            public function get(string $endpoint, array $query = [])
            {
                return $this->answer('GET', $endpoint, $query);
            }

            public function post(string $endpoint, array $data = [])
            {
                return $this->answer('POST', $endpoint, $data);
            }

            public function put(string $endpoint, array $data = [])
            {
                return $this->answer('PUT', $endpoint, $data);
            }

            public function delete(string $endpoint, array $query = [])
            {
                return $this->answer('DELETE', $endpoint, $query);
            }

            public function getNoRetry(string $endpoint, array $query = [], int $timeoutSeconds = 20, int $connectTimeoutSeconds = 5)
            {
                return $this->answer('GET', $endpoint, $query);
            }

            public function postNoRetry(string $endpoint, array $data = [], int $timeoutSeconds = 20, int $connectTimeoutSeconds = 5)
            {
                return $this->answer('POST', $endpoint, $data);
            }

            public function putNoRetry(string $endpoint, array $data = [], int $timeoutSeconds = 20, int $connectTimeoutSeconds = 5)
            {
                return $this->answer('PUT', $endpoint, $data);
            }

            public function deleteNoRetry(string $endpoint, array $query = [], int $timeoutSeconds = 20, int $connectTimeoutSeconds = 5)
            {
                return $this->answer('DELETE', $endpoint, $query);
            }
        };
    }

    private function calls(callable $run): array
    {
        $this->client->calls = [];
        $result = $run();

        return [$result, $this->client->calls];
    }

    public function test_connection_check(): void
    {
        [$result, $calls] = $this->calls(fn () => $this->sync->testConnection());

        $this->assertSame(['ok' => true, 'data' => ['environment' => ['version' => '9']]], $result);
        $this->assertSame(['GET system_status'], $calls);
    }

    public function test_categories_and_brands(): void
    {
        $this->assertSame([['synced' => 2, 'errors' => 0], ['GET products/categories']], $this->calls(fn () => $this->sync->pullCategories()));
        $this->assertSame(41, (int) DB::table('categories')->where('name', 'أحذية')->value('woocommerce_id'));
        $this->assertSame([['created' => 0, 'updated' => 0, 'errors' => 0], []], $this->calls(fn () => $this->sync->pushCategories(true)));

        $this->assertSame([['synced' => 1, 'errors' => 0], ['GET products/brands']], $this->calls(fn () => $this->sync->pullBrands()));
        DB::table('brands')->insert(['name' => 'ماركة محلية']);
        $this->assertSame([['created' => 1, 'updated' => 0, 'errors' => 0], ['GET products/brands', 'POST products/brands']], $this->calls(fn () => $this->sync->pushBrands(true)));
    }

    public function test_customers(): void
    {
        $this->assertSame(
            [['created' => 1, 'updated' => 0, 'errors' => 0, 'skipped' => 0, 'linked_by_email' => 0], ['GET data/countries', 'GET customers']],
            $this->calls(fn () => $this->sync->pullCustomers())
        );
        $this->assertSame([['ok' => true, 'created' => 1, 'updated' => 0], ['GET customers/77']], $this->calls(fn () => $this->sync->pullSingleCustomer(77)));
        $this->assertSame('أحمد علي', DB::table('clients')->where('email', 'w77@example.test')->value('name'));

        $this->assertSame([['ok' => true, 'created' => 1, 'updated' => 0], ['GET customers', 'POST customers']], $this->calls(fn () => $this->sync->pushSingleCustomer($this->b['client'])));
        $this->assertSame(
            [['created' => 0, 'updated' => 0, 'errors' => 0, 'skipped' => 0, 'linked_by_email' => 0, 'linked_by_phone' => 0], []],
            $this->calls(fn () => $this->sync->pushCustomers(true))
        );
    }

    public function test_stock_orders_and_products_entry_points(): void
    {
        $this->assertSame([['updated' => 0, 'errors' => 0], []], $this->calls(fn () => $this->sync->syncStock()));
        $this->assertSame([['imported' => 0, 'errors' => 0], ['GET orders']], $this->calls(fn () => $this->sync->syncOrders()));
        $this->assertSame(
            [['ok' => true, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'processed' => 0], ['GET orders']],
            $this->calls(fn () => $this->sync->pullOrders((int) DB::table('users')->value('id') ?: 1, $this->b['warehouse']))
        );
        $this->assertSame(
            [['created' => 0, 'updated' => 0, 'errors' => 0, 'processed' => 0, 'skipped' => 0, 'remote_total' => 0, 'cursor_page' => 1, 'cursor_index' => 0, 'done' => true], ['GET products']],
            $this->calls(fn () => $this->sync->pullProducts())
        );
        $this->assertSame(
            [['ok' => true, 'fixed' => 0, 'skipped' => 0, 'errors' => 0, 'processed' => 0, 'skipped_breakdown' => ['missing_woocommerce_id' => 0, 'missing_category_mapping' => 0, 'no_uncategorized' => 0], 'samples' => []], ['GET products/categories']],
            $this->calls(fn () => $this->sync->fixWooUncategorizedProducts())
        );
    }

    public function test_push_products_walks_create_and_verify(): void
    {
        // The scripted client never returns the created product on lookup, so
        // verification fails and the product counts as an error.
        [$result, $calls] = $this->calls(fn () => $this->sync->pushProducts());

        $this->assertSame(['created' => 0, 'updated' => 0, 'errors' => 1], $result);
        $this->assertSame(['GET products', 'GET products', 'GET products', 'POST products', 'GET products/500', 'GET products', 'GET products', 'GET products/500'], array_slice($calls, 0, 8));
    }

    public function test_stock_push_for_a_linked_variant_product(): void
    {
        DB::table('products')->where('id', $this->item['product'])->update(['woocommerce_id' => 900]);

        [$result, $calls] = $this->calls(fn () => $this->sync->syncStock());

        $this->assertSame(['updated' => 1, 'errors' => 0], $result);
        $this->assertSame(['GET products/900/variations', 'POST products/900/variations', 'PUT products/900'], $calls);
    }
}
