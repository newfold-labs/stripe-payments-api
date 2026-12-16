<?php

declare(strict_types=1);

namespace Bluehost\StripePaymentsAPI\Tests\Unit;

use Bluehost\StripePaymentsAPI\Models\Intent;
use Bluehost\StripePaymentsAPI\Models\PublicKey;
use Bluehost\StripePaymentsAPI\Tests\TestCaseBase;

final class IntentModelTest extends TestCaseBase
{
    private function intentClient(array $result = []): void
    {
        $this->makeClient(static function () use ($result) {
            return ['status' => 200, 'headers' => [], 'body' => json_encode(array_merge([
                'id' => 'pi_test', 'status' => 'requires_payment_method',
                'client_secret' => 'pi_test_secret_test', 'next_action' => null, 'latest_charge' => null,
            ], $result))];
        });
    }

    public function testCreateKeepsTheOldCallShape(): void
    {
        $this->intentClient();
        $intent = Intent::create(['amount' => 1250, 'currency' => 'USD']);

        $this->assertSame('pi_test', $intent->id);
        $this->assertSame('pi_test_secret_test', $intent->client_secret);
        $this->assertSame('test/bluehost/intent', $this->lastRequest()['path']);
        $this->assertSame(1250, $this->lastRequest()['options']['json']['amount']);
        $this->assertSame('usd', $this->lastRequest()['options']['json']['currency']);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->lastRequest()['options']['headers']);
    }

    public function testKeyedRetryKeepsIdempotencySeparateFromRequestSignatures(): void
    {
        $this->intentClient();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            Intent::create(['amount' => 1250, 'currency' => 'usd'], ['idempotency_key' => 'cart:42:create']);
        }

        $this->assertSame('cart:42:create', $this->requests[0]['options']['headers']['Idempotency-Key']);
        $this->assertSame('cart:42:create', $this->requests[1]['options']['headers']['Idempotency-Key']);
        $this->assertNotSame(
            $this->requests[0]['options']['headers']['X-Request-Signature'],
            $this->requests[1]['options']['headers']['X-Request-Signature']
        );
        $this->assertArrayNotHasKey('idempotency_key', $this->lastRequest()['options']['json']);
        $this->assertSame('Bearer test-token', $this->lastRequest()['options']['headers']['Authorization']);
    }

    public function testUpdateAcceptsAnIdempotencyOption(): void
    {
        $this->intentClient();
        Intent::update('pi_test', ['amount' => 1500], ['idempotency_key' => 'order:42:update']);

        $this->assertSame('PUT', $this->lastRequest()['method']);
        $this->assertSame('test/bluehost/intent/pi_test', $this->lastRequest()['path']);
        $this->assertSame('order:42:update', $this->lastRequest()['options']['headers']['Idempotency-Key']);
        $this->assertSame(1500, $this->lastRequest()['options']['json']['amount']);
    }

    public function testConfirmKeepsActionAndExpandedChargeDetails(): void
    {
        $action = ['type' => 'use_stripe_sdk', 'use_stripe_sdk' => ['type' => 'three_d_secure_redirect']];
        $charge = ['id' => 'ch_test', 'billing_details' => ['email' => 'buyer@example.com']];
        $this->intentClient(['status' => 'requires_action', 'next_action' => $action, 'latest_charge' => $charge]);

        $intent = Intent::confirm('pi_test', [
            'payment_method' => 'pm_test', 'return_url' => 'https://shop.example.com/return',
            'mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => [
                'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            ]]],
            'expand' => ['latest_charge'],
        ], ['idempotency_key' => 'order:42:confirm:1']);

        $this->assertSame('requires_action', $intent->status);
        $this->assertSame($action, $intent->next_action);
        $this->assertSame($charge, $intent->latest_charge);
        $this->assertSame('pi_test_secret_test', $intent->client_secret);
        $this->assertSame('test/bluehost/intent/pi_test/confirm', $this->lastRequest()['path']);
        $this->assertSame('order:42:confirm:1', $this->lastRequest()['options']['headers']['Idempotency-Key']);
        $this->assertSame(['latest_charge'], $this->lastRequest()['options']['json']['expand']);
        $this->assertSame('pm_test', $this->lastRequest()['options']['json']['payment_method']);
    }

    public function testConfirmStillWorksWithoutOptionsAndKeepsStringCharges(): void
    {
        $this->intentClient(['status' => 'succeeded', 'latest_charge' => 'ch_test']);
        $intent = Intent::confirm('pi_test', ['payment_method' => 'pm_test']);

        $this->assertSame('ch_test', $intent->latest_charge);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->lastRequest()['options']['headers']);
    }

    public function testReadCanExpandTheLatestCharge(): void
    {
        $this->intentClient(['latest_charge' => ['id' => 'ch_test', 'billing_details' => ['name' => 'Buyer']]]);
        $intent = Intent::read('pi_test', ['latest_charge']);

        $this->assertSame('GET', $this->lastRequest()['method']);
        $this->assertSame(['latest_charge'], $this->lastRequest()['options']['query']['expand']);
        $this->assertSame('Buyer', $intent->latest_charge['billing_details']['name']);
    }

    public function testCancelReturnsTheIntentAndAcceptsOptions(): void
    {
        $this->intentClient(['status' => 'canceled']);
        $intent = Intent::cancel('pi_test', ['idempotency_key' => 'order:42:cancel']);

        $this->assertSame('canceled', $intent->status);
        $this->assertSame('POST', $this->lastRequest()['method']);
        $this->assertSame('test/bluehost/intent/pi_test/cancel', $this->lastRequest()['path']);
        $this->assertSame([], $this->lastRequest()['options']['json']);
        $this->assertSame('order:42:cancel', $this->lastRequest()['options']['headers']['Idempotency-Key']);
    }

    public function testCancelAlsoWorksWithoutOptions(): void
    {
        $this->intentClient(['status' => 'canceled']);
        $this->assertSame('canceled', Intent::cancel('pi_test')->status);
        $this->assertArrayNotHasKey('Idempotency-Key', $this->lastRequest()['options']['headers']);
    }

    public function testSetupErrorAndProcessingStatusAreAvailable(): void
    {
        $error = ['code' => 'setup_intent_authentication_failure', 'message' => 'Authentication failed'];
        $this->intentClient(['id' => 'seti_test', 'status' => 'processing', 'last_setup_error' => $error]);

        $intent = Intent::read('seti_test');
        $this->assertSame('processing', $intent->status);
        $this->assertSame($error, $intent->last_setup_error);
    }

    /** @dataProvider invalidKeys */
    public function testInvalidKeyFailsBeforeTransport($key): void
    {
        $this->intentClient();
        try {
            Intent::create(['amount' => 1250, 'currency' => 'usd'], ['idempotency_key' => $key]);
            $this->fail('Invalid idempotency key was accepted');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame([], $this->requests);
        }
    }

    public static function invalidKeys(): array
    {
        return [[''], ['has spaces'], [str_repeat('x', 256)], ["line\nbreak"], [null], [123]];
    }

    public function testPublicKeyRemainsThePlatformPublishableKey(): void
    {
        $this->makeClient(static function () {
            return ['status' => 200, 'headers' => [], 'body' => json_encode('pk_test_platform')];
        });
        $this->assertSame('pk_test_platform', PublicKey::retrieve());
        $this->assertSame('test/bluehost/public-key', $this->lastRequest()['path']);
    }
}
