# Changelog

## 1.3.0 - 2026-12-18
- New: opt-in brand check (`Config` `checkBrand: true`, off by default). Before each request the configured brand is checked against `GET brands` on the client's own middleware; an unsupported brand throws `BrandNotSupportedException` before any API call. Best-effort: when the list can't be fetched, is malformed, or the store throws, the check lets requests through (the middleware stays authoritative).
- New: `Brands\BrandRegistry` (`getSupportedBrands()`, `isSupported()`, `assertSupported()`, `clearCache()`), exposed as `StripeClient::getBrandRegistry()`. The list is cached for 24 hours per base URI (1 hour after a failed lookup); the lookup timeout is capped at 3 seconds.
- With `checkBrand` on, `StripeClient` requires a persistent `StoreInterface` and rejects an `InMemoryStore`.

## 1.2.0 - 2026-12-07
- New: Account::reconnect for updating an existing Connect origin.
- New: support for billing_address_collection, phone_number_collection, shipping_address_collection and customer_update inside CheckoutSession object
- New: StripeClient::acceptChallenge() answers the middleware's origin challenge

## 1.1.0 - 2026-08-05
- New: Checkout Session, Subscription, and Billing Portal Session models.
- Fix: verify account contract

## 1.0.0

- Initial release