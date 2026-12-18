<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Tests\Unit;

use Bluehost\StripePaymentsAPI\Client\StripeClient;
use Bluehost\StripePaymentsAPI\Config;
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;
use Bluehost\StripePaymentsAPI\Http\GuzzleTransport;
use Bluehost\StripePaymentsAPI\Models\Customer;
use Bluehost\StripePaymentsAPI\Store\StoreInterface;
use Bluehost\StripePaymentsAPI\Tests\TestCaseBase;

/**
 * Regression tests for the brand check's cache expiry, response validation,
 * default cache sharing and transport injection.
 */
final class SupportedBrandsCacheTest extends TestCaseBase
{
    /** Body the brands fake transport answers with; tests change it mid-test. */
    private string $brandsBody = '';
    private int $brandsStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brandsBody = (string) json_encode(['bluehost' => ['name' => 'Bluehost']]);
        $this->brandsStatus = 200;
    }

    private function brandsResponder(): callable
    {
        return fn () => ['status' => $this->brandsStatus, 'headers' => [], 'body' => $this->brandsBody];
    }

    /**
     * Store with a controllable clock, so TTL expiry can be simulated.
     */
    private function makeClockStore(): StoreInterface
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

    private static function testConfig(int $timeout = 30): Config
    {
        return new Config(
            baseUri: 'https://payments.example.com/api',
            environment: Config::ENVIRONMENT_TEST,
            brand: 'bluehost',
            authToken: 'test-token',
            timeout: $timeout
        );
    }

    private static function productionConfig(): Config
    {
        return new Config(
            baseUri: Config::DEFAULT_PRODUCTION_URI,
            environment: Config::ENVIRONMENT_LIVE,
            brand: 'bluehost',
            authToken: 'test-token'
        );
    }

    // --- Cache expiry on a reused client -----------------------------------

    public function testReusedClientRechecksBrandAfterSuccessTtlExpires(): void
    {
        $store = $this->makeClockStore();
        $this->makeClient(brandsResponder: $this->brandsResponder(), store: $store);

        Customer::create(['email' => 'a@example.com']);
        $this->assertCount(1, $this->brandRequests);

        // The brand is removed from the middleware and the 30-day cache expires.
        $this->brandsBody = (string) json_encode(['hostgator' => ['name' => 'HostGator']]);
        $store->now += StripeClient::SUPPORTED_BRANDS_TTL + 1;

        $this->expectException(BrandNotSupportedException::class);
        try {
            Customer::create(['email' => 'b@example.com']);
        } finally {
            $this->assertCount(2, $this->brandRequests);
        }
    }

    public function testReusedClientRetriesAfterFailureTtlExpires(): void
    {
        $store = $this->makeClockStore();
        $this->brandsStatus = 503;
        $client = $this->makeClient(brandsResponder: $this->brandsResponder(), store: $store);

        Customer::create(['email' => 'a@example.com']);
        $this->assertCount(1, $this->brandRequests);

        // Still inside the 1-hour failure window: no new lookup.
        $store->now += 60;
        Customer::create(['email' => 'b@example.com']);
        $this->assertCount(1, $this->brandRequests);

        // The outage window expires and the middleware no longer lists the brand.
        $this->brandsStatus = 200;
        $this->brandsBody = (string) json_encode(['hostgator' => ['name' => 'HostGator']]);
        $store->now += StripeClient::SUPPORTED_BRANDS_FAILURE_TTL + 1;

        try {
            Customer::create(['email' => 'c@example.com']);
            $this->fail('Expected BrandNotSupportedException once the failure TTL expired.');
        } catch (BrandNotSupportedException $e) {
            $this->assertSame(['hostgator'], $e->getSupportedBrands());
        }

        $this->assertCount(2, $this->brandRequests);
        $this->assertSame(['hostgator'], $client->getSupportedBrands());
    }

    // --- Malformed successful responses ------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBrandsBodyProvider(): array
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
     * @dataProvider malformedBrandsBodyProvider
     */
    public function testMalformedSuccessfulResponseIsTreatedAsAFailedLookup(string $body): void
    {
        $store = $this->makeClockStore();
        $this->brandsBody = $body;
        $client = $this->makeClient(brandsResponder: $this->brandsResponder(), store: $store);

        Customer::create(['email' => 'jane@example.com']);

        // The request is let through rather than blocked...
        $this->assertCount(1, $this->requests);
        $this->assertNull($client->getSupportedBrands());
        $this->assertTrue($client->isBrandSupported());
        // ...and it is only remembered for the short failure TTL, not 30 days.
        $this->assertSame(StripeClient::SUPPORTED_BRANDS_FAILURE_TTL, $store->ttls['brands.supported']);
    }

    public function testBrandWithEmptyObjectValueIsAccepted(): void
    {
        $this->brandsBody = '{"bluehost":{},"hostgator":{"name":"HostGator"}}';
        $client = $this->makeClient(brandsResponder: $this->brandsResponder());

        $this->assertSame(['bluehost', 'hostgator'], $client->getSupportedBrands());
    }

    // --- Default cache path ------------------------------------------------

    public function testDefaultCacheIsSharedAcrossClientInstances(): void
    {
        $brandsTransport = $this->makeBrandsTransport($this->brandsResponder());

        new StripeClient(self::testConfig(), $this->makeTransport(), null, $brandsTransport);
        Customer::create(['email' => 'a@example.com']);

        new StripeClient(self::testConfig(), $this->makeTransport(), null, $brandsTransport);
        Customer::create(['email' => 'b@example.com']);

        $this->assertCount(1, $this->brandRequests);
    }

    public function testDefaultCacheDoesNotShareAccountTokens(): void
    {
        $brandsTransport = $this->makeBrandsTransport($this->brandsResponder());
        $first = new StripeClient(self::testConfig(), $this->makeTransport(), null, $brandsTransport);
        $first->setAccountToken('acct-token-1');

        $second = new StripeClient(self::testConfig(), $this->makeTransport(), null, $brandsTransport);

        $this->assertNull($second->getAccountToken());
    }

    public function testClientsFromWithAuthTokenShareTheBrandsCache(): void
    {
        $brandsTransport = $this->makeBrandsTransport($this->brandsResponder());
        $client = new StripeClient(self::testConfig(), $this->makeTransport(), null, $brandsTransport);
        $client->getSupportedBrands();

        $client->withAuthToken('other-token')->getSupportedBrands();

        $this->assertCount(1, $this->brandRequests);
    }

    public function testWithAuthTokenKeepsTheCheckOnForDefaultTransportClients(): void
    {
        // No transport injected: the check is on. The clone receives this client's
        // own transport, which must not be mistaken for an injected one.
        $client = new StripeClient(self::testConfig());
        $clone = $client->withAuthToken('other-token');

        $enabled = new \ReflectionProperty(StripeClient::class, 'brandCheckEnabled');
        $enabled->setAccessible(true);
        $store = new \ReflectionProperty(StripeClient::class, 'brandsStore');
        $store->setAccessible(true);

        $this->assertTrue($enabled->getValue($clone));
        $this->assertSame($store->getValue($client), $store->getValue($clone));
    }

    public function testWithAuthTokenKeepsTheCheckOffForInjectedTransportClients(): void
    {
        $client = new StripeClient(self::testConfig(), $this->makeTransport());
        $clone = $client->withAuthToken('other-token');

        $clone->request('GET', ':env/:brand/customer/cus_1');

        $this->assertNull($clone->getSupportedBrands());
        $this->assertCount(1, $this->requests);
    }

    // --- Transport injection -----------------------------------------------

    public function testInjectedTransportWithoutBrandsTransportMakesNoBrandsLookup(): void
    {
        $store = $this->makeClockStore();
        $client = new StripeClient(self::testConfig(), $this->makeTransport(), $store);

        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->requests);
        $this->assertSame('test/bluehost/customer', $this->lastRequest()['path']);
        // No lookup was attempted (no real network call, nothing cached).
        $this->assertNull($store->get('brands.supported'));
        $this->assertNull($client->getSupportedBrands());
        $this->assertTrue($client->isBrandSupported());
    }

    public function testInjectedTransportOnProductionReceivesOnlyTheApiRequest(): void
    {
        new StripeClient(self::productionConfig(), $this->makeTransport());

        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->requests);
        $this->assertSame('live/bluehost/customer', $this->lastRequest()['path']);
    }

    // --- Default transport path --------------------------------------------

    private static function brandsTransportOf(StripeClient $client): ?object
    {
        $method = new \ReflectionMethod(StripeClient::class, 'getBrandsTransport');
        $method->setAccessible(true);

        return $method->invoke($client);
    }

    private static function transportOf(StripeClient $client): object
    {
        $property = new \ReflectionProperty(StripeClient::class, 'transport');
        $property->setAccessible(true);

        return $property->getValue($client);
    }

    public function testDefaultTransportOnNonProductionUsesASeparateProductionTransport(): void
    {
        $client = new StripeClient(self::testConfig());

        $brandsTransport = self::brandsTransportOf($client);

        $this->assertInstanceOf(GuzzleTransport::class, $brandsTransport);
        $this->assertNotSame(self::transportOf($client), $brandsTransport);
    }

    public function testDefaultTransportOnProductionIsReusedForBrands(): void
    {
        $client = new StripeClient(self::productionConfig());

        $this->assertSame(self::transportOf($client), self::brandsTransportOf($client));
    }

    // --- Bounded latency ---------------------------------------------------

    public function testBrandsLookupTimeoutIsCapped(): void
    {
        $brandsTransport = $this->makeBrandsTransport($this->brandsResponder());
        $client = new StripeClient(self::testConfig(30), $this->makeTransport(), null, $brandsTransport);

        $client->getSupportedBrands();

        $this->assertSame(StripeClient::SUPPORTED_BRANDS_TIMEOUT, $this->brandRequests[0]['options']['timeout']);
    }

    public function testBrandsLookupTimeoutNeverExceedsTheConfiguredTimeout(): void
    {
        $brandsTransport = $this->makeBrandsTransport($this->brandsResponder());
        $client = new StripeClient(self::testConfig(1), $this->makeTransport(), null, $brandsTransport);

        $client->getSupportedBrands();

        $this->assertSame(1, $this->brandRequests[0]['options']['timeout']);
    }
}
