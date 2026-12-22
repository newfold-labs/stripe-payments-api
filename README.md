# newfold-labs/stripe-payments-api

PHP 8.0+ client for the **YITH Stripe Payments middleware** — the proxy used by Bluehost/Newfold payment plugins.

It talks to the middleware (`payments.yithemes.com` / staging), not to `api.stripe.com` directly. Request and response shapes follow [Stripe's API](https://docs.stripe.com/api) where the middleware passes them through.

## Requirements

- PHP 8.0+
- `ext-json`
- Guzzle 7

## Installation

```bash
"repositories": {
    "newfold": {
      "type": "composer",
      "url": "https://newfold-labs.github.io/satis/",
      "only": [
        "newfold-labs/*"
      ]
    }
  },
    "require": {
    "newfold-labs/stripe-payments-api": "^1.0.0"
  },
```

## Quick start

```php
use Bluehost\StripePaymentsAPI\Config;
use Bluehost\StripePaymentsAPI\Client\StripeClient;
use Bluehost\StripePaymentsAPI\Models\Customer;
use Bluehost\StripePaymentsAPI\Models\Product;
use Bluehost\StripePaymentsAPI\Models\PaymentLink;

$client = new StripeClient(new Config(
    baseUri: 'https://payments.yithemes.com/api',
    environment: Config::ENVIRONMENT_LIVE, // or ENVIRONMENT_TEST
    brand: 'bluehost',
    authToken: fn () => $app->getBearerToken(), // string or callable
));

$customer = Customer::create([
    'email' => 'jane@example.com',
    'name' => 'Jane Doe',
]);

$product = Product::create([
    'name' => 'Pro Plan',
    'price' => [
        'currency' => 'usd',
        'unit_amount' => 4900,
        'recurring' => ['interval' => 'month'],
    ],
]);

$link = PaymentLink::create([
    'line_items' => [
        ['price' => $product->default_price, 'quantity' => 1],
    ],
]);

echo $link->url;
```

Constructing `StripeClient` also registers it as the process-wide default used by static model methods (`Product::create()`, etc.).

## Resources

| Model | Endpoint(s) | Methods |
|-------|-------------|---------|
| `Account` | `:env/:brand/account` | `create`, `read`, `delete` |
| `Token` | `:env/:brand/token` | `create` |
| `PublicKey` | `:env/:brand/public-key` | `retrieve()` |
| `AuthUrl` | `:env/:brand/connect/auth-url` | `create` (GET) |
| `AuthToken` | `:env/:brand/connect/token` | `create` |
| `Customer` | `:env/:brand/customer` | `create`, `read`, `update`, `get_payment_methods` |
| `Intent` | `:env/:brand/intent` | `create`, `read`, `update`, `confirm`, `capture`, `cancel` |
| `PaymentMethod` | `:env/:brand/payment-method` | `read`, `attach`, `detach` |
| `Transfer` | `:env/:brand/transfers` | `create`, `read`, `update` |
| `Product` | `:env/:brand/product(s)` | `create`, `read`, `update`, `delete`/`archive`, `all` |
| `Price` | `:env/:brand/product/:id/price(s)` | `create_for_product`, `all_for_product` |
| `PaymentLink` | `:env/:brand/payment-link(s)` | `create`, `read`, `update`, `deactivate`, `all`, `update_line_items` |
| `CheckoutSession` | `:env/:brand/checkout-session` | `create`, `read` |
| `Subscription` | `:env/:brand/subscription` | `read` |
| `BillingPortalSession` | `:env/:brand/billing-portal-session` | `create` |

Every model supporting `read()` accepts an optional array of
[Stripe fields to expand](https://docs.stripe.com/expand) as its second argument:

```php
$session = CheckoutSession::read('cs_test_123', ['subscription']);
$subscription = Subscription::read('sub_123', ['items.data.price']);
```

## Brand check

An optional, best-effort check that the configured `brand` is registered on the middleware, so a misconfigured brand fails fast on the client instead of on every API call. It is off by default; turn it on with `checkBrand: true` and give the client a persistent store:

```php
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;

$client = new StripeClient(
    new Config(baseUri: $uri, environment: 'live', brand: 'bluehost', checkBrand: true),
    null,
    $myPersistentStore // e.g. backed by WordPress transients
);

try {
    $customer = Customer::create(['email' => 'jane@example.com']);
} catch (BrandNotSupportedException $e) {
    // $e->getBrand(), $e->getSupportedBrands(), $e->getType() === 'brand_not_supported'
}
```

- **Which middleware:** `GET brands` goes to the same `baseUri`, through the same transport, as every other call, so staging and local middlewares are checked against their own brand sets. No bearer token is sent.
- **Store:** required when the check is on; the constructor throws otherwise. An `InMemoryStore` is rejected too: it only lasts one PHP request, so every request would pay for a lookup.
- **Caching:** the list is cached for 24 hours (`BrandRegistry::TTL`), one entry per `baseUri`. Every request reads the cache and a new lookup happens only once the entry expires. The lookup waits at most 3 seconds (`BrandRegistry::TIMEOUT`, or the configured timeout if lower).
- **Best-effort:** if the list can't be fetched, or the answer isn't a JSON object of `{"<slug>": {...}}` entries, every brand is treated as supported and the failure is cached for 1 hour (`BrandRegistry::FAILURE_TTL`). That includes a middleware that answers `GET brands` with 401/403: the check then never blocks anything. If the store throws while the list is read or saved, the check is skipped. The middleware stays the authoritative validator.
- **New brands:** register a brand on the middleware **before** shipping config that uses it. A client that cached the list before the brand was added rejects it until the entry expires (up to 24 hours). `$client->getBrandRegistry()->clearCache()` forces a new lookup.

## Intent retries and confirmation

Intent create/update/confirm accept request options as the last argument. `cancel($id, $options = [])`
returns the canceled intent. Existing calls without options continue to work.

```php
$intent = Intent::create(
    ['amount' => 1250, 'currency' => 'usd', 'automatic_payment_methods' => ['enabled' => true]],
    ['idempotency_key' => 'cart:42:create']
);

$intent = Intent::confirm($intent->id, [
    'payment_method' => $paymentMethodId,
    'return_url' => 'https://shop.example.com/return',
    'expand' => ['latest_charge'],
], ['idempotency_key' => 'order:42:confirm:1']);
```

Reuse a key only for retries of the same operation with the same payload. New operations and new payment
attempts need different keys. Keys use 1–255 printable ASCII characters without spaces, are sent in the
`Idempotency-Key` header and are separate from request signatures. The middleware must support this
header and the cancel route before these calls are used.

The model retains `status`, `client_secret`, `next_action`, `last_payment_error` and `last_setup_error`.
`latest_charge` is a charge ID or, when expanded, an array containing fields such as `billing_details`.
`Intent::read($id, ['latest_charge'])` also supports expansion. A declined confirm still throws the usual
`ApiException`; re-read the intent to inspect its resulting status and last payment error.

`PublicKey::retrieve()` returns the platform publishable key for the configured environment/brand.
Stripe.js direct charges also require the connected account ID in `stripeAccount`.

## Request signatures

Every outbound call sends `X-Request-Signature` (UUID v4) and stores it in the configured `SignatureStoreInterface` for 10 minutes. Supply your own store (e.g. WordPress transients) when the middleware must challenge your site asynchronously:

```php
use Bluehost\StripePaymentsAPI\Security\SignatureStoreInterface;

$client = new StripeClient($config, null, $mySignatureStore);
```

## Development

```bash
composer install
composer test
composer cs
```

## License

GPL-2.0-or-later
