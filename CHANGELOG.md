# Changelog

## 1.3.0 - 2026-12-18
- New: the configured brand is checked against the middleware's `GET brands` list (always queried on `Config::DEFAULT_PRODUCTION_URI`, cached in the store for 30 days). An unsupported brand throws `BrandNotSupportedException` from `StripeClient::request()` before any API call. If the brands list can't be fetched, requests are let through and the failure is cached for 1 hour.
- New: `StripeClient::getSupportedBrands()`, `isBrandSupported()`, `assertBrandSupported()`, `clearSupportedBrandsCache()`, `clearSharedSupportedBrandsCache()`.
- Brand check details: it reads the cache before every request, so long-lived clients re-check once the 30-day (or 1-hour failure) TTL expires. Only a JSON object of `{"<slug>": {...}}` entries counts as a brand list; any other 200 answer is treated as a failed lookup. Without an injected store the list is cached process-wide and shared by all clients. The lookup timeout is capped at 3 seconds (`SUPPORTED_BRANDS_TIMEOUT`). Injecting a `$transport` without a `$brandsTransport` skips the check, so injected transports only ever see API requests.
- Fix: `'url'` validation now only accepts `http`/`https` URLs. `javascript:`, `file:`, `ftp:`, `data:` and malformed values throw `ValidationException`; in `SANITIZE_ONLY` mode they are dropped instead of passed through. Applies to `success_url`, `cancel_url`, `return_url`, payment link redirect URLs and the `Account` URL fields.
- Fix: `'uuid'` validation used a non-existent `Security\Uuid` class and would fatal; it now uses `Ramsey\Uuid\Uuid`.

## 1.2.0 - 2026-12-07
- New: Account::reconnect for updating an existing Connect origin.
- New: support for billing_address_collection, phone_number_collection, shipping_address_collection and customer_update inside CheckoutSession object
- New: StripeClient::acceptChallenge() answers the middleware's origin challenge

## 1.1.0 - 2026-08-05
- New: Checkout Session, Subscription, and Billing Portal Session models.
- Fix: verify account contract

## 1.0.0

- Initial release