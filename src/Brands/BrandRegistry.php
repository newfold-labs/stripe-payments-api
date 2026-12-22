<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Brands;

use Bluehost\StripePaymentsAPI\Config;
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;
use Bluehost\StripePaymentsAPI\Http\TransportInterface;
use Bluehost\StripePaymentsAPI\Store\InMemoryStore;
use Bluehost\StripePaymentsAPI\Store\StoreInterface;

/**
 * Looks up, validates and caches the brands registered on the middleware.
 *
 * The list comes from `GET brands` on the same middleware (base URI and
 * transport) the client talks to, so staging and local middlewares are checked
 * against their own brand sets.
 *
 * Best-effort: when the list can't be fetched, the answer is malformed or the
 * store fails, every brand is treated as supported (fail-open). The middleware stays the
 * authoritative validator; this check only lets the client fail fast, before a
 * request, on a brand the middleware is known not to have.
 */
final class BrandRegistry
{
    /** How long a fetched list is cached (24 hours). */
    public const TTL = 24 * 60 * 60;

    /** How long a failed or malformed lookup is remembered, so an outage isn't retried on every request (1 hour). */
    public const FAILURE_TTL = 60 * 60;

    /** Upper bound, in seconds, on how long the lookup may hold up a request. */
    public const TIMEOUT = 3;

    private const ENDPOINT = 'brands';
    private const CACHE_KEY_PREFIX = 'brands.supported.';

    /** A brand slug as returned by `GET brands`. */
    private const SLUG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/D';

    private Config $config;
    private TransportInterface $transport;
    private StoreInterface $store;

    /**
     * @param StoreInterface $store Must persist across PHP requests (e.g. backed by WordPress
     *                              transients). An InMemoryStore is rejected: it lives only as long
     *                              as the PHP request, so every request would pay for a lookup of
     *                              up to {@see self::TIMEOUT} seconds before its first API call.
     *
     * @throws \InvalidArgumentException When $store is an InMemoryStore.
     */
    public function __construct(Config $config, TransportInterface $transport, StoreInterface $store)
    {
        if ($store instanceof InMemoryStore) {
            throw new \InvalidArgumentException(
                'The brand check needs a persistent store: an InMemoryStore would repeat the brands lookup on every PHP request.'
            );
        }

        $this->config = $config;
        $this->transport = $transport;
        $this->store = $store;
    }

    /**
     * Returns the brand slugs registered on the middleware, from cache when possible.
     *
     * @return string[]|null The brand slugs, or null when the list could not be retrieved.
     */
    public function getSupportedBrands(): ?array
    {
        try {
            $cached = $this->store->get($this->cacheKey());
            if (is_array($cached) && array_key_exists('available', $cached)) {
                return $cached['available'] ? (array) ($cached['brands'] ?? []) : null;
            }

            $brands = $this->fetch();

            $this->store->set(
                $this->cacheKey(),
                ['available' => $brands !== null, 'brands' => $brands ?? []],
                $brands !== null ? self::TTL : self::FAILURE_TTL
            );

            return $brands;
        } catch (\Throwable $e) {
            // A StoreInterface may throw (e.g. a Laravel cache on a misconfigured Redis, which can
            // also raise an \Error): a cache problem must not block a payment, so skip the check.
            return null;
        }
    }

    /**
     * Whether $brand is registered on the middleware. True when the list is unavailable (fail-open).
     */
    public function isSupported(string $brand): bool
    {
        $brands = $this->getSupportedBrands();

        return $brands === null || in_array($brand, $brands, true);
    }

    /**
     * @throws BrandNotSupportedException When $brand is not in the middleware's list.
     */
    public function assertSupported(string $brand): void
    {
        if (! $this->isSupported($brand)) {
            throw new BrandNotSupportedException($brand, $this->getSupportedBrands() ?? []);
        }
    }

    /**
     * Drops the cached list, forcing a fresh lookup on next use.
     */
    public function clearCache(): void
    {
        $this->store->delete($this->cacheKey());
    }

    /**
     * One cache entry per middleware: a store shared between clients pointed at
     * different base URIs must not mix their brand sets.
     */
    private function cacheKey(): string
    {
        return self::CACHE_KEY_PREFIX . md5($this->config->getBaseUri());
    }

    /**
     * Calls `GET brands`. No bearer token is sent: the endpoint is open.
     *
     * @return string[]|null Brand slugs, or null on any failure or unexpected answer.
     */
    private function fetch(): ?array
    {
        try {
            $response = $this->transport->request('GET', self::ENDPOINT, [
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => $this->config->getUserAgent(),
                ],
                // Bounded so an outage on this endpoint can't stall a request for the full API timeout.
                'timeout' => min($this->config->getTimeout(), self::TIMEOUT),
            ]);
        } catch (\Exception $e) {
            return null;
        }

        $status = (int) ($response['status'] ?? 0);
        if ($status < 200 || $status >= 300) {
            return null;
        }

        return self::parse((string) ($response['body'] ?? ''));
    }

    /**
     * Accepts only a non-empty JSON object whose keys are brand slugs and whose
     * values are objects, e.g. `{"bluehost": {"name": "Bluehost"}}`. Anything else
     * (an error object, a list, scalar values) is rejected as a whole, so an
     * unexpected 200 is cached as a failed lookup, never as the brand list.
     *
     * @return string[]|null
     */
    private static function parse(string $body): ?array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        $brands = [];
        foreach ($decoded as $slug => $details) {
            if (! is_string($slug) || ! is_array($details) || ! preg_match(self::SLUG_PATTERN, $slug)) {
                return null;
            }
            $brands[] = $slug;
        }

        return $brands;
    }
}
