<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Tests\Unit;

use Bluehost\StripePaymentsAPI\Brands\BrandRegistry;
use Bluehost\StripePaymentsAPI\Client\StripeClient;
use Bluehost\StripePaymentsAPI\Config;
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;
use Bluehost\StripePaymentsAPI\Models\Customer;
use Bluehost\StripePaymentsAPI\Store\InMemoryStore;
use Bluehost\StripePaymentsAPI\Store\StoreInterface;
use Bluehost\StripePaymentsAPI\Tests\TestCaseBase;

/**
 * The opt-in brand check: Config flag, store requirements, lookup on the
 * client's own transport, response validation, caching and expiry.
 */
final class BrandRegistryTest extends TestCaseBase
{
    private int $brandsStatus = 200;
    private string $brandsBody = '';
    /** @var \Exception|null Thrown by the fake transport for `GET brands` when set. */
    private ?\Exception $brandsError = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brandsStatus = 200;
        $this->brandsBody = (string) json_encode([
            'bluehost' => ['name' => 'Bluehost'],
            'hostgator' => ['name' => 'HostGator'],
        ]);
        $this->brandsError = null;
    }

    // --- Helpers -------------------------------------------------------------

    /**
     * Store with a controllable clock, standing in for a persistent store
     * (e.g. WordPress transients) so TTL expiry can be simulated.
     */
    private function makeStore(): StoreInterface
    {
        return new class implements StoreInterface {
            public int $now = 1_000_000;
            /** @var array<string, int> */
            public array $ttls = [];
            /** @var array<string, mixed> */
            private array $values = [];
            /** @var array<string, int> */
            private array $expiresAt = [];

            public function get(string $key)
            {
                if (! array_key_exists($key, $this->values)) {
                    return null;
                }
                if (isset($this->expiresAt[$key]) && $this->now > $this->expiresAt[$key]) {
                    $this->delete($key);
                    return null;
                }
                return $this->values[$key];
            }

            public function set(string $key, $value, int $ttl = 0): void
            {
                $this->ttls[$key] = $ttl;
                $this->values[$key] = $value;
                if ($ttl > 0) {
                    $this->expiresAt[$key] = $this->now + $ttl;
                } else {
                    unset($this->expiresAt[$key]);
                }
            }

            public function delete(string $key): void
            {
                unset($this->values[$key], $this->expiresAt[$key]);
            }
        };
    }

    private static function config(
        string $brand = 'bluehost',
        bool $checkBrand = true,
        string $baseUri = 'https://payments.example.com/api',
        int $timeout = 30
    ): Config {
        return new Config(
            baseUri: $baseUri,
            environment: Config::ENVIRONMENT_TEST,
            brand: $brand,
            authToken: 'test-token',
            timeout: $timeout,
            checkBrand: $checkBrand
        );
    }

    /**
     * One fake transport for everything: `GET brands` answers from the
     * test's brands fields, any other path with `{"ok": true}`.
     */
    private function makeBrandClient(?StoreInterface $store = null, ?Config $config = null): StripeClient
    {
        return new StripeClient(
            $config ?? self::config(),
            $this->makeTransport(function (string $method, string $path) {
                if ($path === 'brands') {
                    if ($this->brandsError !== null) {
                        throw $this->brandsError;
                    }
                    return ['status' => $this->brandsStatus, 'headers' => [], 'body' => $this->brandsBody];
                }
                return ['status' => 200, 'headers' => [], 'body' => '{"ok":true}'];
            }),
            $store ?? $this->makeStore()
        );
    }

    /**
     * TTLs of the brands entries only (the same store also holds request signatures).
     *
     * @return int[]
     */
    private static function brandsTtls(StoreInterface $store): array
    {
        return array_values(array_filter(
            $store->ttls,
            static fn (string $key) => strpos($key, 'brands.supported.') === 0,
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * @return array<int, array{method: string, path: string, options: array<string, mixed>}>
     */
    private function brandRequests(): array
    {
        return array_values(array_filter($this->requests, static fn (array $r) => $r['path'] === 'brands'));
    }

    /**
     * @return array<int, array{method: string, path: string, options: array<string, mixed>}>
     */
    private function apiRequests(): array
    {
        return array_values(array_filter($this->requests, static fn (array $r) => $r['path'] !== 'brands'));
    }

    // --- Opt-in contract -----------------------------------------------------

    public function testBrandCheckIsOffByDefault(): void
    {
        $client = $this->makeClient();

        Customer::create(['email' => 'jane@example.com']);

        $this->assertFalse($client->getConfig()->shouldCheckBrand());
        $this->assertNull($client->getBrandRegistry());
        $this->assertSame([], $this->brandRequests());
        $this->assertCount(1, $this->requests);
    }

    public function testBrandCheckWithoutAStoreIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StripeClient(self::config(), $this->makeTransport());
    }

    public function testBrandCheckWithAnInMemoryStoreIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StripeClient(self::config(), $this->makeTransport(), new InMemoryStore());
    }

    public function testInMemoryStoreIsStillAcceptedWhenTheCheckIsOff(): void
    {
        $client = new StripeClient(self::config(checkBrand: false), $this->makeTransport(), new InMemoryStore());

        $this->assertNull($client->getBrandRegistry());
    }

    public function testWithAuthTokenKeepsTheBrandCheck(): void
    {
        $client = $this->makeBrandClient();

        $this->assertTrue($client->getConfig()->withAuthToken('x')->shouldCheckBrand());
        $this->assertInstanceOf(BrandRegistry::class, $client->withAuthToken('other-token')->getBrandRegistry());
    }

    // --- Lookup --------------------------------------------------------------

    public function testLookupUsesTheClientTransportAndBaseUriWithoutAuth(): void
    {
        $this->makeBrandClient();

        Customer::create(['email' => 'jane@example.com']);

        // Same transport (so same base URI) as the API call, brands first.
        $this->assertSame(['brands', 'test/bluehost/customer'], array_column($this->requests, 'path'));
        $lookup = $this->brandRequests()[0];
        $this->assertSame('GET', $lookup['method']);
        $this->assertArrayNotHasKey('Authorization', $lookup['options']['headers']);
    }

    public function testUnsupportedBrandThrowsBeforeAnyApiCall(): void
    {
        $client = $this->makeBrandClient(null, self::config('acme'));

        try {
            Customer::create(['email' => 'jane@example.com']);
            $this->fail('Expected BrandNotSupportedException.');
        } catch (BrandNotSupportedException $e) {
            $this->assertSame('acme', $e->getBrand());
            $this->assertSame(['bluehost', 'hostgator'], $e->getSupportedBrands());
            $this->assertSame('brand_not_supported', $e->getType());
        }

        $this->assertSame([], $this->apiRequests());
        $this->assertInstanceOf(BrandNotSupportedException::class, $client->getLastError());
    }

    public function testLookupTimeoutIsCapped(): void
    {
        $this->makeBrandClient(null, self::config(timeout: 30))->getBrandRegistry()->getSupportedBrands();
        $this->assertSame(BrandRegistry::TIMEOUT, $this->brandRequests()[0]['options']['timeout']);

        $this->makeBrandClient(null, self::config(timeout: 1))->getBrandRegistry()->getSupportedBrands();
        $this->assertSame(1, $this->brandRequests()[0]['options']['timeout']);
    }

    // --- Cache ---------------------------------------------------------------

    public function testListIsCachedFor24HoursAndSharedThroughTheStore(): void
    {
        $store = $this->makeStore();

        $this->makeBrandClient($store);
        Customer::create(['email' => 'a@example.com']);
        $this->assertCount(1, $this->brandRequests());

        // A new client (e.g. the next PHP request) reading the same store does no lookup.
        $second = $this->makeBrandClient($store);
        Customer::create(['email' => 'b@example.com']);

        $this->assertSame([], $this->brandRequests());
        $this->assertSame([BrandRegistry::TTL], self::brandsTtls($store));
        $this->assertSame(24 * 60 * 60, BrandRegistry::TTL);
        $this->assertSame(['bluehost', 'hostgator'], $second->getBrandRegistry()->getSupportedBrands());
    }

    public function testCacheIsKeptPerMiddleware(): void
    {
        $store = $this->makeStore();

        $this->makeBrandClient($store, self::config(baseUri: 'https://staging.example.com/api'))
            ->getBrandRegistry()->getSupportedBrands();
        $this->makeBrandClient($store, self::config(baseUri: 'https://payments.example.com/api'))
            ->getBrandRegistry()->getSupportedBrands();

        $this->assertCount(1, $this->brandRequests());
        $this->assertCount(2, self::brandsTtls($store));
    }

    public function testReusedClientRechecksOnceTheListExpires(): void
    {
        $store = $this->makeStore();
        $this->makeBrandClient($store);

        Customer::create(['email' => 'a@example.com']);

        // The brand is removed from the middleware and the 24-hour entry expires.
        $this->brandsBody = (string) json_encode(['hostgator' => ['name' => 'HostGator']]);
        $store->now += BrandRegistry::TTL + 1;

        try {
            Customer::create(['email' => 'b@example.com']);
            $this->fail('Expected BrandNotSupportedException once the cached list expired.');
        } catch (BrandNotSupportedException $e) {
            $this->assertSame(['hostgator'], $e->getSupportedBrands());
        }

        $this->assertCount(2, $this->brandRequests());
    }

    public function testReusedClientRetriesOnceTheFailureWindowExpires(): void
    {
        $store = $this->makeStore();
        $this->brandsStatus = 503;
        $client = $this->makeBrandClient($store);

        Customer::create(['email' => 'a@example.com']);
        $store->now += 60;
        Customer::create(['email' => 'b@example.com']);
        // Inside the 1-hour failure window: one lookup, both requests let through.
        $this->assertCount(1, $this->brandRequests());
        $this->assertCount(2, $this->apiRequests());

        $this->brandsStatus = 200;
        $store->now += BrandRegistry::FAILURE_TTL + 1;
        Customer::create(['email' => 'c@example.com']);

        $this->assertCount(2, $this->brandRequests());
        $this->assertSame(['bluehost', 'hostgator'], $client->getBrandRegistry()->getSupportedBrands());
    }

    public function testClearCacheForcesANewLookup(): void
    {
        $registry = $this->makeBrandClient()->getBrandRegistry();

        $registry->getSupportedBrands();
        $registry->clearCache();
        $registry->getSupportedBrands();

        $this->assertCount(2, $this->brandRequests());
    }

    // --- Best-effort (fail-open) ---------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBodyProvider(): array
    {
        return [
            'error object' => ['{"error":"temporarily unavailable"}'],
            'list of slugs' => ['["bluehost","hostgator"]'],
            'scalar values' => ['{"bluehost":"yes"}'],
            'mixed valid and error' => ['{"bluehost":{"name":"Bluehost"},"error":"oops"}'],
            'invalid slug' => ['{"Blue Host!":{"name":"x"}}'],
            'slug with trailing newline' => ['{"bluehost\n":{"name":"x"}}'],
            'empty object' => ['{}'],
            'json string' => ['"bluehost"'],
            'not json' => ['<html>maintenance</html>'],
        ];
    }

    /**
     * @dataProvider malformedBodyProvider
     */
    public function testMalformedSuccessfulResponseIsAFailedLookup(string $body): void
    {
        $store = $this->makeStore();
        $this->brandsBody = $body;
        $client = $this->makeBrandClient($store, self::config('acme'));

        // Even a brand the middleware may not know is let through: the check is best-effort.
        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->apiRequests());
        $this->assertNull($client->getBrandRegistry()->getSupportedBrands());
        $this->assertTrue($client->getBrandRegistry()->isSupported('acme'));
        // Remembered for the short failure window only, never as the brand list.
        $this->assertSame([BrandRegistry::FAILURE_TTL], self::brandsTtls($store));
    }

    public function testTransportErrorIsAFailedLookup(): void
    {
        $this->brandsError = new \RuntimeException('connection refused');
        $client = $this->makeBrandClient();

        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->apiRequests());
        $this->assertNull($client->getBrandRegistry()->getSupportedBrands());
    }

    /**
     * Persistent store whose backend is down for the given operation on brands entries
     * (e.g. a misconfigured Redis server behind a Laravel cache).
     */
    private function makeBrokenStore(string $failingOperation, \Throwable $error): StoreInterface
    {
        return new class ($failingOperation, $error) implements StoreInterface {
            private string $failingOperation;
            private \Throwable $error;

            public function __construct(string $failingOperation, \Throwable $error)
            {
                $this->failingOperation = $failingOperation;
                $this->error = $error;
            }

            public function get(string $key)
            {
                $this->maybeFail('get', $key);
                return null;
            }

            public function set(string $key, $value, int $ttl = 0): void
            {
                $this->maybeFail('set', $key);
            }

            public function delete(string $key): void
            {
            }

            private function maybeFail(string $operation, string $key): void
            {
                if ($operation === $this->failingOperation && strpos($key, 'brands.supported.') === 0) {
                    throw $this->error;
                }
            }
        };
    }

    /**
     * @return array<string, array{string, \Throwable, int}>
     */
    public static function brokenStoreProvider(): array
    {
        return [
            // No lookup when the cache can't be read: it would be repeated on every request.
            'read throws an exception' => ['get', new \RuntimeException('Redis is down'), 0],
            'read throws an error' => ['get', new \Error('Class "Redis" not found'), 0],
            'write throws an exception' => ['set', new \RuntimeException('Redis is down'), 1],
        ];
    }

    /**
     * @dataProvider brokenStoreProvider
     */
    public function testStoreFailureLetsRequestsThrough(string $operation, \Throwable $error, int $lookups): void
    {
        $client = $this->makeBrandClient($this->makeBrokenStore($operation, $error), self::config('acme'));

        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->apiRequests());
        $this->assertCount($lookups, $this->brandRequests());
        $this->assertNull($client->getBrandRegistry()->getSupportedBrands());
    }

    public function testBrandWithEmptyObjectDetailsIsAccepted(): void
    {
        $this->brandsBody = '{"bluehost":{},"hostgator":{"name":"HostGator"}}';

        $this->assertSame(
            ['bluehost', 'hostgator'],
            $this->makeBrandClient()->getBrandRegistry()->getSupportedBrands()
        );
    }
}
