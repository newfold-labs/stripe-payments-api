<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Tests\Unit;

use Bluehost\StripePaymentsAPI\Client\StripeClient;
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;
use Bluehost\StripePaymentsAPI\Models\Customer;
use Bluehost\StripePaymentsAPI\Store\InMemoryStore;
use Bluehost\StripePaymentsAPI\Store\StoreInterface;
use Bluehost\StripePaymentsAPI\Tests\TestCaseBase;

final class SupportedBrandsTest extends TestCaseBase
{
    public function testSupportedBrandLetsTheRequestThrough(): void
    {
        $this->makeClient();
        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->requests);
        $this->assertSame('test/bluehost/customer', $this->lastRequest()['path']);
    }

    public function testBrandsLookupHitsBrandsEndpointWithoutAuth(): void
    {
        $this->makeClient();
        Customer::create(['email' => 'jane@example.com']);

        $this->assertCount(1, $this->brandRequests);
        $this->assertSame('GET', $this->brandRequests[0]['method']);
        $this->assertSame('brands', $this->brandRequests[0]['path']);
        $this->assertArrayNotHasKey('Authorization', $this->brandRequests[0]['options']['headers']);
    }

    public function testUnsupportedBrandThrowsBeforeAnyApiCall(): void
    {
        $client = $this->makeClient(brand: 'acme');

        try {
            Customer::create(['email' => 'jane@example.com']);
            $this->fail('Expected BrandNotSupportedException.');
        } catch (BrandNotSupportedException $e) {
            $this->assertSame('acme', $e->getBrand());
            $this->assertSame(['bluehost', 'hostgator'], $e->getSupportedBrands());
            $this->assertSame('brand_not_supported', $e->getType());
        }

        $this->assertSame([], $this->requests);
        $this->assertInstanceOf(BrandNotSupportedException::class, $client->getLastError());
    }

    public function testUsesOnlyTheResponseKeysAsBrands(): void
    {
        $client = $this->makeClient(brandsResponder: static fn () => [
            'status' => 200,
            'headers' => [],
            'body' => '{"bluehost": {"name": "Bluehost"}, "hostgator": {"name": "Hostgator"}}',
        ]);

        $this->assertSame(['bluehost', 'hostgator'], $client->getSupportedBrands());
        $this->assertTrue($client->isBrandSupported());
    }

    public function testBrandsAreCachedForThirtyDays(): void
    {
        $store = new class implements StoreInterface {
            /** @var array<string, int> */
            public array $ttls = [];
            private InMemoryStore $inner;

            public function __construct()
            {
                $this->inner = new InMemoryStore();
            }

            public function get(string $key)
            {
                return $this->inner->get($key);
            }

            public function set(string $key, $value, int $ttl = 0): void
            {
                $this->ttls[$key] = $ttl;
                $this->inner->set($key, $value, $ttl);
            }

            public function delete(string $key): void
            {
                $this->inner->delete($key);
            }
        };

        $first = $this->makeClient(store: $store);
        Customer::create(['email' => 'a@example.com']);
        $this->assertCount(1, $this->brandRequests);

        // A new client sharing the same store must not hit the brands endpoint again.
        $second = new StripeClient($first->getConfig(), $this->makeTransport(), $store, $this->makeBrandsTransport());
        Customer::create(['email' => 'b@example.com']);

        $this->assertSame([], $this->brandRequests);
        $this->assertSame(30 * 24 * 60 * 60, $store->ttls['brands.supported']);
        $this->assertSame(['bluehost', 'hostgator'], $second->getSupportedBrands());
    }

    public function testFailedLookupDoesNotBlockRequestsAndIsNotRetried(): void
    {
        $client = $this->makeClient(brandsResponder: static fn () => [
            'status' => 503,
            'headers' => [],
            'body' => '',
        ]);

        Customer::create(['email' => 'jane@example.com']);

        $this->assertNull($client->getSupportedBrands());
        $this->assertCount(1, $this->requests);
        $this->assertCount(1, $this->brandRequests);
    }

    public function testClearSupportedBrandsCacheForcesANewLookup(): void
    {
        $client = $this->makeClient();
        $client->getSupportedBrands();
        $client->clearSupportedBrandsCache();
        $client->getSupportedBrands();

        $this->assertCount(2, $this->brandRequests);
    }
}
