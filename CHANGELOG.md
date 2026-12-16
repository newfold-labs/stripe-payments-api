# Changelog

## Unreleased
- New: the configured brand is checked against the middleware's `GET brands` list (always queried on `Config::DEFAULT_PRODUCTION_URI`, cached in the store for 30 days). An unsupported brand throws `BrandNotSupportedException` from `StripeClient::request()` before any API call. If the brands list can't be fetched, requests are let through and the failure is cached for 1 hour.
- New: `StripeClient::getSupportedBrands()`, `isBrandSupported()`, `assertBrandSupported()`, `clearSupportedBrandsCache()`.

## 1.2.0 - 2026-12-07
- New: Account::reconnect for updating an existing Connect origin.
- New: support for billing_address_collection, phone_number_collection, shipping_address_collection and customer_update inside CheckoutSession object
- New: StripeClient::acceptChallenge() answers the middleware's origin challenge

## 1.1.0 - 2026-08-05
- New: Checkout Session, Subscription, and Billing Portal Session models.
- Fix: verify account contract

## 1.0.0

- Initial release