# Changelog

## 1.2.1 - 2026-12-21
- Security: StripeClient::acceptChallenge() signs the proof with a key derived from the account secret (HMAC-SHA256 of a fixed label), no longer with the secret itself. The secret also signs the events relayed to the webhook, so a site answering challenges could be used to forge valid event signatures. Breaking for the proof format: requires the matching middleware (origin proof v1); 1.2.0 proofs are refused by it.

## 1.2.0 - 2026-12-07
- New: Account::reconnect for updating an existing Connect origin.
- New: support for billing_address_collection, phone_number_collection, shipping_address_collection and customer_update inside CheckoutSession object
- New: StripeClient::acceptChallenge() answers the middleware's origin challenge

## 1.1.0 - 2026-08-05
- New: Checkout Session, Subscription, and Billing Portal Session models.
- Fix: verify account contract

## 1.0.0

- Initial release