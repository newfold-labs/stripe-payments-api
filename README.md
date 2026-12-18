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

Before each request, a client checks that the configured `brand` is registered on the middleware. It calls `GET brands` on `Config::DEFAULT_PRODUCTION_URI`, whatever `baseUri` is configured, and caches the list for 30 days (`StripeClient::SUPPORTED_BRANDS_TTL`); later requests read the cache, and a new lookup happens only once the entry expires. An unknown brand throws `BrandNotSupportedException`, which is caught like any other API error:

```php
use Bluehost\StripePaymentsAPI\Exceptions\BrandNotSupportedException;

try {
    $customer = Customer::create(['email' => 'jane@example.com']);
} catch (BrandNotSupportedException $e) {
    // $e->getBrand(), $e->getSupportedBrands(), $e->getType() === 'brand_not_supported'
}
```

If the brands list can't be fetched, or the answer isn't a JSON object of `{"<slug>": {...}}` entries, requests go through and the failure is cached for 1 hour (`SUPPORTED_BRANDS_FAILURE_TTL`). The lookup waits at most 3 seconds (`SUPPORTED_BRANDS_TIMEOUT`, or the configured timeout if lower). Call `$client->clearSupportedBrandsCache()` to force a new lookup.

Where the list is cached:

- **Store injected** (`new StripeClient($config, null, $store)`): in that store. Use a persistent store (e.g. WordPress transients) so the list survives across PHP requests; otherwise each PHP request makes one lookup.
- **No store**: in a process-wide cache shared by every client, so one PHP request makes at most one lookup. Signatures and the account token stay per client.

Transport injection: if you inject a `$transport` without a `$brandsTransport` (4th argument), the brand check is skipped, so your transport sees exactly the API requests and the library makes no network call of its own. Pass a `$brandsTransport` pointing at `Config::DEFAULT_PRODUCTION_URI` to keep the check.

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
